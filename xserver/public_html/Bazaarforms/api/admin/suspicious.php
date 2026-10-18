<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

require_admin();
allow_methods('GET');

try {
    send_json(get_suspicious());
} catch (Throwable $e) {
    log_error('admin', $e);
    send_json(['error' => 'failed'], 503);
}
