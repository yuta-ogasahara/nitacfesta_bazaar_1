<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 前の年の記録のダウンロード。?id=...&file=organizations.csv */

admin_begin();
allow_methods('GET');
$id = is_string($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
$file = is_string($_GET['file'] ?? null) ? $_GET['file'] : '';
$content = preg_match('/^[a-z_]+\.(csv|json)\z/', $file) ? read_archive_file($id, $file) : null;
if ($content === null) {
    http_response_code(404);
    exit('not found');
}
no_store();
header('Content-Type: ' . (str_ends_with($file, '.csv') ? 'text/csv' : 'application/json') . '; charset=utf-8');
header("Content-Disposition: attachment; filename=\"archive{$id}-{$file}\"");
echo $content;
