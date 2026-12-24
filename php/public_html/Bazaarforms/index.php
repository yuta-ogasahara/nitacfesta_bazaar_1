<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

/** 投票画面（残高・団体一覧・増減ボタン・投票履歴） */

$sessionId = current_session_id();
$str = static fn (string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
$tap = $str('tap');
$voted = $str('voted');
$err = $str('err');

try {
    ['orgs' => $orgs, 'view' => $view, 'voting' => $voting] = load_home_data($sessionId, true);
} catch (Throwable $e) {
    log_error('home', $e);
    page_head(site_name());
    ?>
<main>
<h1><?= h(site_name()) ?></h1>
<div class="banner warn">読み込みに失敗しました。投票権は失われていません。少し待って、再読み込みしてください。</div>
<a class="btn" href="<?= h(url('/')) ?>">再読み込み</a>
</main>
<?php
    page_foot();
    exit;
}

$balance = $view['balance'];
$orgName = array_column($orgs, 'name', 'id');

// 1 回だけ出すメッセージ（JavaScript が URL から ?tap= などを消し、別のタブに移ったら消す）
$flash = null;
$votedCount = preg_match('/^[0-9]{1,9}\z/', $voted) ? (int) $voted : 0;
if ($votedCount > 0) {
    $flash = ['ok', "{$votedCount}票を投票しました。ありがとうございました！"];
} elseif ($tap === 'ok') {
    $flash = ['ok', '投票権を1個獲得しました！'];
} elseif ($tap === 'already') {
    $flash = ['ok', 'この投票権は受け取り済みです。'];
} elseif ($err === 'insufficient') {
    $flash = ['err', '投票権が足りません。画面を更新しました。'];
} elseif ($err === 'closed') {
    $flash = ['err', '投票は締め切られました。'];
} elseif ($err === 'invalid') {
    $flash = ['err', '投票内容に誤りがあります。画面を更新しました。'];
}

const HOWTO_STEPS = [
    ['バザーで商品を買う', 'お店で食品などを購入します。'],
    ['スマホをタッチする', 'お店にある「投票用タグ」にスマホをかざし、画面に出てきた通知（リンク）を開きます。'],
    ['票をゲット！', '1回タッチするごとに「1票」もらえます。いろんなお店を回って、票をたくさん貯めることもできます。'],
    ['好きな団体に投票する', 'この画面から、一番おいしかった・応援したいお店に貯めた票を投票してください！'],
];

page_head(site_name());
?>
<main class="home" id="home"
  data-home="<?= h(url('/')) ?>"
  data-state-url="<?= h(url('/api/state')) ?>"
  data-balance="<?= $balance ?>"
  data-closed="<?= $voting['closed'] ? '1' : '0' ?>"
  data-history="<?= count($view['history']) ?>">
<?= festa_logo() ?>
<h1><?= h(site_name()) ?></h1>

<div class="howto-open"><button type="button" id="howto-open">使い方</button></div>
<div class="modal-bg" id="howto" role="dialog" aria-modal="true" aria-labelledby="howto-title" hidden>
  <div class="modal howto">
    <h2 id="howto-title" style="margin-top:0">バザー王 投票のしかた</h2>
    <ol class="howto-steps">
<?php foreach (HOWTO_STEPS as $i => [$title, $body]): ?>
      <li>
        <span class="howto-num"><?= $i + 1 ?></span>
        <div>
          <div class="howto-title"><?= h($title) ?></div>
          <p><?= h($body) ?></p>
        </div>
      </li>
<?php endforeach; ?>
    </ol>
    <div class="actions"><button class="btn" type="button" data-close>閉じる</button></div>
  </div>
</div>

<?php if ($flash !== null): ?>
<div class="banner <?= $flash[0] ?>" id="flash"><?= h($flash[1]) ?></div>
<?php endif; ?>

<div class="modal-bg stale-bg" id="stale" role="dialog" aria-modal="true" hidden>
  <div class="modal stale">
    <h2 style="margin-top:0">このタブは古くなりました</h2>
    <p>新しいタブが開かれました。投票権はどのタブでも共通なので、このタブは閉じて大丈夫です。</p>
    <div class="actions"><button class="btn" type="button" id="stale-continue">このタブで続ける</button></div>
  </div>
</div>

<?php /* 残高と投票先は「何票をどこに入れるか」というひとつながりの操作なので、1 つのブロックにまとめて線で区切る */ ?>
<section class="card panel">
  <div class="balance">
    <div class="label">あなたの投票権</div>
    <div><span class="num"><?= $balance ?></span><span class="unit">票</span></div>
  </div>
  <hr class="panel-divider">
<?php if ($voting['preparing']): ?>
  <div class="empty">
    <p class="big">ただいま準備中です</p>
    <p>投票の受け付けはまだ始まっていません。</p>
  </div>
<?php elseif ($voting['closed']): ?>
  <div class="empty">
    <p class="big">投票は締め切りました</p>
    <p>ご参加ありがとうございました。結果の発表をお待ちください。</p>
  </div>
<?php elseif ($balance === 0): ?>
  <div class="empty">
    <p class="big">食品を購入して<br>タグにタッチしてください</p>
    <p>購入1回につき1票もらえます。<br>あとからまとめて投票できます。</p>
  </div>
<?php else: ?>
  <div id="vote-form" data-balance="<?= $balance ?>" data-api="<?= h(url('/api/vote')) ?>">
    <div class="banner" id="vote-msg" hidden></div>
    <div class="vote-select">
      <h2 style="margin-top:0">投票先を選ぶ</h2>
<?php if (count($orgs) === 0): ?>
      <p>現在、投票先の団体はありません。</p>
<?php endif; ?>
<?php foreach ($orgs as $o): ?>
      <div class="org" data-id="<?= (int) $o['id'] ?>" data-name="<?= h($o['name']) ?>">
        <div class="info">
          <div class="name"><?= h($o['name']) ?></div>
<?php if (($o['description'] ?? '') !== ''): ?>
          <div class="desc"><?= h($o['description']) ?></div>
<?php endif; ?>
        </div>
        <div class="stepper">
          <button type="button" data-delta="-1" aria-label="<?= h($o['name']) ?>を1票減らす" disabled>−</button>
          <span class="count" aria-live="polite">0</span>
          <button type="button" data-delta="1" aria-label="<?= h($o['name']) ?>に1票追加">＋</button>
        </div>
      </div>
<?php endforeach; ?>
    </div>

    <div class="footer-bar">
      <div class="inner">
        <div class="summary">選択中 <strong id="vote-total">0</strong> 票 ／ 残り <strong id="vote-remaining"><?= $balance ?></strong> 票</div>
        <button class="btn" type="button" id="vote-open" disabled>投票する</button>
      </div>
    </div>

    <div class="modal-bg" id="vote-confirm" role="dialog" aria-modal="true" hidden>
      <div class="modal">
        <h2 style="margin-top:0">この内容で投票しますか？</h2>
        <ul id="vote-confirm-list"></ul>
        <div class="banner err" style="margin-bottom:0">確定後は取り消せません。</div>
        <div class="banner warn" id="vote-confirm-warn" style="margin-top:12px" hidden></div>
        <div class="actions">
          <button class="btn" type="button" id="vote-submit"></button>
          <button class="btn secondary" type="button" id="vote-cancel">戻る</button>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>
</section>

<?php if (count($view['history']) > 0): ?>
<section class="card">
  <h2 style="margin-top:0">あなたの投票履歴</h2>
  <ul class="history">
<?php foreach ($view['history'] as $item): ?>
    <li><?= h($orgName[$item['organizationId']] ?? '（終了した団体）') ?>：<?= $item['count'] ?>票</li>
<?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="notice">
  <div style="font-weight:bold;margin-bottom:8px">⚠️ ご注意（必ずお読みください）</div>
  <ul style="margin:0;padding-left:1.5rem;line-height:1.6">
    <li>iPhoneの方は「Safari」、Androidの方は「Chrome」をご利用ください。</li>
    <li>シークレットモード（プライベートブラウズ）は使用しないでください。</li>
    <li>途中で別のブラウザやスマホに変えると、集めた票がすべて消えてしまい復旧できません。</li>
    <li>必ず、最初にタッチした時と同じブラウザのまま投票を完了させてください。</li>
  </ul>
</section>
</main>
<?php page_foot(['home.js']);
