<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

/** 管理画面の「設定」で登録したロゴの画像。URL の ?v= は画像ごとに変わるので、長くキャッシュさせてよい */

allow_methods('GET', 'HEAD');
$meta = json_decode(setting('logo_meta') ?? '', true);
$row = is_array($meta) ? db_one("SELECT value FROM app_settings WHERE name = 'logo'") : null;
if ($row === null || !in_array($meta['type'], LOGO_TYPES, true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $meta['type']);
header('Content-Length: ' . strlen($row['value']));
header('Cache-Control: public, max-age=31536000, immutable');
echo $row['value'];
