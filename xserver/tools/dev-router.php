<?php
declare(strict_types=1);

/**
 * 手元で動かすときの php -S 用ルーター。public_html/Bazaarforms/.htaccess の書き換えを真似する。
 *   BAZAAR_CONFIG=xserver/bazaar-app/config.local.php \
 *     php -S localhost:8080 -t xserver/public_html xserver/tools/dev-router.php
 *   → http://localhost:8080/Bazaarforms/
 */

const BASE = '/Bazaarforms';
$docRoot = $_SERVER['DOCUMENT_ROOT'] . BASE;
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path !== BASE && !str_starts_with($path, BASE . '/')) {
    return false;
}
$rel = substr($path, strlen(BASE));

// Apache の DirectorySlash と同じく、フォルダは末尾に / を付けた URL へ移動させる
if ($rel === '' || $rel === '/admin') {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: ' . $path . '/' . ($qs !== '' ? "?$qs" : ''), true, 301);
    return true;
}

$routes = [
    '/' => 'index.php',
    '/t' => 't.php',
    '/tap-error' => 'tap-error.php',
    '/api/vote' => 'api/vote.php',
    '/api/state' => 'api/state.php',
    '/admin/' => 'admin/index.php',
    '/api/admin/stats' => 'api/admin/stats.php',
    '/api/admin/suspicious' => 'api/admin/suspicious.php',
    '/api/admin/voting' => 'api/admin/voting.php',
    '/api/admin/export' => 'api/admin/export.php',
];

if ($rel === '/_init.php') {
    http_response_code(403);
    return true;
}
if (isset($routes[$rel])) {
    $file = $docRoot . '/' . $routes[$rel];
    chdir(dirname($file));
    require $file;
    return true;
}
return false; // assets などはそのまま返す
