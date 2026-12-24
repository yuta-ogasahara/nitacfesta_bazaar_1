<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 新品タグの書き込み（PC の Chrome / Edge とカードリーダー RC-S380 を使う） */

admin_begin();
allow_methods('GET');
$ready = tag_master_key() !== null;

admin_page_head('新しいタグの書き込み', '/admin/tags');
?>
<main class="narrow">
<h1>新しいタグの書き込み</h1>
<?php if (!$ready): ?>
<div class="banner warn">まだ使えません。タグの Key 0（マスターキー）が設定されていません。</div>
<section class="card">
<p>前の担当者から受け取った <code>nitacfesta-ntag-key0.txt</code> を開き、XServer の <code>bazaar-app/config.php</code> の最後の <code>];</code> のすぐ上に、次の行を足してください。</p>
<pre><code>'ntag_key0' => 'KEY0= のあとの32文字',</code></pre>
<p class="help">今あるタグを使うだけなら、この設定は要りません。</p>
</section>
<?php else: ?>
<div class="banner err" id="unsupported" hidden>このブラウザでは使えません。PC の Chrome か Edge で開いてください。</div>
<div id="writer" data-api="<?= h(url('/api/admin/tagwriter')) ?>">
<section class="card" id="writer-setup">
<ol>
  <li>カードリーダー（SONY RC-S380）を PC につなぐ</li>
  <li>新しいタグ（NTAG 424 DNA）を用意する</li>
  <li>下のボタンを押し、出てきた一覧から「RC-S380」か「NFC Port-100」を選ぶ</li>
</ol>
<fieldset>
  <legend>書き込んだタグをどうしますか？</legend>
  <label class="check"><input type="radio" name="assign" value="organizations" checked>まだタグがない団体に、上から順に割り当てる（全部にあれば予備にする）</label>
  <label class="check"><input type="radio" name="assign" value="spare">全部、予備にする</label>
</fieldset>
<button type="button" class="btn" id="writer-start">始める</button>
</section>
<section class="writer-status" id="writer-status" data-kind="wait" role="status" aria-live="assertive" hidden>
  <div class="big" id="writer-big"></div>
  <div id="writer-small"></div>
</section>
<section class="card" id="writer-result" hidden>
  <h2 style="margin-top:0">書き込んだタグ（<span id="writer-count">0</span>枚）</h2>
  <ol id="writer-list"></ol>
  <button type="button" class="btn small secondary" id="writer-stop">終わる</button>
</section>
</div>
<p class="help">書き込む住所：<code><?= h(tag_base_url()) ?></code></p>
<details class="card"><summary>リーダーが一覧に出ない・つながらないとき</summary>
<ul>
  <li>リーダーを挿し直し、このページを再読み込みする</li>
  <li>リーダーを使うほかのソフトを終わらせる</li>
  <li>Windows では、リーダーのドライバーを WinUSB に変える必要があります。<a href="https://zadig.akeo.ie/" rel="noopener">Zadig</a> で「List All Devices」を選び、リーダーを選んで WinUSB を入れます。その PC では、純正のソフトでリーダーが使えなくなります</li>
</ul></details>
<?php endif; ?>
<p><a href="<?= h(url('/admin/tags')) ?>">タグの一覧へ戻る</a></p>
</main>
<?php page_foot($ready ? ['rcs380.js', 'writer.js'] : []);
