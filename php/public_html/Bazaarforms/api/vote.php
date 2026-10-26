<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 投票確定（冪等性キー付き） */

allow_methods('POST');

// CSRF 対策（SameSite=Lax に加えて Origin を確認）
if (!same_origin()) {
    send_json(['status' => 'forbidden'], 403);
}

$sessionId = current_session_id();

$parsed = parse_vote_request(read_json_body());
if ($parsed === null) {
    send_json(['status' => 'invalid'], 400);
}

try {
    $result = sb_rpc('cast_votes', [
        'p_session' => $sessionId,
        'p_key' => $parsed['idempotencyKey'],
        'p_allocations' => array_map(static fn (array $a): array => [
            'organization_id' => $a['organizationId'],
            'count' => $a['count'],
        ], $parsed['allocations']),
    ]);
} catch (Throwable $e) {
    log_error('vote', $e);
    send_json(['status' => 'error'], 503);
}

$status = is_array($result) ? ($result['status'] ?? null) : null;
switch ($status) {
    case 'ok':
    case 'duplicate':
        send_json($result);
    case 'insufficient':
    case 'closed':
        send_json($result, 409);
    case 'no_session':
        send_json(['status' => 'insufficient', 'balance' => 0], 409);
    default:
        send_json(is_array($result) ? $result : ['status' => 'error'], 400);
}
