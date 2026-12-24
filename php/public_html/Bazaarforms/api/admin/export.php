<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

/** CSV エクスポート。?type=organizations | stores | suspicious | excluding_high | taps | votes */

require_admin();
allow_methods('GET');

$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'organizations';
try {
    $result = build_export($type);
} catch (Throwable $e) {
    log_error('admin', 'export failed: ' . $e->getMessage());
    send_json(['error' => 'failed'], 503);
}
if ($result === null) {
    send_json(['error' => 'unknown type'], 400);
}

$stamp = gmdate('Y-m-d\TH-i-s') . '-' . sprintf('%03d', (int) (microtime(true) * 1000) % 1000) . 'Z';
no_store();
header('Content-Type: text/csv; charset=utf-8');
header("Content-Disposition: attachment; filename=\"{$type}-{$stamp}.csv\"");
echo to_csv($result[0], $result[1]);
