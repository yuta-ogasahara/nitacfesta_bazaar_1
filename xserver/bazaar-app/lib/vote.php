<?php
declare(strict_types=1);

const VOTE_KEY_RE = '/^[A-Za-z0-9_-]{8,100}\z/';
const VOTE_MAX_ALLOCATIONS = 100;
const VOTE_MAX_COUNT = 10000;
const JS_MAX_SAFE_INTEGER = 9007199254740991;

/**
 * リクエストボディ（json_decode(..., true) の結果）の検証。残高チェックはサーバー側 DB 関数で行う。
 * 戻り値: ['idempotencyKey' => string, 'allocations' => [['organizationId' => int, 'count' => int], ...]]
 */
function parse_vote_request(mixed $body): ?array
{
    if (!is_array($body)) {
        return null;
    }
    $key = $body['idempotencyKey'] ?? null;
    $allocations = $body['allocations'] ?? null;
    if (!is_string($key) || !preg_match(VOTE_KEY_RE, $key)) {
        return null;
    }
    if (!is_array($allocations) || !array_is_list($allocations)
        || count($allocations) === 0 || count($allocations) > VOTE_MAX_ALLOCATIONS) {
        return null;
    }

    $seen = [];
    $result = [];
    foreach ($allocations as $a) {
        if (!is_array($a)) {
            return null;
        }
        $orgId = $a['organizationId'] ?? null;
        $count = $a['count'] ?? null;
        if (!is_int($orgId) || $orgId <= 0 || $orgId > JS_MAX_SAFE_INTEGER) {
            return null;
        }
        if (!is_int($count) || $count <= 0 || $count > VOTE_MAX_COUNT) {
            return null;
        }
        if (isset($seen[$orgId])) {
            return null;
        }
        $seen[$orgId] = true;
        $result[] = ['organizationId' => $orgId, 'count' => $count];
    }
    return ['idempotencyKey' => $key, 'allocations' => $result];
}
