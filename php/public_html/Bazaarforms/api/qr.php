<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/**
 * QR ページが数秒ごとに呼ぶ。?s=UID&k=鍵&cur=表示中の QR の ctr
 *   表示中の QR が使われた / 表示の期限が来た → 新しい QR を返す
 *   まだ使われていない → 同じ QR を返す
 *   &new=1 → 使われていなくても新しい QR を返す
 */

allow_methods('GET');
$uid = qr_authorized_uid($_GET['s'] ?? null, $_GET['k'] ?? null);
if ($uid === null) {
    send_json(['error' => 'forbidden'], 403);
}

// 画面に出しておくのは期限の 30 秒前まで（読み取ってから開くまでの余裕を残す）
$showSec = qr_ttl() - 30;

try {
    $cur = $_GET['cur'] ?? null;
    if (!is_string($cur) || !preg_match(CTR_RE, $cur)) {
        send_json(qr_issue($uid) + ['used' => false]);
    }
    $ctr = (int) hexdec($cur);
    $age = qr_age($ctr);
    if ($age === null) {
        send_json(qr_issue($uid) + ['used' => false]);
    }
    if (qr_used($uid, $ctr)) {
        send_json(qr_issue($uid, $ctr) + ['used' => true]);
    }
    // new=1 は「新しいQRコードにする」ボタン
    if ($age >= $showSec || $age < -10 || ($_GET['new'] ?? '') === '1') {
        send_json(qr_issue($uid, $ctr) + ['used' => false]);
    }
    send_json(qr_payload($uid, $ctr) + ['used' => false]);
} catch (Throwable $e) {
    log_error('qr', $e);
    send_json(['error' => 'failed'], 503);
}
