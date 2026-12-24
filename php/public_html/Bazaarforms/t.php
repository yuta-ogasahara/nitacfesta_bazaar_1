<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

/**
 * タグから開かれる URL。
 *   GET  … CMAC を確認するだけで投票権は消費しない。
 *          リンクプレビュー等の自動アクセスで消費されないよう、ブラウザに POST を送らせるページを返す。
 *   POST … GET のページから自動送信される。ここで初めて投票権を付与する。
 */

allow_methods('GET', 'POST');
$sessionId = current_session_id();

function load_key(): ?string
{
    try {
        return parse_key(config('sdm_mac_key'));
    } catch (Throwable $e) {
        log_error('tap', 'sdm_mac_key misconfigured');
        return null;
    }
}

/** DB 障害時: 同じ URL で再試行できるエラー画面へ（uid+ctr は未消費なので投票権は失われない） */
function retryable(array $query): never
{
    $qs = http_build_query([
        'uid' => is_string($query['uid']) ? $query['uid'] : '',
        'ctr' => is_string($query['ctr']) ? $query['ctr'] : '',
        'cmac' => is_string($query['cmac']) ? $query['cmac'] : '',
    ]);
    redirect_to('/tap-error?reason=retry&next=' . rawurlencode('/t?' . $qs));
}

if (request_method() === 'GET') {
    $query = ['uid' => $_GET['uid'] ?? null, 'ctr' => $_GET['ctr'] ?? null, 'cmac' => $_GET['cmac'] ?? null];
    $key = load_key();
    if ($key === null) {
        retryable($query);
    }
    $params = check_tap_url($query, $key);
    if ($params === null) {
        redirect_to('/tap-error?reason=invalid');
    }
    // 管理画面の「タッチで登録」中のスマホなら、投票権を付けずにタグの登録画面へ
    if (tag_mode_on() && $params['ctr'] < QR_CTR_BASE) {
        redirect_to('/admin/tag?' . http_build_query(['uid' => $params['uid'], 'ctr' => $params['ctrHex'], 'cmac' => $params['cmac']]));
    }
    if (qr_expired($params)) {
        redirect_to('/tap-error?reason=expired');
    }
    no_store();
    header('Content-Type: text/html; charset=utf-8');
    echo render_claim_page($params, url('/t'));
    exit;
}

// ---- POST ----
if (!same_origin()) {
    redirect_to('/tap-error?reason=invalid');
}
$query = ['uid' => $_POST['uid'] ?? null, 'ctr' => $_POST['ctr'] ?? null, 'cmac' => $_POST['cmac'] ?? null];

$key = load_key();
if ($key === null) {
    retryable($query);
}

$result = process_tap($query, $sessionId, $key, 'redeem_tap');
switch ($result['kind']) {
    case 'granted':
        redirect_to('/?tap=ok');
    case 'already_mine':
        redirect_to('/?tap=already');
    case 'used':
        redirect_to('/tap-error?reason=used');
    case 'closed':
        redirect_to('/tap-error?reason=closed');
    case 'preparing':
        redirect_to('/tap-error?reason=preparing');
    case 'disabled':
        redirect_to('/tap-error?reason=disabled');
    case 'invalid':
        redirect_to('/tap-error?reason=invalid');
    case 'expired':
        redirect_to('/tap-error?reason=expired');
    default:
        log_error('tap', $result['error']);
        retryable($query);
}
