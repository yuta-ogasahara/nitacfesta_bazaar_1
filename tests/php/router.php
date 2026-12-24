<?php
// テスト用: php -S で .htaccess と同じ URL にする
$path = preg_replace('#^/Bazaarforms#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = dirname(__DIR__, 2) . '/php/public_html/Bazaarforms';
if (preg_match('#^/(t|tap-error|qr|logo|api/(vote|state|qr)|api/admin/(stats|suspicious|voting|export|tagwriter)|admin/(organizations|tags|tag|year|writer|settings|help|archive|import))$#', $path)) {
    require $root . $path . '.php';
} elseif ($path === '/' || $path === '/admin/') {
    require $root . $path . 'index.php';
} elseif (preg_match('#^/assets/[\w.-]+$#', $path) && is_file($root . $path)) {
    header('Content-Type: ' . ['css' => 'text/css', 'js' => 'text/javascript', 'png' => 'image/png'][pathinfo($path, PATHINFO_EXTENSION)]);
    readfile($root . $path);
} else {
    http_response_code(404);
}
