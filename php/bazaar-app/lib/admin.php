<?php
declare(strict_types=1);

// 複数の管理画面が同時に開いていても DB に負荷をかけないよう、短時間だけ結果を使い回す
const SUMMARY_CACHE_SEC = 5;

function summary_cache_path(): string
{
    return APP_DIR . '/cache/admin-summary.json';
}

/**
 * 軽い集計（合計・団体別得票・店舗別タップ数）。管理画面が定期的に呼ぶ。
 * $fresh なら使い回さずに必ず DB から取る（CSV で結果を確定させるとき用）
 */
function get_admin_summary(bool $fresh = false): array
{
    $path = summary_cache_path();
    if (!$fresh && is_file($path) && time() - (int) filemtime($path) < SUMMARY_CACHE_SEC) {
        $cached = json_decode((string) file_get_contents($path), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $data = query_admin_summary();
    if (is_dir(dirname($path)) || @mkdir(dirname($path), 0700)) {
        // 途中まで書いたファイルを他のリクエストが読まないよう、別名で書いてから置き換える
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $path);
        }
    }
    return $data;
}

/** 集計の使い回しをやめ、次の表示で必ず DB から取り直す */
function clear_summary_cache(): void
{
    @unlink(summary_cache_path());
}

function query_admin_summary(): array
{
    $orgs = db_all('SELECT o.id, o.name, o.is_active, CAST(COALESCE(SUM(v.count), 0) AS SIGNED) AS votes
        FROM organizations o LEFT JOIN votes v ON v.organization_id = o.id
        GROUP BY o.id, o.name, o.is_active ORDER BY votes DESC, o.id');
    $names = tag_names();
    $stores = db_all('SELECT uid, COUNT(*) AS taps, COUNT(DISTINCT session_id) AS sessions, MAX(created_at) AS last_tap_at
        FROM taps GROUP BY uid ORDER BY taps DESC, uid');
    return [
        'generated_at' => date('c'),
        'summary' => [
            'sessions' => db_int('SELECT COUNT(*) FROM sessions'),
            'taps' => db_int('SELECT COUNT(*) FROM taps'),
            'votes' => db_int('SELECT COALESCE(SUM(count), 0) FROM votes'),
            'unused_balance' => db_int('SELECT COALESCE(SUM(balance), 0) FROM sessions'),
        ],
        'organizations' => array_map(static fn (array $o): array => ['is_active' => (bool) $o['is_active']] + $o, $orgs),
        'stores' => array_map(static fn (array $x): array =>
            ['name' => $names['u' . $x['uid']] ?? null, 'last_tap_at' => iso_time($x['last_tap_at'])] + $x, $stores),
    ];
}

function int_config(string $name, int $fallback): int
{
    $v = setting($name) ?? config($name);
    return is_numeric($v) && (int) $v >= 0 ? (int) $v : $fallback;
}

/**
 * 要注意の判定に使う数字。管理画面の「設定」、config.php、この既定値の順に使う。
 * 前提: 1 回の買い物でタッチは 1 回、タグは店の人が見ている、スタッフも買えば投票してよい
 */
function suspicious_thresholds(): array
{
    return [
        // 同じ店舗のタグに、この秒数の中で sameStoreBurst 回以上 → 高
        'sameStoreWindowSec' => max(1, int_config('suspicious_same_store_window_sec', 300)),
        'sameStoreBurst' => max(2, int_config('suspicious_same_store_burst', 4)),
        // 同じ店舗のタグに、1 日でこの回数以上 → 中
        'sameStoreTotal' => max(2, int_config('suspicious_same_store_total', 5)),
        // 別の店舗のタグへ、この秒数未満で続けてタッチ → 中（買い物をしていたら間に合わない）
        'minMoveSec' => int_config('suspicious_min_move_sec', 20),
        // selfVoteMinTaps 回以上タッチし、その selfVotePercent% 以上が 1 店舗で、
        // 票の selfVotePercent% 以上をその店舗の団体に入れた → 高（自分の店への投票）
        'selfVoteMinTaps' => max(1, int_config('suspicious_self_vote_min_taps', 5)),
        'selfVotePercent' => min(100, max(1, int_config('suspicious_self_vote_percent', 70))),
        // 1 日の合計がこの回数以上 → 参考
        'totalTaps' => max(1, int_config('suspicious_total_taps', 25)),
    ];
}

const SUSPICIOUS_LEVELS = ['high' => 3, 'mid' => 2, 'info' => 1];

/**
 * 不正が疑われるセッション。全タップを読んで PHP で判定する。重いので管理画面でボタンを押したときだけ呼ぶ。
 * 各セッションに段階（high / mid / info）・理由・店舗別タップ数・団体別投票数・タップの履歴を付ける
 */
function get_suspicious(): array
{
    $th = suspicious_thresholds();
    $storeNames = tag_names();
    $orgNames = array_column(db_all('SELECT id, name FROM organizations'), 'name', 'id');
    $storeName = static fn (string $uid): string => $storeNames['u' . $uid] ?? '（未登録 ' . $uid . '）';

    $tapsBySession = [];
    foreach (db_run('SELECT uid, session_id, created_at FROM taps ORDER BY created_at, uid, ctr') as $r) {
        $at = iso_time($r['created_at']);
        $tapsBySession[$r['session_id']][] = ['uid' => $r['uid'], 'at' => $at, 'ts' => timestamp($at)];
    }

    // タップだけで決まる条件を先に調べ、自分の店への投票の判定に票が要るセッションも拾っておく
    $found = [];
    foreach ($tapsBySession as $sessionId => $taps) {
        $reasons = tap_reasons($taps, $th, $storeName);
        // UID が数字だけだと配列のキーが整数になり先頭の 0 が消えるので、"u" を付けてキーにする
        $counts = array_count_values(array_map(static fn (array $t): string => 'u' . $t['uid'], $taps));
        arsort($counts);
        $topKey = (string) array_key_first($counts);
        $topUid = substr($topKey, 1);
        $topShare = $counts[$topKey] * 100 / count($taps);
        $selfCandidate = count($taps) >= $th['selfVoteMinTaps'] && $topShare >= $th['selfVotePercent'];
        if ($reasons !== [] || $selfCandidate) {
            $found[$sessionId] = ['reasons' => $reasons, 'topUid' => $topUid, 'topShare' => $topShare, 'self' => $selfCandidate];
        }
    }

    $votes = [];
    $sessions = [];
    foreach (array_chunk(array_map('strval', array_keys($found)), 50) as $chunk) {
        $in = '(' . implode(',', array_fill(0, count($chunk), '?')) . ')';
        foreach (db_all("SELECT organization_id, count, session_id FROM votes WHERE session_id IN $in ORDER BY id", $chunk) as $r) {
            $votes[$r['session_id']][] = $r;
        }
        foreach (db_all("SELECT id, balance, created_at, last_seen_at FROM sessions WHERE id IN $in", $chunk) as $r) {
            $sessions[$r['id']] = $r;
        }
    }

    $items = [];
    foreach ($found as $sessionId => $f) {
        $byOrg = [];
        foreach ($votes[$sessionId] ?? [] as $v) {
            $name = $orgNames[$v['organization_id']] ?? '（団体ID ' . $v['organization_id'] . '）';
            $byOrg[$name] = ($byOrg[$name] ?? 0) + (int) $v['count'];
        }
        $reasons = $f['reasons'];
        if ($f['self']) {
            $store = $storeName($f['topUid']);
            $voteTotal = array_sum($byOrg);
            $voteShare = $voteTotal > 0 ? ($byOrg[$store] ?? 0) * 100 / $voteTotal : 0;
            if ($voteShare >= $th['selfVotePercent']) {
                $reasons[] = ['level' => 'high', 'text' => sprintf(
                    'タッチの%d%%が%sで、票の%d%%を%sに投票（自分の店への投票の可能性）',
                    round($f['topShare']), $store, round($voteShare), $store)];
            }
        }
        if ($reasons === []) {
            continue;
        }
        $taps = $tapsBySession[$sessionId];
        $byStore = [];
        foreach ($taps as $t) {
            $name = $storeName($t['uid']);
            $byStore[$name] = ($byStore[$name] ?? 0) + 1;
        }
        arsort($byStore);
        arsort($byOrg);
        usort($reasons, static fn (array $a, array $b): int => SUSPICIOUS_LEVELS[$b['level']] <=> SUSPICIOUS_LEVELS[$a['level']]);
        $s = $sessions[$sessionId] ?? [];
        $items[] = [
            'session' => substr((string) $sessionId, 0, 12),
            'level' => $reasons[0]['level'],
            'reasons' => $reasons,
            'taps' => count($taps),
            'balance' => (int) ($s['balance'] ?? 0),
            'distinct_uids' => count($byStore),
            'created_at' => iso_time($s['created_at'] ?? null),
            'last_seen_at' => iso_time($s['last_seen_at'] ?? null),
            'tap_stores' => name_counts($byStore),
            'votes_by_org' => name_counts($byOrg),
            'tap_log' => array_map(static fn (array $t): array => ['at' => $t['at'], 'store' => $storeName($t['uid'])], $taps),
        ];
    }
    usort($items, static fn (array $a, array $b): int =>
        [SUSPICIOUS_LEVELS[$b['level']], $b['taps']] <=> [SUSPICIOUS_LEVELS[$a['level']], $a['taps']]);

    return [
        'generated_at' => date('c'),
        'items' => array_slice($items, 0, 200),
        'excluding_high' => votes_excluding_high($items),
        'thresholds' => $th,
    ];
}

/**
 * 「高」と判定されたセッションの票を除いた団体別得票（多い順、順位つき）。
 * 除くかどうかは人が理由と履歴を見て決める前提で、比べるための参考として出す
 */
function votes_excluding_high(array $items): array
{
    $excluded = [];
    $sessions = 0;
    foreach ($items as $x) {
        if ($x['level'] !== 'high') {
            continue;
        }
        $sessions++;
        foreach ($x['votes_by_org'] as $v) {
            $excluded[$v['name']] = ($excluded[$v['name']] ?? 0) + $v['count'];
        }
    }
    $rows = array_map(static fn (array $o): array => [
        'id' => (int) $o['id'],
        'name' => (string) $o['name'],
        'is_active' => (bool) $o['is_active'],
        'votes' => (int) $o['votes'],
        'excluded' => $excluded[$o['name']] ?? 0,
        'adjusted' => (int) $o['votes'] - ($excluded[$o['name']] ?? 0),
    ], get_admin_summary(fresh: true)['organizations']);
    usort($rows, static fn (array $a, array $b): int => [$b['adjusted'], $a['id']] <=> [$a['adjusted'], $b['id']]);

    // 同じ票数は同じ順位（1, 2, 2, 4 …）
    foreach ($rows as $i => &$r) {
        $r['rank'] = $i > 0 && $rows[$i - 1]['adjusted'] === $r['adjusted'] ? $rows[$i - 1]['rank'] : $i + 1;
    }
    unset($r);
    return ['sessions' => $sessions, 'votes' => array_sum($excluded), 'organizations' => $rows];
}

/**
 * タップの並び（時刻順）だけで分かる要注意の理由
 * @return list<array{level: string, text: string}>
 */
function tap_reasons(array $taps, array $th, callable $storeName): array
{
    $reasons = [];
    $windowMin = round($th['sameStoreWindowSec'] / 60, 1);

    // 同じ店舗のタグへの連続タッチ
    $byUid = [];
    foreach ($taps as $t) {
        $byUid['u' . $t['uid']][] = $t['ts']; // キーの "u" は上と同じ理由
    }
    foreach ($byUid as $key => $times) {
        $uid = substr((string) $key, 1);
        $best = 0;
        for ($i = 0, $j = 0, $n = count($times); $j < $n; $j++) {
            while ($times[$j] - $times[$i] >= $th['sameStoreWindowSec']) {
                $i++;
            }
            $best = max($best, $j - $i + 1);
        }
        if ($best >= $th['sameStoreBurst']) {
            $reasons[] = ['level' => 'high', 'text' => sprintf('%sのタグに%s分以内で%d回', $storeName($uid), $windowMin, $best)];
        } elseif (count($times) >= $th['sameStoreTotal']) {
            $reasons[] = ['level' => 'mid', 'text' => sprintf('%sのタグに合計%d回', $storeName($uid), count($times))];
        }
    }

    // 別の店舗へ、買い物が間に合わない速さで続けてタッチ
    $fast = 0;
    $fastest = null;
    for ($k = 1, $n = count($taps); $k < $n; $k++) {
        $gap = $taps[$k]['ts'] - $taps[$k - 1]['ts'];
        if ($taps[$k]['uid'] !== $taps[$k - 1]['uid'] && $gap < $th['minMoveSec']) {
            $fast++;
            if ($fastest === null || $gap < $fastest[0]) {
                $fastest = [$gap, $storeName($taps[$k - 1]['uid']), $storeName($taps[$k]['uid'])];
            }
        }
    }
    if ($fast > 0) {
        $reasons[] = ['level' => 'mid', 'text' => sprintf(
            '別の店舗へ%d秒未満で続けてタッチ%d回（最短 %s→%s %d秒）', $th['minMoveSec'], $fast, $fastest[1], $fastest[2], (int) $fastest[0])];
    }

    if (count($taps) >= $th['totalTaps']) {
        $reasons[] = ['level' => 'info', 'text' => sprintf('合計%d回タッチ', count($taps))];
    }
    return $reasons;
}

/** DB の日時（2026-11-01T10:00:00.123456+09:00）を秒（小数つき）にする */
function timestamp(string $at): float
{
    return (float) (new DateTimeImmutable($at))->format('U.u');
}

/** [名前 => 回数]（arsort 済み）を、回数の多い順の [['name' => ..., 'count' => ...], ...] にする */
function name_counts(array $m): array
{
    return array_map(static fn ($name, int $count): array => ['name' => (string) $name, 'count' => $count], array_keys($m), $m);
}

/** Basic 認証の資格情報。PHP を CGI で動かすサーバーでは .htaccess で渡した環境変数から読む */
function basic_credentials(): ?array
{
    if (isset($_SERVER['PHP_AUTH_USER'])) {
        return [(string) $_SERVER['PHP_AUTH_USER'], (string) ($_SERVER['PHP_AUTH_PW'] ?? '')];
    }
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $name) {
        $header = $_SERVER[$name] ?? '';
        if (str_starts_with($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if ($decoded === false || !str_contains($decoded, ':')) {
                return null;
            }
            return explode(':', $decoded, 2);
        }
    }
    return null;
}

/** 長さに依存しない定数時間比較（ハッシュ化してから比較） */
function safe_equal(string $a, string $b): bool
{
    return hash_equals(hash('sha256', $a), hash('sha256', $b));
}

function is_authorized_admin(): bool
{
    $s = load_settings();
    if (login_from_settings($s)) {
        $cred = basic_credentials();
        if ($cred === null) {
            return false;
        }
        $okPass = password_verify($cred[1], $s['admin_password_hash']);
        return safe_equal($cred[0], $s['admin_user']) && $okPass;
    }

    // 「設定」で変えていなければ config.php のもの
    $user = (string) config('admin_user');
    $pass = (string) config('admin_password');
    if ($user === '' || $pass === '') {
        return false; // 未設定なら常に拒否
    }
    $cred = basic_credentials();
    if ($cred === null) {
        return false;
    }
    $okUser = safe_equal($cred[0], $user);
    $okPass = safe_equal($cred[1], $pass);
    return $okUser && $okPass;
}

/** 管理画面・管理用 API の先頭で呼ぶ。認証できなければ 401 で終了する */
function require_admin(): void
{
    try {
        if (is_authorized_admin()) {
            return;
        }
    } catch (Throwable $e) {
        // パスワードを確かめられないので、中には入れずに案内だけ出す
        admin_db_error($e);
    }
    http_response_code(401);
    no_store();
    header('WWW-Authenticate: Basic realm="admin", charset="UTF-8"');
    header('Content-Type: text/plain; charset=utf-8');
    echo '認証が必要です';
    exit;
}
