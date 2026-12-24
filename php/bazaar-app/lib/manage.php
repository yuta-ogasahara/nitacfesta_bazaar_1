<?php
declare(strict_types=1);

/** 管理画面からの操作（団体・タグ・年度の切り替え） */

/** 入力の誤り。メッセージをそのまま画面に出す */
final class InputError extends RuntimeException
{
}

// ---------------------------------------------------------------- 団体
function list_organizations(): array
{
    return db_all('SELECT o.id, o.name, o.description, o.is_active,
            (SELECT COUNT(*) FROM votes v WHERE v.organization_id = o.id) AS vote_rows,
            (SELECT COUNT(*) FROM tags t WHERE t.organization_id = o.id) AS tags
        FROM organizations o ORDER BY o.sort_order, o.id');
}

function clean_text(mixed $v, int $max, string $what): string
{
    $s = is_string($v) ? preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $v) : '';
    if ($s === null) {
        throw new InputError("{$what}に使えない文字が入っています。");
    }
    if (mb_strlen($s, 'UTF-8') > $max) {
        throw new InputError("{$what}は{$max}文字までにしてください。");
    }
    return $s;
}

/** 団体名の確認。$id 以外に同じ名前の団体があれば誤り */
function check_org_name(string $name, int $id = 0): void
{
    if ($name === '') {
        throw new InputError('団体名を入力してください。');
    }
    if (db_one('SELECT 1 FROM organizations WHERE name = ? AND id <> ?', [$name, $id]) !== null) {
        throw new InputError("「{$name}」はすでに登録されています。");
    }
}

/**
 * 1 行に 1 団体の文章から追加する。Excel から貼り付けられるよう、タブかカンマ（、も可）の後ろを説明にする。
 * 1 行でも誤りがあれば何も追加しない。
 */
function add_organizations(string $text): int
{
    $rows = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        if (clean_text($line, 1000, '1行') === '') {
            continue;
        }
        $parts = preg_split('/[\t,，、]/u', $line, 2);
        $rows[] = [clean_text($parts[0], 100, '団体名'), clean_text($parts[1] ?? '', 200, '説明')];
    }
    if ($rows === []) {
        throw new InputError('追加する団体を入力してください。');
    }
    return db_transaction(static function () use ($rows): int {
        $order = db_int('SELECT COALESCE(MAX(sort_order), 0) FROM organizations');
        foreach ($rows as [$name, $description]) {
            check_org_name($name);
            $order += 10;
            db_run('INSERT INTO organizations (name, description, sort_order) VALUES (?, ?, ?)', [$name, $description, $order]);
        }
        return count($rows);
    });
}

function update_organization(int $id, mixed $name, mixed $description, bool $active): void
{
    $name = clean_text($name, 100, '団体名');
    check_org_name($name, $id);
    db_run('UPDATE organizations SET name = ?, description = ?, is_active = ? WHERE id = ?',
        [$name, clean_text($description, 200, '説明'), (int) $active, $id]);
}

/** 並び順を 1 つ上（-1）/ 下（+1）へ動かす */
function move_organization(int $id, int $direction): void
{
    db_transaction(static function () use ($id, $direction): void {
        $ids = array_column(db_all('SELECT id FROM organizations ORDER BY sort_order, id FOR UPDATE'), 'id');
        $i = array_search($id, $ids, true);
        $j = $i === false ? -1 : $i + $direction;
        if ($i === false || $j < 0 || $j >= count($ids)) {
            return;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        foreach ($ids as $n => $orgId) {
            db_run('UPDATE organizations SET sort_order = ? WHERE id = ?', [($n + 1) * 10, $orgId]);
        }
    });
}

function delete_organization(int $id): void
{
    try {
        db_run('DELETE FROM organizations WHERE id = ?', [$id]);
    } catch (PDOException $e) {
        if (db_errno($e) === 1451) {
            throw new InputError('すでに票が入っているので削除できません。投票画面から消すには「投票先に出す」を外してください。');
        }
        throw $e;
    }
}

// ---------------------------------------------------------------- タグ
function tag_display_name(string $uid, ?string $orgName, string $label): string
{
    return $orgName ?? ($label !== '' ? $label : '未割り当て（' . substr($uid, -4) . '）');
}

/** @return list<array> タグの一覧（名前つき）。今年度のタップ数と最後のタップも付ける */
function list_tags(): array
{
    $rows = db_all('SELECT t.uid, t.organization_id, t.label, t.is_active, o.name AS org_name,
            (SELECT COUNT(*) FROM taps p WHERE p.uid = t.uid) AS taps,
            (SELECT MAX(p.created_at) FROM taps p WHERE p.uid = t.uid) AS last_tap_at
        FROM tags t LEFT JOIN organizations o ON o.id = t.organization_id
        ORDER BY o.id IS NULL, o.sort_order, o.id, t.label, t.uid');
    return array_map(static fn (array $r): array => $r + ['name' => tag_display_name($r['uid'], $r['org_name'], $r['label'])], $rows);
}

/** @return array<string, string> "u" + UID => 名前。UID が数字だけだと配列のキーが整数になるので "u" を付ける */
function tag_names(): array
{
    $out = [];
    foreach (db_all('SELECT t.uid, t.label, o.name AS org_name FROM tags t LEFT JOIN organizations o ON o.id = t.organization_id') as $r) {
        $out['u' . $r['uid']] = tag_display_name($r['uid'], $r['org_name'], $r['label']);
    }
    return $out;
}

function find_tag(string $uid): ?array
{
    return db_one('SELECT t.uid, t.organization_id, t.label, t.is_active, o.name AS org_name
        FROM tags t LEFT JOIN organizations o ON o.id = t.organization_id WHERE t.uid = ?', [$uid]);
}

/**
 * タグを登録・変更する。
 * $scannedCtr は実際にタッチして読んだ番号。まだ今年度のタップが無いタグなら、この番号までの URL を使えなくする
 * （準備中に試しにタッチした URL を、当日に使わせない）。
 */
function save_tag(string $uid, ?int $orgId, mixed $label, bool $active, ?int $scannedCtr = null): void
{
    if (!preg_match(UID_RE, $uid)) {
        throw new InputError('UID は 0〜9 と A〜F の 14 文字です。');
    }
    if ($orgId !== null && db_one('SELECT 1 FROM organizations WHERE id = ?', [$orgId]) === null) {
        throw new InputError('選んだ団体が見つかりません。');
    }
    $label = $orgId === null ? clean_text($label, 100, 'タグの名前') : '';
    db_transaction(static function () use ($uid, $orgId, $label, $active, $scannedCtr): void {
        db_run('INSERT INTO tags (uid, organization_id, label, is_active) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE organization_id = VALUES(organization_id), label = VALUES(label), is_active = VALUES(is_active)',
            [$uid, $orgId, $label, (int) $active]);
        if ($scannedCtr !== null && $scannedCtr < QR_CTR_BASE && db_one('SELECT 1 FROM taps WHERE uid = ? LIMIT 1', [$uid]) === null) {
            raise_tag_counter($uid, $scannedCtr);
        }
    });
    clear_summary_cache();
}

function raise_tag_counter(string $uid, int $ctr): void
{
    db_run('INSERT INTO tag_counters (uid, min_ctr) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE min_ctr = GREATEST(min_ctr, VALUES(min_ctr))', [$uid, $ctr]);
}

function delete_tag(string $uid): void
{
    db_run('DELETE FROM tags WHERE uid = ?', [$uid]);
    clear_summary_cache();
}

// ---------------------------------------------------------------- 年度の切り替え
const ARCHIVE_EXPORTS = ['organizations', 'stores', 'suspicious', 'excluding_high', 'taps', 'votes'];
// 控えに入れるテーブルと並び順
const BACKUP_TABLES = [
    'organizations' => 'id', 'tags' => 'uid', 'tag_counters' => 'uid', 'sessions' => 'id',
    'taps' => 'uid, ctr', 'vote_requests' => 'session_id, idempotency_key', 'votes' => 'id', 'settings' => 'id',
];

/**
 * 今の記録を保存してから、タップ・投票・参加者の記録を空にし、「準備中」にする。
 * 保存と削除は 1 つのトランザクションなので、途中で失敗したら何も変わらない。
 */
function start_new_year(string $label, bool $clearOrganizations): int
{
    $label = clean_text($label, 100, '名前');
    if ($label === '') {
        throw new InputError('保存する記録の名前を入力してください。');
    }
    $id = db_transaction(static function () use ($label, $clearOrganizations): int {
        // 処理中のタッチ・投票が終わるのを待つ。以降のタッチ・投票は切り替えが終わるまで待たされる
        $s = db_one('SELECT voting_closed FROM settings WHERE id = 1 FOR UPDATE');
        if ($s === null || !$s['voting_closed']) {
            throw new InputError('投票を受付中です。先に「集計」のページで投票を締め切ってください。');
        }

        db_run('INSERT INTO archives (label) VALUES (?)', [$label]);
        $id = (int) db()->lastInsertId();
        foreach (ARCHIVE_EXPORTS as $type) {
            [$header, $rows] = build_export($type);
            save_archive_file($id, "$type.csv", to_csv($header, $rows));
        }
        $backup = [];
        foreach (BACKUP_TABLES as $table => $order) {
            $backup[$table] = db_all("SELECT * FROM $table ORDER BY $order");
        }
        save_archive_file($id, 'backup.json', json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        // 今年度に使われた番号を、来年度は使えないようにする（QR コード用の番号は時刻で期限が切れるので除く）
        db_run('INSERT INTO tag_counters (uid, min_ctr)
            SELECT uid, MAX(ctr) FROM taps WHERE ctr < ? GROUP BY uid
            ON DUPLICATE KEY UPDATE min_ctr = GREATEST(min_ctr, VALUES(min_ctr))', [QR_CTR_BASE]);

        foreach (['votes', 'vote_requests', 'taps', 'sessions'] as $table) {
            db()->exec("DELETE FROM $table");
        }
        if ($clearOrganizations) {
            db()->exec("UPDATE tags SET label = '' WHERE organization_id IS NOT NULL");
            db()->exec('DELETE FROM organizations'); // タグの割り当ては外部キーで外れる
        }
        db_run('UPDATE settings SET voting_closed = 1, preparing = 1, voting_closed_at = NULL WHERE id = 1');
        return $id;
    });
    clear_summary_cache();
    return $id;
}

function save_archive_file(int $archiveId, string $name, string $content): void
{
    db_run('INSERT INTO archive_files (archive_id, name, content_gz) VALUES (?, ?, ?)', [$archiveId, $name, gzencode($content, 6)]);
}

function list_archives(): array
{
    return db_all('SELECT id, label, created_at FROM archives ORDER BY id DESC');
}

function read_archive_file(int $archiveId, string $name): ?string
{
    $r = db_one('SELECT content_gz FROM archive_files WHERE archive_id = ? AND name = ?', [$archiveId, $name]);
    return $r === null ? null : (string) gzdecode($r['content_gz']);
}
