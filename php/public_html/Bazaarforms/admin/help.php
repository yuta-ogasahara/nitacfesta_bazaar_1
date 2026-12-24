<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 使い方。文章は bazaar-app/manual.md（README の運営向けの部分と同じ） */

admin_begin();
allow_methods('GET');
$md = (string) file_get_contents(APP_DIR . '/manual.md');
preg_match_all('/^## (.+)$/m', $md, $m);

admin_page_head('使い方', '/admin/help');
?>
<main class="manual">
<h1>使い方</h1>
<nav class="card" aria-label="目次"><ul>
<?php foreach ($m[1] as $title): ?>
<li><a href="#<?= h(markdown_slug($title)) ?>"><?= h($title) ?></a></li>
<?php endforeach; ?>
</ul></nav>
<article class="card">
<?= markdown_html($md) ?>
</article>
</main>
<?php page_foot();
