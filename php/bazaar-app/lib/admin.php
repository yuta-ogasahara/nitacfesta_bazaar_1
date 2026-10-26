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
    $data = sb_rpc('admin_summary');
    if (!is_array($data)) {
        throw new SupabaseError('admin_summary: unexpected response');
    }
    if (is_dir(dirname($path)) || @mkdir(dirname($path), 0700)) {
        // 途中まで書いたファイルを他のリクエストが読まないよう、別名で書いてから置き換える
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE)) !== false) {
            @rename($tmp, $path);
        }
    }
    return $data;
}

/** 投票を締め切る / 再開する。締め切りは DB 側で処理中のタッチ・投票の完了を待ってから切り替わる */
function set_voting_closed(bool $closed): array
{
    $data = sb_rpc('set_voting_closed', ['p_closed' => $closed]);
    @unlink(summary_cache_path()); // 管理画面にすぐ反映させる
    if (!is_array($data)) {
        throw new SupabaseError('set_voting_closed: unexpected response');
    }
    return $data;
}

function int_config(string $name, int $fallback): int
{
    $v = config($name);
    return is_numeric($v) && (int) $v >= 0 ? (int) $v : $fallback;
}

/** 不正の疑いがあるセッション。重いので管理画面でボタンを押したときだけ呼ぶ */
function get_suspicious(): array
{
    $thresholds = [
        'taps' => int_config('suspicious_tap_threshold', 10),
        // 「短い時間」の長さ（秒）
        'burstWindowSec' => max(1, int_config('suspicious_burst_window_sec', 300)),
        // 「短い時間」の中でこの回数以上タップしたら要注意
        'burstCount' => max(2, int_config('suspicious_burst_count', 6)),
    ];
    $data = sb_rpc('admin_suspicious', [
        'p_tap_threshold' => $thresholds['taps'],
        'p_burst_window_sec' => $thresholds['burstWindowSec'],
        'p_burst_count' => $thresholds['burstCount'],
    ]);
    if (!is_array($data)) {
        throw new SupabaseError('admin_suspicious: unexpected response');
    }
    $data['items'] = add_session_details($data['items'] ?? []);
    return $data + ['thresholds' => $thresholds];
}

/**
 * 要注意セッションごとに「どの店舗で何回タップしたか」「どの団体に何票入れたか」とタップの履歴を付ける。
 * セッションは先頭 12 桁しか分からないので、前方一致で引く
 */
function add_session_details(array $items): array
{
    if ($items === []) {
        return $items;
    }
    $storeNames = array_column(sb_select('stores', ['select' => 'uid,name']), 'name', 'uid');
    $orgNames = array_column(sb_select('organizations', ['select' => 'id,name']), 'name', 'id');

    $taps = [];
    $votes = [];
    foreach (array_chunk(array_column($items, 'session'), 20) as $chunk) {
        $filter = '(' . implode(',', array_map(
            static fn (string $p): string => 'session_id.like.' . preg_replace('/[^0-9a-f]/', '', $p) . '*', $chunk)) . ')';
        foreach (fetch_all('taps', 'uid,session_id,created_at', 'created_at.asc,uid.asc,ctr.asc', ['or' => $filter]) as $r) {
            $taps[substr($r['session_id'], 0, 12)][] = $r;
        }
        foreach (fetch_all('votes', 'organization_id,count,session_id', 'id.asc', ['or' => $filter]) as $r) {
            $votes[substr($r['session_id'], 0, 12)][] = $r;
        }
    }

    foreach ($items as &$item) {
        $byStore = [];
        $log = [];
        foreach ($taps[$item['session']] ?? [] as $t) {
            $name = $storeNames[$t['uid']] ?? '（未登録 ' . $t['uid'] . '）';
            $byStore[$name] = ($byStore[$name] ?? 0) + 1;
            $log[] = ['at' => $t['created_at'], 'store' => $name];
        }
        $byOrg = [];
        foreach ($votes[$item['session']] ?? [] as $v) {
            $name = $orgNames[$v['organization_id']] ?? '（団体ID ' . $v['organization_id'] . '）';
            $byOrg[$name] = ($byOrg[$name] ?? 0) + (int) $v['count'];
        }
        arsort($byStore);
        arsort($byOrg);
        $pairs = static fn (array $m): array => array_map(
            static fn ($name, int $count): array => ['name' => (string) $name, 'count' => $count], array_keys($m), $m);
        $item['tap_stores'] = $pairs($byStore);
        $item['votes_by_org'] = $pairs($byOrg);
        $item['tap_log'] = $log;
    }
    unset($item);
    return $items;
}

/** PostgREST の 1000 行制限を超えて全件取得する。$orderBy は同順位が出ない列の組にすること */
function fetch_all(string $table, string $columns, string $orderBy, array $filters = []): array
{
    $page = 1000;
    $out = [];
    for ($offset = 0; ; $offset += $page) {
        $rows = sb_select($table, ['select' => $columns, 'order' => $orderBy, 'limit' => $page, 'offset' => $offset] + $filters);
        array_push($out, ...$rows);
        if (count($rows) < $page) {
            return $out;
        }
    }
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
    if (is_authorized_admin()) {
        return;
    }
    http_response_code(401);
    no_store();
    header('WWW-Authenticate: Basic realm="admin", charset="UTF-8"');
    header('Content-Type: text/plain; charset=utf-8');
    echo '認証が必要です';
    exit;
}
