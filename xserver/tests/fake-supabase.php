<?php
declare(strict_types=1);

/**
 * 結合テスト用の偽 Supabase（PostgREST）。php -S のルーターとして動かす。
 * アプリが使う範囲だけを、supabase/schema.sql の DB 関数と同じ意味で実装している。
 * 状態は環境変数 FAKE_SB_STATE の JSON ファイルに保存する。
 */

const FAKE_KEY = 'test-service-role-key';

$statePath = getenv('FAKE_SB_STATE');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

function reply(mixed $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s') . '.000000+00:00';
}

if (($_SERVER['HTTP_APIKEY'] ?? '') !== FAKE_KEY || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . FAKE_KEY) {
    reply(['message' => 'Invalid API key'], 401);
    return true;
}

$fp = fopen($statePath, 'c+');
flock($fp, LOCK_EX);
$state = json_decode(stream_get_contents($fp) ?: '{}', true) ?: [];
$state += [
    'organizations' => [
        ['id' => 1, 'name' => '1年1組', 'description' => '焼きそば', 'sort_order' => 10, 'is_active' => true],
        ['id' => 2, 'name' => '1年2組', 'description' => 'たこ焼き', 'sort_order' => 20, 'is_active' => true],
        ['id' => 3, 'name' => '終了した団体', 'description' => null, 'sort_order' => 30, 'is_active' => false],
    ],
    'stores' => [['uid' => '04A1B2C3D4E5F6', 'name' => '1年1組 焼きそば']],
    'sessions' => [],
    'taps' => [],
    'vote_requests' => [],
    'votes' => [],
    'settings' => ['voting_closed' => false, 'voting_closed_at' => null],
    'fail_next' => false,
];
$body = json_decode((string) file_get_contents('php://input'), true);

$save = static function () use ($fp, &$state): void {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state, JSON_UNESCAPED_UNICODE));
    fflush($fp);
};

/** PostgREST の eq. フィルタ */
$eq = static fn (string $name): ?string => isset($_GET[$name]) ? substr($_GET[$name], 3) : null;
$page = static function (array $rows): array {
    $offset = (int) ($_GET['offset'] ?? 0);
    return array_values(isset($_GET['limit']) ? array_slice($rows, $offset, (int) $_GET['limit']) : $rows);
};

switch ("$method $path") {
    // ---- テスト用の操作 ----
    case 'POST /__fail_next':
        $state['fail_next'] = true;
        $save();
        reply(null, 204);
        break;

    // ---- テーブル ----
    case 'GET /rest/v1/organizations':
        $rows = array_filter($state['organizations'], static fn ($o) => $eq('is_active') === null || $o['is_active'] === ($eq('is_active') === 'true'));
        usort($rows, static fn ($a, $b) => [$a['sort_order'], $a['id']] <=> [$b['sort_order'], $b['id']]);
        reply($page($rows));
        break;
    case 'GET /rest/v1/sessions':
        $s = $state['sessions'][$eq('id')] ?? null;
        reply($s === null ? [] : [$s]);
        break;
    case 'GET /rest/v1/votes':
        $rows = array_filter($state['votes'], static fn ($v) => $eq('session_id') === null || $v['session_id'] === $eq('session_id'));
        if (($_GET['order'] ?? '') === 'created_at.desc') {
            $rows = array_reverse($rows);
        }
        reply($page($rows));
        break;
    case 'GET /rest/v1/taps':
        reply($page($state['taps']));
        break;
    case 'GET /rest/v1/settings':
        reply([$state['settings']]);
        break;

    // ---- DB 関数 ----
    case 'POST /rest/v1/rpc/redeem_tap':
        if ($state['fail_next']) {
            $state['fail_next'] = false;
            $save();
            reply(['message' => 'simulated failure'], 503);
            break;
        }
        [$sid, $uid, $ctr] = [$body['p_session'], $body['p_uid'], $body['p_ctr']];
        if ($state['settings']['voting_closed']) {
            reply([['status' => 'closed', 'balance' => $state['sessions'][$sid]['balance'] ?? 0]]);
            break;
        }
        $state['sessions'][$sid] ??= ['id' => $sid, 'balance' => 0, 'total_earned' => 0, 'created_at' => now_iso(), 'last_seen_at' => now_iso()];
        foreach ($state['taps'] as $t) {
            if ($t['uid'] === $uid && $t['ctr'] === $ctr) {
                $save();
                reply([['status' => $t['session_id'] === $sid ? 'already_mine' : 'used', 'balance' => $state['sessions'][$sid]['balance']]]);
                break 2;
            }
        }
        $state['taps'][] = ['uid' => $uid, 'ctr' => $ctr, 'session_id' => $sid, 'created_at' => now_iso()];
        $state['sessions'][$sid]['balance']++;
        $state['sessions'][$sid]['total_earned']++;
        $save();
        reply([['status' => 'ok', 'balance' => $state['sessions'][$sid]['balance']]]);
        break;

    case 'POST /rest/v1/rpc/cast_votes':
        [$sid, $key, $alloc] = [$body['p_session'], $body['p_key'], $body['p_allocations']];
        if (!isset($state['sessions'][$sid])) {
            reply(['status' => 'no_session', 'balance' => 0]);
            break;
        }
        $bal = $state['sessions'][$sid]['balance'];
        if (isset($state['vote_requests']["$sid|$key"])) {
            reply(['status' => 'duplicate', 'balance' => $bal]);
            break;
        }
        if ($state['settings']['voting_closed']) {
            reply(['status' => 'closed', 'balance' => $bal]);
            break;
        }
        $active = array_column(array_filter($state['organizations'], static fn ($o) => $o['is_active']), 'id');
        $total = 0;
        foreach ($alloc as $a) {
            if (!in_array($a['organization_id'], $active, true) || $a['count'] <= 0) {
                reply(['status' => 'invalid', 'balance' => $bal]);
                break 2;
            }
            $total += $a['count'];
        }
        if ($total > $bal) {
            reply(['status' => 'insufficient', 'balance' => $bal]);
            break;
        }
        $state['vote_requests']["$sid|$key"] = $total;
        foreach ($alloc as $a) {
            $state['votes'][] = ['id' => count($state['votes']) + 1, 'session_id' => $sid, 'organization_id' => $a['organization_id'], 'count' => $a['count'], 'created_at' => now_iso()];
        }
        $state['sessions'][$sid]['balance'] -= $total;
        $save();
        reply(['status' => 'ok', 'balance' => $state['sessions'][$sid]['balance']]);
        break;

    case 'POST /rest/v1/rpc/admin_summary':
        $orgs = array_map(static fn ($o) => [
            'id' => $o['id'], 'name' => $o['name'], 'is_active' => $o['is_active'],
            'votes' => array_sum(array_column(array_filter($state['votes'], static fn ($v) => $v['organization_id'] === $o['id']), 'count')),
        ], $state['organizations']);
        $stores = [];
        foreach ($state['taps'] as $t) {
            $stores[$t['uid']] ??= ['uid' => $t['uid'], 'name' => null, 'taps' => 0, 'sessions' => [], 'last_tap_at' => null];
            $stores[$t['uid']]['taps']++;
            $stores[$t['uid']]['sessions'][$t['session_id']] = true;
            $stores[$t['uid']]['last_tap_at'] = $t['created_at'];
        }
        $names = array_column($state['stores'], 'name', 'uid');
        $stores = array_map(static fn ($s) => ['sessions' => count($s['sessions']), 'name' => $names[$s['uid']] ?? null] + $s, array_values($stores));
        reply([
            'generated_at' => now_iso(),
            'voting' => ['closed' => $state['settings']['voting_closed'], 'closed_at' => $state['settings']['voting_closed_at']],
            'summary' => [
                'sessions' => count($state['sessions']),
                'taps' => count($state['taps']),
                'votes' => array_sum(array_column($state['votes'], 'count')),
                'unused_balance' => array_sum(array_column($state['sessions'], 'balance')),
            ],
            'organizations' => $orgs,
            'stores' => $stores,
        ]);
        break;

    case 'POST /rest/v1/rpc/admin_suspicious':
        $items = [];
        foreach ($state['sessions'] as $s) {
            if ($s['total_earned'] >= $body['p_tap_threshold']) {
                $items[] = ['session' => substr($s['id'], 0, 12), 'taps' => $s['total_earned'], 'max_burst' => $s['total_earned'], 'balance' => $s['balance'], 'distinct_uids' => 1, 'created_at' => $s['created_at'], 'last_seen_at' => $s['last_seen_at']];
            }
        }
        reply(['generated_at' => now_iso(), 'items' => $items]);
        break;

    case 'POST /rest/v1/rpc/set_voting_closed':
        $closed = $body['p_closed'];
        $state['settings'] = ['voting_closed' => $closed, 'voting_closed_at' => $closed ? ($state['settings']['voting_closed_at'] ?? now_iso()) : null];
        $save();
        reply(['closed' => $closed, 'closed_at' => $state['settings']['voting_closed_at']]);
        break;

    default:
        reply(['message' => "not implemented: $method $path"], 404);
}

flock($fp, LOCK_UN);
fclose($fp);
return true;
