<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

require_admin();

try {
    $stores = sb_select('stores', ['select' => 'uid,name', 'order' => 'name.asc']);
} catch (Throwable $e) {
    log_error('admin', $e);
    $stores = null;
}

page_head('管理画面 | 明石高専祭バザー王投票', 'admin');
?>
<main id="admin"
  data-stats-url="<?= h(url('/api/admin/stats')) ?>"
  data-suspicious-url="<?= h(url('/api/admin/suspicious')) ?>"
  data-voting-url="<?= h(url('/api/admin/voting')) ?>"
  data-export-url="<?= h(url('/api/admin/export')) ?>">
<h1>管理画面</h1>
<div id="dashboard"><p id="dashboard-loading">読み込み中…</p></div>
<section class="card">
<h2 style="margin-top:0">QRコードのページ（NFCが読めないスマホ用）</h2>
<p style="font-size:0.85rem;color:var(--muted);margin-top:0">
  お店のスタッフがこのリンクを開くと、そのお店のQRコードが出ます。QRコードは1回使われると自動で次のものに変わり、90秒で期限が切れます。
  リンクを知っている人は誰でもQRコードを出せるので、各お店の担当者にだけ渡してください。1つのお店では1台だけで開いてください。
</p>
<?php if ($stores === null): ?>
<p class="banner err">店舗の一覧を読み込めませんでした。再読み込みしてください。</p>
<?php else: ?>
<table>
<thead><tr><th>店舗</th><th>リンク</th></tr></thead>
<tbody>
<?php foreach ($stores as $s): $link = qr_page_url($s['uid']); ?>
<tr><td><?= h($s['name']) ?></td><td><a href="<?= h($link) ?>" target="_blank" rel="noopener" style="word-break:break-all;font-size:0.8rem"><?= h($link) ?></a></td></tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
</section>
</main>
<?php page_foot(['admin.js']);
