<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

/**
 * NFC が読めないスマホ用の QR コードを出すページ（店のスタッフが開いて来場者に見せる）。
 * ?s=店舗のタグ UID&k=店舗ごとの鍵。リンクは管理画面に一覧がある。
 * QR は 1 回使われると自動で次の QR に変わる。
 */

allow_methods('GET');
$uid = qr_authorized_uid($_GET['s'] ?? null, $_GET['k'] ?? null);
if ($uid === null) {
    http_response_code(403);
    page_head('QRコード | ' . site_name());
    echo '<main><h1>QRコード</h1><div class="banner err">リンクが正しくありません。管理画面にある、お店ごとのリンクを開いてください。</div></main>';
    page_foot();
    exit;
}

try {
    $name = store_name($uid) ?? $uid;
} catch (Throwable $e) {
    log_error('qr', $e);
    $name = $uid;
}

page_head('QRコード（' . $name . '） | ' . site_name());
?>
<main id="qr"
  data-api="<?= h(url('/api/qr?' . http_build_query(['s' => $uid, 'k' => $_GET['k']]))) ?>"
  style="text-align:center">
<h1 style="margin-bottom:4px"><?= h($name) ?></h1>
<p style="margin:0 0 12px;font-weight:700">カメラでQRコードを読み取ってください</p>
<div class="card" style="padding:12px">
  <canvas id="qr-code" width="320" height="320" style="width:100%;max-width:340px;aspect-ratio:1;image-rendering:pixelated"></canvas>
  <div id="qr-status" style="font-size:1.05rem;font-weight:700;min-height:1.6em;margin-top:6px">読み込み中…</div>
  <div id="qr-timer" style="font-size:0.85rem;color:var(--muted)"></div>
</div>
<button class="btn secondary" type="button" id="qr-next">新しいQRコードにする</button>
<p class="notice" style="text-align:left;margin-top:16px">
  お店のスタッフ用のページです。1つのQRコードは1回しか使えず、使われると自動で次のQRコードに変わります。
  1回の買い物で1回だけ読み取ってもらってください。このページのリンクは、ほかの人に教えないでください。
</p>
</main>
<?php page_foot(['qrcode.js', 'qr.js']);
