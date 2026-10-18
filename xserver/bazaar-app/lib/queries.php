<?php
declare(strict_types=1);

/** @return list<array{id:int, name:string, description:?string}> */
function list_active_organizations(): array
{
    return sb_select('organizations', [
        'select' => 'id,name,description',
        'is_active' => 'eq.true',
        'order' => 'sort_order.asc,id.asc',
    ]);
}

/** @return array{balance:int, totalEarned:int, history:list<array{organizationId:int, count:int, createdAt:string}>} */
function get_session_view(string $sessionId): array
{
    $s = sb_select('sessions', ['select' => 'balance,total_earned', 'id' => 'eq.' . $sessionId]);
    $v = sb_select('votes', [
        'select' => 'organization_id,count,created_at',
        'session_id' => 'eq.' . $sessionId,
        'order' => 'created_at.desc',
    ]);
    return [
        'balance' => (int) ($s[0]['balance'] ?? 0),
        'totalEarned' => (int) ($s[0]['total_earned'] ?? 0),
        'history' => array_map(static fn (array $r): array => [
            'organizationId' => (int) $r['organization_id'],
            'count' => (int) $r['count'],
            'createdAt' => (string) $r['created_at'],
        ], $v),
    ];
}

/** @return array{closed:bool, closedAt:?string} */
function get_voting_status(): array
{
    $rows = sb_select('settings', ['select' => 'voting_closed,voting_closed_at', 'id' => 'eq.true']);
    return [
        'closed' => (bool) ($rows[0]['voting_closed'] ?? false),
        'closedAt' => $rows[0]['voting_closed_at'] ?? null,
    ];
}
