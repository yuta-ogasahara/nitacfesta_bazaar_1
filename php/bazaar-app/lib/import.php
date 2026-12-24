<?php
declare(strict_types=1);

/**
 * 以前の Supabase 版からの引っ越し（最初に 1 回だけ使う）。config.php に supabase_url と
 * supabase_service_role_key があり、こちらの DB がまだ空のときだけ管理画面に出る。Supabase 側は読むだけで変更しない。
 */

function import_available(): bool
{
    return (string) config('supabase_url') !== '' && (string) config('supabase_service_role_key') !== ''
        && db_int('SELECT (SELECT COUNT(*) FROM organizations) + (SELECT COUNT(*) FROM tags)
            + (SELECT COUNT(*) FROM sessions) + (SELECT COUNT(*) FROM archives)') === 0;
}

/** Supabase のテーブルを全件読む（1 回 1000 行までなので分けて読む）。$order は同順位が出ない列の組にすること */
function supabase_fetch_all(string $table, string $columns, string $order): array
{
    $key = (string) config('supabase_service_role_key');
    $out = [];
    $curl = curl_init();
    while (true) {
        curl_setopt_array($curl, [
            CURLOPT_URL => rtrim((string) config('supabase_url'), '/') . "/rest/v1/$table?"
                . http_build_query(['select' => $columns, 'order' => $order, 'limit' => 1000, 'offset' => count($out)]),
            CURLOPT_HTTPHEADER => ['apikey: ' . $key, 'Authorization: Bearer ' . $key, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($body === false || $status !== 200) {
            log_error('import', "$table: HTTP $status " . curl_error($curl) . ' ' . substr((string) $body, 0, 300));
            throw new InputError('Supabase から読み込めませんでした。Supabase の管理画面で、プロジェクトが停止（Paused）していないか確かめてください。');
        }
        $rows = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if ($rows === []) {
            return $out; // 上限が 1000 行より小さい設定でも取りこぼさないよう、0 行になるまで読む
        }
        array_push($out, ...$rows);
    }
}

/** 2026-11-01T01:00:00.123456+00:00 → 日本時間の 2026-11-01 10:00:00.123456 */
function import_time(?string $at): ?string
{
    return $at === null ? null
        : (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s.u');
}

/** @return array<string, int> 取り込んだ件数 */
function import_from_supabase(): array
{
    set_time_limit(300);
    $orgs = supabase_fetch_all('organizations', 'id,name,description,sort_order,is_active,created_at', 'id.asc');
    $stores = supabase_fetch_all('stores', 'uid,name', 'uid.asc');
    $sessions = supabase_fetch_all('sessions', 'id,balance,total_earned,created_at,last_seen_at', 'id.asc');
    $taps = supabase_fetch_all('taps', 'uid,ctr,session_id,created_at', 'uid.asc,ctr.asc');
    $requests = supabase_fetch_all('vote_requests', 'session_id,idempotency_key,total,created_at', 'session_id.asc,idempotency_key.asc');
    $votes = supabase_fetch_all('votes', 'id,session_id,idempotency_key,organization_id,count,created_at', 'id.asc');
    $settings = supabase_fetch_all('settings', 'id,voting_closed_at', 'id.asc');

    $orgIdByName = array_column($orgs, 'id', 'name');
    db_transaction(static function () use ($orgs, $stores, $sessions, $taps, $requests, $votes, $settings, $orgIdByName): void {
        db_one('SELECT id FROM settings WHERE id = 1 FOR UPDATE'); // 二重に押されても 1 回だけ取り込む
        if (!import_available()) {
            throw new InputError('すでにデータがあるので取り込めません。');
        }
        $t = 'import_time';
        db_insert_many('organizations', ['id', 'name', 'description', 'sort_order', 'is_active', 'created_at'], array_map(
            static fn (array $r): array => [$r['id'], $r['name'], $r['description'] ?? '', $r['sort_order'], (int) $r['is_active'], $t($r['created_at'])], $orgs));
        // 店舗名が団体名と同じなら、その団体のタグにする
        db_insert_many('tags', ['uid', 'organization_id', 'label'], array_map(
            static fn (array $r): array => [$r['uid'], $orgIdByName[$r['name']] ?? null, isset($orgIdByName[$r['name']]) ? '' : $r['name']], $stores));
        db_insert_many('sessions', ['id', 'balance', 'total_earned', 'created_at', 'last_seen_at'], array_map(
            static fn (array $r): array => [$r['id'], $r['balance'], $r['total_earned'], $t($r['created_at']), $t($r['last_seen_at'])], $sessions));
        db_insert_many('taps', ['uid', 'ctr', 'session_id', 'created_at'], array_map(
            static fn (array $r): array => [$r['uid'], $r['ctr'], $r['session_id'], $t($r['created_at'])], $taps));
        db_insert_many('vote_requests', ['session_id', 'idempotency_key', 'total', 'created_at'], array_map(
            static fn (array $r): array => [$r['session_id'], $r['idempotency_key'], $r['total'], $t($r['created_at'])], $requests));
        db_insert_many('votes', ['id', 'session_id', 'idempotency_key', 'organization_id', 'count', 'created_at'], array_map(
            static fn (array $r): array => [$r['id'], $r['session_id'], $r['idempotency_key'], $r['organization_id'], $r['count'], $t($r['created_at'])], $votes));
        // 取り込んだ直後に受付が始まらないよう、必ず締め切った状態にする
        db_run('UPDATE settings SET voting_closed = 1, preparing = 0, voting_closed_at = ? WHERE id = 1',
            [$t($settings[0]['voting_closed_at'] ?? null) ?? date('Y-m-d H:i:s')]);
    });
    clear_summary_cache();
    return ['団体' => count($orgs), 'タグ' => count($stores), '参加者' => count($sessions), 'タップ' => count($taps), '投票' => count($votes)];
}
