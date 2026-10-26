<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

require_admin();

page_head('管理画面 | 明石高専祭バザー王投票', 'admin');
?>
<main id="admin"
  data-stats-url="<?= h(url('/api/admin/stats')) ?>"
  data-suspicious-url="<?= h(url('/api/admin/suspicious')) ?>"
  data-voting-url="<?= h(url('/api/admin/voting')) ?>"
  data-export-url="<?= h(url('/api/admin/export')) ?>">
<h1>管理画面</h1>
<div id="dashboard"><p id="dashboard-loading">読み込み中…</p></div>
</main>
<?php page_foot(['admin.js']);
