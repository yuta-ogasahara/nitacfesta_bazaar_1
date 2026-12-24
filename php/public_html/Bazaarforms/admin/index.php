<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 集計・締め切り・不正の確認 */

admin_begin();
if (import_available()) {
    redirect_to('/admin/import');
}
admin_page_head('集計', '/admin/');
?>
<main id="admin"
  data-stats-url="<?= h(url('/api/admin/stats')) ?>"
  data-suspicious-url="<?= h(url('/api/admin/suspicious')) ?>"
  data-voting-url="<?= h(url('/api/admin/voting')) ?>"
  data-export-url="<?= h(url('/api/admin/export')) ?>">
<h1>集計</h1>
<?php admin_messages(['imported' => '以前のデータを取り込みました。件数が合っているか確かめてください。'], null); ?>
<div id="dashboard"><p id="dashboard-loading">読み込み中…</p></div>
</main>
<?php page_foot(['admin.js']);
