<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 以前の Supabase 版からの引っ越し。DB が空で、config.php に Supabase の設定があるときだけ使える */

admin_begin();
if (!import_available()) {
    redirect_to('/admin/');
}
$error = handle_admin_post(static function (): string {
    error_log('[admin] imported: ' . json_encode(import_from_supabase(), JSON_UNESCAPED_UNICODE));
    return '/admin/?msg=imported';
});
admin_page_head('以前のデータの取り込み', '');
?>
<main class="narrow">
<h1>以前のデータの取り込み</h1>
<?php admin_messages([], $error); ?>
<section class="card">
<p>Supabase にある団体・タグ・タップ・投票の記録を、このサーバーのデータベースに写します。Supabase のデータは変わりません。</p>
<p>取り込んだあとは「締め切り済み」の状態になります。1分ほどかかることがあります。</p>
<form method="post"><button class="btn">取り込む</button></form>
</section>
<p class="help">取り込まずに空の状態から始めるときは、config.php の supabase_url の行を消してください。</p>
</main>
<?php page_foot();
