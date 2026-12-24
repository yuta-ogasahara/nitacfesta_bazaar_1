<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** タグの一覧・「タッチで登録」の開始・QR ページのリンク */

admin_begin();
$error = handle_admin_post(static function (): string {
    switch (post_string('action')) {
        case 'mode_on':
            set_tag_mode(true);
            return '/admin/tags?msg=on';
        case 'mode_off':
            set_tag_mode(false);
            return '/admin/tags?msg=off';
        default:
            throw new InputError('操作が分かりません。もう一度お試しください。');
    }
});
$tags = list_tags();
$tagged = array_filter(array_column($tags, 'organization_id'), static fn ($id): bool => $id !== null);
$missing = array_filter(list_active_organizations(), static fn (array $o): bool => !in_array($o['id'], $tagged, true));
$on = tag_mode_on();

admin_page_head('タグ・QR', '/admin/tags');
?>
<main>
<h1>タグ・QR</h1>
<?php admin_messages(['on' => '「タッチで登録」を始めました。', 'off' => '「タッチで登録」を終わりました。',
    'saved' => 'タグを保存しました。', 'deleted' => 'タグの登録を消しました。'], $error); ?>

<section class="card<?= $on ? ' mode-on' : '' ?>">
<h2 style="margin-top:0">タッチで登録<?= $on ? '：受付中' : '' ?></h2>
<?php if ($on): ?>
<p><strong>このスマホでタグにタッチしてください。</strong>通知を開くと、どの団体のタグにするかを選ぶ画面が出ます。続けて次のタグにもタッチできます。</p>
<p class="help">このスマホだけの状態で、30分で自動で終わります。その間、このスマホは投票権をもらえません。</p>
<form method="post"><button name="action" value="mode_off" class="btn small secondary">終わる</button></form>
<?php else: ?>
<p>スマホでこのページを開いてボタンを押してから、タグにタッチすると、タグの団体を決めたり変えたりできます。</p>
<p class="help">iPhone は Safari、Android は Chrome で開いてください。タグにタッチしたときに開くブラウザと同じでないと登録できません。</p>
<form method="post"><button name="action" value="mode_on" class="btn small">タッチで登録を始める</button></form>
<?php endif; ?>
</section>

<section class="card">
<h2 style="margin-top:0">タグを増やす</h2>
<p>買ったばかりのタグは、使う前に書き込みが要ります。PC とカードリーダーを使います。</p>
<a class="btn small secondary" href="<?= h(url('/admin/writer')) ?>">新しいタグの書き込み</a>
</section>

<?php if ($missing !== []): ?>
<div class="banner warn">まだタグがない団体：<?= h(implode('、', array_column($missing, 'name'))) ?></div>
<?php endif; ?>

<section class="card">
<h2 style="margin-top:0">登録済みのタグ（<?= count($tags) ?>）</h2>
<?php if ($tags === []): ?>
<p>まだタグがありません。上の「タッチで登録」から登録してください。</p>
<?php else: ?>
<div class="scroll"><table>
<thead><tr><th>団体・名前</th><th></th><th>UID</th><th class="num">タップ</th><th>最後のタップ</th><th>QRページ</th></tr></thead>
<tbody>
<?php foreach ($tags as $t): ?>
<tr<?= $t['is_active'] ? '' : ' class="off"' ?>>
  <td><strong><?= h($t['name']) ?></strong><?= $t['is_active'] ? '' : '（停止中）' ?></td>
  <td><a href="<?= h(url('/admin/tag?uid=' . $t['uid'])) ?>">変更</a></td>
  <td><code><?= h($t['uid']) ?></code></td>
  <td class="num"><?= $t['taps'] ?></td>
  <td><?= h(plain_time($t['last_tap_at'])) ?></td>
  <td><?php if ($t['is_active']): ?><a href="<?= h(qr_page_url($t['uid'])) ?>" target="_blank" rel="noopener">開く</a><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php endif; ?>
<p class="help"><strong>QRページ</strong>は、NFCが読めないスマホの来場者のためのものです。お店のスタッフが開いて見せます。QRコードは1回使われると次のものに変わり、一定時間で期限が切れます。
リンクを知っている人は誰でもQRコードを出せるので、各お店の担当者にだけ渡し、1つのお店では1台だけで開いてください。</p>
</section>
</main>
<?php page_foot();
