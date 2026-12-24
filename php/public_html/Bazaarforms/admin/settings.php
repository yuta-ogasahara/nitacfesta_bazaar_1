<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** サイト名・ロゴ・ログイン・QR リンク・不正判定の数字を変える */

admin_begin();
$error = handle_admin_post(static function (): string {
    $msg = post_string('action');
    match ($msg) {
        'name' => save_site_name(post_string('site_name')),
        'logo' => save_logo($_FILES['logo'] ?? null),
        'logo_default' => save_settings(['logo' => null, 'logo_meta' => null]),
        'logo_none' => save_settings(['logo' => null, 'logo_meta' => 'none']),
        'login' => save_admin_login(post_string('user'), post_string('password'), post_string('confirm')),
        'qr' => save_settings(['qr_link_salt' => bin2hex(random_bytes(8))]),
        'thresholds' => save_thresholds(array_map(static fn ($v): string => is_string($v) ? $v : '', $_POST)),
        'thresholds_default' => reset_thresholds(),
        // PHP の受け取り上限を超える大きさだと、中身が空で届く
        default => throw new InputError('保存できませんでした。画像を選んだときは、2MBまでの画像か確かめてください。'),
    };
    return '/admin/settings?msg=' . $msg;
});
$failed = $error !== null ? post_string('action') : '';
$logo = logo_image();
$user = $failed === 'login' ? post_string('user') : admin_user_name();

$number = static function (string $name) use ($failed): string {
    [$min, $max] = THRESHOLD_LIMITS[$name];
    $keys = ['suspicious_same_store_window_sec' => 'sameStoreWindowSec', 'suspicious_same_store_burst' => 'sameStoreBurst',
        'suspicious_same_store_total' => 'sameStoreTotal', 'suspicious_min_move_sec' => 'minMoveSec',
        'suspicious_self_vote_min_taps' => 'selfVoteMinTaps', 'suspicious_self_vote_percent' => 'selfVotePercent',
        'suspicious_total_taps' => 'totalTaps'];
    $unit = $name === 'suspicious_same_store_window_sec' ? 60 : 1;
    $value = $failed === 'thresholds' ? post_string($name) : (string) max(intdiv($min, $unit), (int) round(suspicious_thresholds()[$keys[$name]] / $unit));
    return '<input type="number" inputmode="numeric" class="num-input" name="' . $name . '" value="' . h($value)
        . '" min="' . intdiv($min, $unit) . '" max="' . intdiv($max, $unit) . '" required>';
};

admin_page_head('設定', '/admin/settings');
?>
<main class="narrow">
<h1>設定</h1>
<?php admin_messages([
    'name' => 'サイト名を保存しました。', 'logo' => 'ロゴを変えました。', 'logo_default' => '最初のロゴに戻しました。',
    'logo_none' => 'ロゴを出さないようにしました。', 'login' => 'ログインのユーザー名とパスワードを変えました。前の担当者は入れなくなりました。',
    'qr' => 'これまでのQRページのリンクを無効にしました。「タグ・QR」から新しいリンクを配ってください。',
    'thresholds' => '不正の判定の数字を保存しました。', 'thresholds_default' => '不正の判定の数字を標準に戻しました。',
], $error); ?>

<section class="card">
<h2 style="margin-top:0">サイト名</h2>
<form method="post">
  <label class="field">投票画面の見出しと、タブに出る名前
  <input name="site_name" maxlength="40" required value="<?= h($failed === 'name' ? post_string('site_name') : site_name()) ?>"></label>
  <button name="action" value="name" class="btn small">保存</button>
</form>
</section>

<section class="card">
<h2 style="margin-top:0">ロゴ</h2>
<?php if ($logo === null): ?>
<p>今は、ロゴを出していません。</p>
<?php else: ?>
<div class="logo-preview"><img src="<?= h($logo['src']) ?>" alt="今のロゴ" width="<?= $logo['width'] ?>" height="<?= $logo['height'] ?>"></div>
<?php endif; ?>
<form method="post" enctype="multipart/form-data">
  <label class="field">新しいロゴ（PNG・JPEG・WebP、2MBまで）
  <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required></label>
  <p class="help">背景が透明な横長の画像がきれいに見えます。画面の背景は黄色（#FBEC9D）です。</p>
  <button name="action" value="logo" class="btn small">このロゴにする</button>
</form>
<form method="post" class="inline-actions">
  <button name="action" value="logo_none" class="btn small secondary">ロゴを出さない</button>
  <button name="action" value="logo_default" class="btn small secondary">最初のロゴ（2026年）に戻す</button>
</form>
</section>

<section class="card">
<h2 style="margin-top:0">管理画面のログイン</h2>
<p class="help">担当者が替わったら変えてください。保存すると、新しいユーザー名とパスワードでログインし直す画面が出ます。</p>
<form method="post">
  <label class="field">ユーザー名<input name="user" value="<?= h($user) ?>" maxlength="50" autocomplete="username" autocapitalize="none" required></label>
  <label class="field">新しいパスワード（10文字以上）<input type="password" name="password" minlength="10" maxlength="72" autocomplete="new-password" required></label>
  <label class="field">新しいパスワード（もう一度）<input type="password" name="confirm" minlength="10" maxlength="72" autocomplete="new-password" required></label>
  <button name="action" value="login" class="btn small">変える</button>
</form>
</section>

<section class="card">
<h2 style="margin-top:0">QRページのリンク</h2>
<p>お店に配ったリンクがほかの人に広まったときや、新しい年度を始めるときに、全部のお店のリンクを作り直します。</p>
<form method="post"><button name="action" value="qr" class="btn small secondary"
  data-confirm="今までに配ったリンクは、全部のお店で使えなくなります。リンクを作り直しますか？">リンクを全部作り直す</button></form>
</section>

<section class="card">
<h2 style="margin-top:0">不正の判定の数字</h2>
<p class="help">「集計」の「不正が疑われるセッション」に使います。分からなければ、そのままで大丈夫です。</p>
<form method="post" class="thresholds">
  <h3>高</h3>
  <p>同じお店のタグに <?= $number('suspicious_same_store_window_sec') ?> 分以内で <?= $number('suspicious_same_store_burst') ?> 回以上タッチ</p>
  <p><?= $number('suspicious_self_vote_min_taps') ?> 回以上タッチし、その <?= $number('suspicious_self_vote_percent') ?> %以上が1つのお店で、票の同じ割合以上もそのお店に投票</p>
  <h3>中</h3>
  <p>同じお店のタグに合計 <?= $number('suspicious_same_store_total') ?> 回以上タッチ</p>
  <p>別のお店へ <?= $number('suspicious_min_move_sec') ?> 秒未満で続けてタッチ</p>
  <h3>参考</h3>
  <p>合計 <?= $number('suspicious_total_taps') ?> 回以上タッチ</p>
  <div class="inline-actions">
    <button name="action" value="thresholds" class="btn small">保存</button>
    <button name="action" value="thresholds_default" class="btn small secondary" formnovalidate>標準に戻す</button>
  </div>
</form>
</section>
</main>
<?php page_foot(['confirm.js']);
