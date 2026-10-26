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

/** 高専祭（NITAC FESTA 2026）のロゴ。背景は透明なので、ページ背景（ロゴと同じ #FBEC9D）になじむ */
function festa_logo(): string
{
    $src = h(asset('nitacfesta-logo.png'));
    return '<div class="festa-logo"><img src="' . $src . '" alt="NOVA NITAC FESTA 2026" width="1054" height="498" fetchpriority="high"></div>';
}
