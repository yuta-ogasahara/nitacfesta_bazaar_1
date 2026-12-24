<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

current_session_id();

const MESSAGES = [
    'used' => [
        'title' => 'このURLは使用済みです',
        'body' => 'この投票権は受け取り済みです。食品を購入したら、またタグにタッチしてください。',
    ],
    'invalid' => [
        'title' => '無効なURLです',
        'body' => 'タグの読み取りに失敗したか、URLが正しくありません。再度タッチしてください。',
    ],
    'expired' => [
        'title' => 'このQRコードは期限切れです',
        'body' => 'QRコードは読み取ってから時間がたつと使えなくなります。お店の人に新しいQRコードを見せてもらって、もう一度読み取ってください。',
    ],
    'cookie' => [
        'title' => 'Cookieが無効です',
        'body' => '投票権はCookieに保存します。設定でCookieを有効にしてから、再度タグにタッチしてください。',
    ],
    'closed' => [
        'title' => '投票は締め切りました',
        'body' => '投票の受け付けは終了しました。ご参加ありがとうございました。結果の発表をお待ちください。',
    ],
    'preparing' => [
        'title' => 'ただいま準備中です',
        'body' => '投票の受け付けはまだ始まっていません。始まってから、もう一度タグにタッチしてください。',
    ],
    'disabled' => [
        'title' => 'このタグは使えません',
        'body' => 'このタグは停止されています。お店の人に知らせてください。',
    ],
    'retry' => [
        'title' => '通信エラーが発生しました',
        'body' => '投票権は減っていません。電波の良い場所で、もう一度試してください。',
    ],
];

$reason = is_string($_GET['reason'] ?? null) ? $_GET['reason'] : '';
$next = is_string($_GET['next'] ?? null) ? $_GET['next'] : '';
$msg = MESSAGES[$reason] ?? MESSAGES['invalid'];
// 再試行先は自サイトの /t のみ許可（オープンリダイレクト防止）
$retryHref = $reason === 'retry' && str_starts_with($next, '/t?') ? url($next) : null;

page_head($msg['title'] . ' | ' . site_name());
?>
<main>
<?= festa_logo() ?>
<h1><?= h($msg['title']) ?></h1>
<div class="banner <?= $reason === 'retry' ? 'warn' : 'err' ?>"><?= h($msg['body']) ?></div>
<?php if ($retryHref !== null): ?>
<a class="btn" href="<?= h($retryHref) ?>" style="margin-bottom:12px">もう一度試す</a>
<?php endif; ?>
<a class="btn secondary" href="<?= h(url('/')) ?>">投票ページへ</a>
</main>
<?php page_foot();
