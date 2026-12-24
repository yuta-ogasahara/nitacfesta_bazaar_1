<?php
declare(strict_types=1);

/** README の運営向けの部分を、管理画面の「使い方」（php/bazaar-app/manual.md）に写す */
function manual_from_readme(): string
{
    $s = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
    $start = strpos($s, "## 最初に引き継ぐもの\n");
    $end = strpos($s, "\n---\n\n# 詳しい人向け\n");
    if ($start === false || $end === false) {
        throw new RuntimeException('README の見出しが変わっています。sync-manual.php も直してください');
    }
    return substr($s, $start, $end - $start);
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    file_put_contents(dirname(__DIR__, 2) . '/php/bazaar-app/manual.md', manual_from_readme());
}
