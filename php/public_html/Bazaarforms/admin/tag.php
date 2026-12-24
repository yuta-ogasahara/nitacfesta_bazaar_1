<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/**
 * タグ 1 枚の登録・変更。?uid=...
 * 「タッチで登録」から来たときは ctr と cmac も付いていて、本物のタグをタッチしたことを確かめられる。
 */

admin_begin();
$source = request_method() === 'POST' ? $_POST : $_GET;
$uid = is_string($source['uid'] ?? null) ? strtoupper($source['uid']) : '';
if (!preg_match(UID_RE, $uid)) {
    redirect_to('/admin/tags');
}
$scan = parse_sun_params($uid, $source['ctr'] ?? null, $source['cmac'] ?? null);
if ($scan !== null && !verify_sun_mac(parse_key(config('sdm_mac_key')), $scan)) {
    $scan = null;
}
$tag = find_tag($uid);
// 登録していないタグは、本物をタッチしたときだけ登録できる
if ($tag === null && $scan === null) {
    redirect_to('/admin/tags');
}

$error = handle_admin_post(static function () use ($uid, $scan): string {
    if (post_string('action') === 'delete') {
        delete_tag($uid);
        return '/admin/tags?msg=deleted';
    }
    $target = post_string('target');
    if ($target === '') {
        throw new InputError('どの団体のタグにするか選んでください。');
    }
    save_tag($uid, $target === 'other' ? null : (int) $target, post_string('label'), post_string('active') === '1', $scan['ctr'] ?? null);
    return '/admin/tags?msg=saved';
});

$orgs = db_all('SELECT id, name FROM organizations ORDER BY sort_order, id');
if ($error !== null) {
    $target = post_string('target');
    $label = post_string('label');
    $active = post_string('active') === '1';
} else {
    $target = $tag === null ? '' : ($tag['organization_id'] === null ? 'other' : (string) $tag['organization_id']);
    $label = $tag['label'] ?? '';
    $active = (bool) ($tag['is_active'] ?? true);
}
$name = $tag === null ? '新しいタグ' : tag_display_name($uid, $tag['org_name'], $tag['label']);

admin_page_head('タグの登録', '/admin/tags');
?>
<main class="narrow">
<h1><?= h($name) ?></h1>
<?php admin_messages([], $error); ?>
<?php if ($scan !== null): ?>
<div class="banner ok">タグを正しく読み取れました<?= $tag === null ? '。このタグはまだ登録されていません。' : '。登録済みのタグです。' ?></div>
<?php endif; ?>
<section class="card">
<p class="help">UID <code><?= h($uid) ?></code></p>
<form method="post">
  <input type="hidden" name="uid" value="<?= h($uid) ?>">
<?php if ($scan !== null): ?>
  <input type="hidden" name="ctr" value="<?= h($scan['ctrHex']) ?>">
  <input type="hidden" name="cmac" value="<?= h($scan['cmac']) ?>">
<?php endif; ?>
  <label class="field">どの団体のタグにしますか？
  <select name="target" required>
    <option value="">選んでください</option>
<?php foreach ($orgs as $o): ?>
    <option value="<?= $o['id'] ?>"<?= $target === (string) $o['id'] ? ' selected' : '' ?>><?= h($o['name']) ?></option>
<?php endforeach; ?>
    <option value="other"<?= $target === 'other' ? ' selected' : '' ?>>団体に割り当てない（予備など）</option>
  </select></label>
  <label class="field">名前（団体に割り当てないときだけ。例：予備1）
  <input name="label" value="<?= h($label) ?>" maxlength="100"></label>
  <label class="check"><input type="checkbox" name="active" value="1"<?= $active ? ' checked' : '' ?>>このタグを使う（なくしたときは外すと、タッチしても票をもらえなくなります）</label>
  <button class="btn" style="margin-top:16px">保存</button>
</form>
</section>
<?php if ($tag !== null): ?>
<form method="post">
  <input type="hidden" name="uid" value="<?= h($uid) ?>">
  <button name="action" value="delete" class="btn secondary"
    data-confirm="このタグの登録を消しますか？ 登録を消しても、タグにタッチすると票はもらえます。使えなくするには「このタグを使う」を外してください。">登録を消す</button>
</form>
<?php endif; ?>
<p><a href="<?= h(url('/admin/tags')) ?>">タグの一覧へ戻る</a></p>
</main>
<?php page_foot(['confirm.js']);
