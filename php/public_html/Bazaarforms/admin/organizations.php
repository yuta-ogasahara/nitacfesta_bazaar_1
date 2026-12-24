<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/** 投票先の団体の追加・変更・並べ替え・削除 */

admin_begin();
$error = handle_admin_post(static function (): string {
    $id = (int) post_string('id');
    switch (post_string('action')) {
        case 'add':
            add_organizations(post_string('list'));
            $msg = 'added';
            break;
        case 'up':
        case 'down':
            move_organization($id, post_string('action') === 'up' ? -1 : 1);
            $msg = 'moved';
            break;
        case 'delete':
            delete_organization($id);
            $msg = 'deleted';
            break;
        case 'save':
            update_organization($id, post_string('name'), post_string('description'), post_string('active') === '1');
            $msg = 'saved';
            break;
        default:
            throw new InputError('操作が分かりません。もう一度お試しください。');
    }
    clear_summary_cache();
    return '/admin/organizations?msg=' . $msg;
});
$orgs = list_organizations();
$failedId = $error !== null && post_string('action') === 'save' ? (int) post_string('id') : 0;

admin_page_head('団体', '/admin/organizations');
?>
<main>
<h1>団体</h1>
<?php admin_messages(['added' => '追加しました。', 'saved' => '保存しました。', 'moved' => '並べ替えました。', 'deleted' => '削除しました。'], $error); ?>
<section class="card">
<h2 style="margin-top:0">投票先の団体（<?= count($orgs) ?>）</h2>
<p class="help">投票画面に、上から順に表示されます。</p>
<?php if ($orgs === []): ?>
<p>まだ団体がありません。下の「団体を追加する」から登録してください。</p>
<?php endif; ?>
<?php foreach ($orgs as $i => $o):
    // 入力の誤りがあった行は、入力した内容を残す
    $failed = $o['id'] === $failedId;
    $name = $failed ? post_string('name') : $o['name'];
    $description = $failed ? post_string('description') : $o['description'];
    $active = $failed ? post_string('active') === '1' : (bool) $o['is_active'];
?>
<form method="post" class="row-form<?= $active ? '' : ' off' ?>">
  <input type="hidden" name="id" value="<?= $o['id'] ?>">
  <?php /* Enter キーで送ったときに「保存」になるよう、見えない保存ボタンを最初に置く */ ?>
  <button name="action" value="save" class="default-submit" tabindex="-1" aria-hidden="true">保存</button>
  <div class="move">
    <button name="action" value="up" aria-label="<?= h($o['name']) ?>を上へ"<?= $i === 0 ? ' disabled' : '' ?>>↑</button>
    <button name="action" value="down" aria-label="<?= h($o['name']) ?>を下へ"<?= $i === count($orgs) - 1 ? ' disabled' : '' ?>>↓</button>
  </div>
  <label>団体名<input name="name" value="<?= h($name) ?>" maxlength="100" required></label>
  <label>説明（なくてもよい）<input name="description" value="<?= h($description) ?>" maxlength="200"></label>
  <label class="check"><input type="checkbox" name="active" value="1"<?= $active ? ' checked' : '' ?>>投票先に出す</label>
  <div class="row-actions">
    <button name="action" value="save" class="btn small">保存</button>
<?php if ($o['vote_rows'] === 0): ?>
    <button name="action" value="delete" class="btn small secondary" formnovalidate
      data-confirm="「<?= h($o['name']) ?>」を削除しますか？<?= $o['tags'] > 0 ? 'タグ' . $o['tags'] . '枚の割り当ても外れます。' : '' ?>">削除</button>
<?php endif; ?>
  </div>
</form>
<?php endforeach; ?>
</section>

<section class="card">
<h2 style="margin-top:0">団体を追加する</h2>
<form method="post">
  <input type="hidden" name="action" value="add">
  <label class="field">1行に1団体。説明も付けるときは「団体名、説明」と書きます。Excelの2列をそのまま貼り付けることもできます。
  <textarea name="list" rows="6" placeholder="1年1組、焼きそば&#10;1年2組、たこ焼き&#10;軽音楽部" required><?= h($error !== null ? post_string('list') : '') ?></textarea></label>
  <button class="btn small">追加する</button>
</form>
</section>
</main>
<?php page_foot(['confirm.js']);
