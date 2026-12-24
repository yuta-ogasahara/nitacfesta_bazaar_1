<?php
declare(strict_types=1);

/** @return list<array{id:int, name:string, description:string}> */
function list_active_organizations(): array
{
    return db_all('SELECT id, name, description FROM organizations WHERE is_active = 1 ORDER BY sort_order, id');
}

/**
 * 投票画面に必要なもの（残高・投票履歴・締め切り状態、$withOrgs なら団体一覧も）
 * @return array{orgs: list<array>, view: array, voting: array}
 */
function load_home_data(string $sessionId, bool $withOrgs): array
{
    $session = db_one('SELECT balance, total_earned FROM sessions WHERE id = ?', [$sessionId]);
    $votes = db_all('SELECT organization_id, count, created_at FROM votes WHERE session_id = ? ORDER BY created_at DESC, id DESC', [$sessionId]);
    return [
        'orgs' => $withOrgs ? list_active_organizations() : [],
        'view' => [
            'balance' => (int) ($session['balance'] ?? 0),
            'totalEarned' => (int) ($session['total_earned'] ?? 0),
            'history' => array_map(static fn (array $r): array => [
                'organizationId' => (int) $r['organization_id'],
                'count' => (int) $r['count'],
                'createdAt' => iso_time($r['created_at']),
            ], $votes),
        ],
        'voting' => get_voting_status(),
    ];
}

/** @return array{closed:bool, preparing:bool, closed_at:?string} preparing は、年度を切り替えてからまだ受付を始めていない状態 */
function get_voting_status(): array
{
    $r = db_one('SELECT voting_closed, preparing, voting_closed_at FROM settings WHERE id = 1')
        ?? throw new RuntimeException('settings row is missing');
    return [
        'closed' => (bool) $r['voting_closed'],
        'preparing' => $r['voting_closed'] && $r['preparing'],
        'closed_at' => iso_time($r['voting_closed_at']),
    ];
}
