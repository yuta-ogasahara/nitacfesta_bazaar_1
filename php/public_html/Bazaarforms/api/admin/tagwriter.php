<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

/**
 * 新品タグの書き込み。ブラウザはタグの応答を送り、次にタグへ送るデータを受け取る（lib/tagwriter.php）。
 *   {"assign": "organizations" | "spare", "state": ?, "response": ?} → {"state", "apdu"} | {"done"} | {"error"}
 */

require_admin();
allow_methods('POST');
if (!same_origin(required: true)) {
    send_json(['error' => 'forbidden'], 403);
}
if (!str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    send_json(['error' => 'unsupported'], 415);
}
$body = read_json_body();
$sealed = is_array($body) ? ($body['state'] ?? null) : false;
$response = is_array($body) ? ($body['response'] ?? '') : false;
if (!is_string($response) || !($sealed === null || is_string($sealed))) {
    send_json(['error' => 'invalid'], 400);
}

try {
    $r = tag_writer_step($sealed, $response);
    if (isset($r['done'])) {
        $r = ['done' => ['uid' => $r['done']['uid']] + register_written_tag($r['done'], ($body['assign'] ?? '') === 'organizations')];
        clear_summary_cache();
    }
    send_json($r);
} catch (InputError $e) {
    send_json(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    log_error('tagwriter', $e);
    send_json(['error' => 'サーバーでエラーが起きました。少し待って、タグを置き直してください。'], 503);
}
