<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

/** 投票の締め切り / 再開。body: {"closed": true | false} */

require_admin();
allow_methods('POST');

// Basic 認証の資格情報はブラウザが自動で送るため、他サイトからの送信（CSRF）を拒否する
if (!same_origin(required: true)) {
    send_json(['error' => 'forbidden'], 403);
}
if (!str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    send_json(['error' => 'unsupported'], 415);
}

$body = read_json_body();
if (!is_array($body) || !is_bool($body['closed'] ?? null)) {
    send_json(['error' => 'invalid'], 400);
}

try {
    $state = set_voting_closed($body['closed']);
    error_log('[admin] voting ' . (($state['closed'] ?? false) ? 'closed' : 'reopened'));
    send_json($state);
} catch (Throwable $e) {
    log_error('admin', $e);
    send_json(['error' => 'failed'], 503);
}
