<?php
declare(strict_types=1);

const ACTIVE_ORGANIZATIONS_QUERY = [
    'select' => 'id,name,description',
    'is_active' => 'eq.true',
    'order' => 'sort_order.asc,id.asc',
];

/** @return list<array{id:int, name:string, description:?string}> */
function list_active_organizations(): array
{
    return sb_select('organizations', ACTIVE_ORGANIZATIONS_QUERY);
}

/**
 * 投票画面に必要なもの（残高・投票履歴・締め切り状態、$withOrgs なら団体一覧も）を、DB に同時に問い合わせて読む。
 * @return array{orgs: list<array{id:int, name:string, description:?string}>, view: array, voting: array}
 */
function load_home_data(string $sessionId, bool $withOrgs): array
{
    $requests = [
        'session' => ['sessions', ['select' => 'balance,total_earned', 'id' => 'eq.' . $sessionId]],
        'votes' => ['votes', [
            'select' => 'organization_id,count,created_at',
            'session_id' => 'eq.' . $sessionId,
            'order' => 'created_at.desc',
        ]],
        'settings' => ['settings', ['select' => 'voting_closed,voting_closed_at', 'id' => 'eq.true']],
    ];
    if ($withOrgs) {
        $requests['orgs'] = ['organizations', ACTIVE_ORGANIZATIONS_QUERY];
    }
    $r = sb_select_many($requests);
    return [
        'orgs' => $r['orgs'] ?? [],
        'view' => session_view_from($r['session'], $r['votes']),
        'voting' => voting_status_from($r['settings']),
    ];
}

/** @return array{balance:int, totalEarned:int, history:list<array{organizationId:int, count:int, createdAt:string}>} */
function session_view_from(array $session, array $votes): array
{
    return [
        'balance' => (int) ($session[0]['balance'] ?? 0),
        'totalEarned' => (int) ($session[0]['total_earned'] ?? 0),
        'history' => array_map(static fn (array $r): array => [
            'organizationId' => (int) $r['organization_id'],
            'count' => (int) $r['count'],
            'createdAt' => (string) $r['created_at'],
        ], $votes),
    ];
}

/** @return array{closed:bool, closedAt:?string} */
function get_voting_status(): array
{
    return voting_status_from(sb_select('settings', ['select' => 'voting_closed,voting_closed_at', 'id' => 'eq.true']));
}

/** @return array{closed:bool, closedAt:?string} */
function voting_status_from(array $rows): array
{
    return [
        'closed' => (bool) ($rows[0]['voting_closed'] ?? false),
        'closedAt' => $rows[0]['voting_closed_at'] ?? null,
    ];
}
