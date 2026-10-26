<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

require_admin();
allow_methods('GET');

try {
    // 集計は短時間使い回すが、締め切り状態は切り替え直後に古い値が出ないよう毎回読む（1 行だけなので軽い）
    $summary = get_admin_summary();
    $voting = get_voting_status();
} catch (Throwable $e) {
    log_error('admin', $e);
    send_json(['error' => 'failed'], 503);
}
send_json(['voting' => ['closed' => $voting['closed'], 'closed_at' => $voting['closedAt']]] + $summary);
