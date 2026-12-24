<?php
// テスト用: 取り込み元の Supabase の代わり。1 回に 2 行までしか返さない（分けて読めているかの確認）
$at = '2026-11-01T01:00:00.123456+00:00';
$s1 = str_repeat('a', 64);
$s2 = str_repeat('b', 64);
$data = [
    'organizations' => [
        ['id' => 3, 'name' => '1年1組', 'description' => null, 'sort_order' => 10, 'is_active' => true, 'created_at' => $at],
        ['id' => 7, 'name' => '1年2組', 'description' => 'たこ焼き', 'sort_order' => 20, 'is_active' => false, 'created_at' => $at],
        ['id' => 9, 'name' => '軽音楽部', 'description' => '', 'sort_order' => 30, 'is_active' => true, 'created_at' => $at],
    ],
    'stores' => [['uid' => '04A1B2C3D4E5F6', 'name' => '1年1組'], ['uid' => '04112233445566', 'name' => '予備1']],
    'sessions' => [
        ['id' => $s1, 'balance' => 1, 'total_earned' => 3, 'created_at' => $at, 'last_seen_at' => $at],
        ['id' => $s2, 'balance' => 0, 'total_earned' => 0, 'created_at' => $at, 'last_seen_at' => $at],
    ],
    'taps' => array_map(fn ($c) => ['uid' => '04A1B2C3D4E5F6', 'ctr' => $c, 'session_id' => $s1, 'created_at' => $at], [40, 41, 42]),
    'vote_requests' => [['session_id' => $s1, 'idempotency_key' => 'key-00001', 'total' => 2, 'created_at' => $at]],
    'votes' => [['id' => 5, 'session_id' => $s1, 'idempotency_key' => 'key-00001', 'organization_id' => 3, 'count' => 2, 'created_at' => $at]],
    'settings' => [['id' => true, 'voting_closed_at' => null]],
];
header('Content-Type: application/json');
echo json_encode(array_slice($data[basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))], (int) $_GET['offset'], 2));
