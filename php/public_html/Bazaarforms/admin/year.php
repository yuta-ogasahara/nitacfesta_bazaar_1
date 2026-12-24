<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 今年の記録を保存して空にし、次の年の準備を始める。前の年の記録もここからダウンロードする */

admin_begin();
$error = handle_admin_post(static function (): string {
    if (post_string('sure') !== '1') {
        throw new InputError('「投票の記録を空にします」にチェックを入れてください。');
    }
    start_new_year(post_string('label'), post_string('organizations') === 'clear');
    return '/admin/year?msg=done';
});
$voting = get_voting_status();
$summary = query_admin_summary()['summary'];
$archives = list_archives();
$files = ['organizations.csv' => '団体別得票', 'excluding_high.csv' => '「高」を除いた得票', 'stores.csv' => '店舗別タップ数',
    'suspicious.csv' => '要注意セッション', 'taps.csv' => '全タップ', 'votes.csv' => '全投票', 'backup.json' => '全データの控え'];

admin_page_head('年度の切り替え', '/admin/year');
?>
<main>
<h1>年度の切り替え</h1>
<?php admin_messages(['done' => '記録を保存して、新しい年度の準備を始めました。「団体」と「タグ・QR」を今年の内容にしてください。'], $error); ?>

<section class="card">
<h2 style="margin-top:0">新しい年度を始める</h2>
<p>今の記録（参加者 <?= $summary['sessions'] ?>人・タップ <?= $summary['taps'] ?>回・投票 <?= $summary['votes'] ?>票）をこのページに保存してから、空にします。</p>
<?php if (!$voting['closed']): ?>
<div class="banner warn">投票を受付中なので、切り替えできません。先に<a href="<?= h(url('/admin/')) ?>">集計</a>のページで投票を締め切ってください。</div>
<?php else: ?>
<ul>
  <li>切り替えたあとは「準備中」になります。集計のページで「投票の受付を始める」を押すまで、タッチも投票もできません。</li>
  <li>タグはそのまま使えます。これまでに使われたURLは、切り替えたあとも使えません。</li>
</ul>
<form method="post">
  <label class="field">保存する記録の名前（例：2026年度）
  <input name="label" maxlength="100" value="<?= h($error !== null ? post_string('label') : '') ?>" required></label>
  <fieldset>
    <legend>団体の一覧</legend>
    <label class="check"><input type="radio" name="organizations" value="keep"<?= post_string('organizations') !== 'clear' ? ' checked' : '' ?>>残す（あとで直す）</label>
    <label class="check"><input type="radio" name="organizations" value="clear"<?= post_string('organizations') === 'clear' ? ' checked' : '' ?>>空にする（タグの割り当ても外れます）</label>
  </fieldset>
  <label class="check"><input type="checkbox" name="sure" value="1" required>投票の記録を空にします（画面からは元に戻せません）</label>
  <button class="btn small" style="margin-top:12px">記録を保存して、新しい年度を始める</button>
</form>
<?php endif; ?>
</section>

<section class="card">
<h2 style="margin-top:0">前の年の記録</h2>
<?php if ($archives === []): ?>
<p>まだありません。</p>
<?php endif; ?>
<?php foreach ($archives as $a): ?>
<h3><?= h($a['label']) ?> <span class="help"><?= h(plain_time($a['created_at'])) ?> に保存</span></h3>
<p class="links"><?php foreach ($files as $file => $label): ?>
<a href="<?= h(url('/admin/archive?' . http_build_query(['id' => $a['id'], 'file' => $file]))) ?>"><?= h($label) ?></a>
<?php endforeach; ?></p>
<?php endforeach; ?>
</section>
</main>
<?php page_foot();
