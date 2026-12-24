<?php
declare(strict_types=1);

/** 静的ファイルの URL。更新後に古いキャッシュが使われないよう、更新日時を付ける */
function asset(string $file): string
{
    $mtime = @filemtime(PUBLIC_DIR . '/assets/' . $file);
    return url('/assets/' . $file) . ($mtime ? '?v=' . $mtime : '');
}

function page_head(string $title, string $bodyClass = ''): void
{
    no_store();
    header('Content-Type: text/html; charset=utf-8');
    $title = h($title);
    $class = $bodyClass === '' ? '' : ' class="' . h($bodyClass) . '"';
    echo <<<HTML
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#fbec9d">
<title>{$title}</title>
<link rel="stylesheet" href="
HTML . h(asset('style.css')) . <<<HTML
">
</head>
<body{$class}>

HTML;
}

/** @param list<string> $scripts assets/ 内のスクリプト */
function page_foot(array $scripts = []): void
{
    foreach ($scripts as $s) {
        echo '<script src="' . h(asset($s)) . '" defer></script>' . "\n";
    }
    echo "</body>\n</html>\n";
}

/** ロゴ。最初のロゴの背景は透明なので、ページ背景（ロゴと同じ #FBEC9D）になじむ */
function festa_logo(): string
{
    $logo = logo_image();
    return $logo === null ? '' : '<div class="festa-logo"><img src="' . h($logo['src']) . '" alt="高専祭のロゴ" width="'
        . $logo['width'] . '" height="' . $logo['height'] . '" fetchpriority="high"></div>';
}

const ADMIN_PAGES = ['/admin/' => '集計', '/admin/organizations' => '団体', '/admin/tags' => 'タグ・QR', '/admin/year' => '年度の切り替え',
    '/admin/settings' => '設定', '/admin/help' => '使い方'];

/** 管理画面の各ページの先頭で呼ぶ。認証とテーブルの用意をしてから、見出しとメニューを出す */
function admin_page_head(string $title, string $current): void
{
    page_head($title . ' | 管理画面', 'admin');
    echo '<header class="admin-nav"><nav>';
    foreach (ADMIN_PAGES as $path => $label) {
        echo '<a href="' . h(url($path)) . '"' . ($path === $current ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    echo '</nav></header>';
}

/** 認証・テーブルの用意。DB につながらなければ、設定の確認を促す画面を出して終了する */
function admin_begin(): void
{
    require_admin();
    try {
        ensure_schema();
    } catch (Throwable $e) {
        admin_db_error($e);
    }
}

function admin_db_error(Throwable $e): never
{
    log_error('admin', $e);
    http_response_code(503);
    page_head('エラー | 管理画面', 'admin');
    echo '<main><h1>データベースにつながりません</h1><div class="banner err">少し待って再読み込みしてください。'
        . '直らないときは、XServer の「MySQL設定」と bazaar-app/config.php の db_host・db_name・db_user・db_password が合っているか確かめてください。</div></main>';
    page_foot();
    exit;
}

/**
 * 管理画面のフォームの送信を処理する。$handler は成功したら移動先のパスを返す。
 * 入力の誤りならメッセージを返すので、画面に出す
 */
function handle_admin_post(callable $handler): ?string
{
    allow_methods('GET', 'POST');
    if (request_method() !== 'POST') {
        return null;
    }
    // Basic 認証の資格情報はブラウザが自動で送るため、他サイトからの送信（CSRF）を拒否する
    if (!same_origin(required: true)) {
        http_response_code(403);
        exit('forbidden');
    }
    try {
        $path = $handler();
    } catch (InputError $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        log_error('admin', $e);
        return '保存できませんでした。もう一度お試しください。';
    }
    redirect_to($path);
}

function post_string(string $name): string
{
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
}

/** ?msg=... に対応する完了メッセージと、入力の誤りを出す */
function admin_messages(array $messages, ?string $error): void
{
    $msg = is_string($_GET['msg'] ?? null) ? ($messages[$_GET['msg']] ?? null) : null;
    if ($error !== null) {
        echo '<div class="banner err" role="alert">' . h($error) . '</div>';
    } elseif ($msg !== null) {
        echo '<div class="banner ok" role="status">' . h($msg) . '</div>';
    }
}

// ---------------------------------------------------------------- タッチで登録
const TAG_MODE_COOKIE = 'bz_tag_mode';
const TAG_MODE_SEC = 1800;

/**
 * このスマホが「タッチで登録」中か。タグの URL を登録画面へ移すだけで、登録画面には認証があるので、
 * 来場者がこの Cookie を自分で付けても何もできない。
 */
function tag_mode_on(): bool
{
    return ($_COOKIE[TAG_MODE_COOKIE] ?? '') === '1';
}

function set_tag_mode(bool $on): void
{
    setcookie(TAG_MODE_COOKIE, $on ? '1' : '', [
        'expires' => $on ? time() + TAG_MODE_SEC : 1,
        'path' => base_path() === '' ? '/' : base_path(),
        'secure' => (bool) config('cookie_secure'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
