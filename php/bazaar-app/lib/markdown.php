<?php
declare(strict_types=1);

/**
 * 使い方のページ（manual.md）を HTML にする。manual.md で使っている書き方だけに対応する:
 * 見出し・段落・箇条書き・番号つき・表・``` のコード・区切り線・太字・`コード`・リンク
 */
function markdown_html(string $md): string
{
    preg_match_all('/^#{1,4} (.+)$/m', $md, $m);
    return markdown_blocks(preg_split('/\R/u', $md), array_flip(array_map('markdown_slug', $m[1])));
}

/** GitHub と同じ規則の見出しの id */
function markdown_slug(string $heading): string
{
    return str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}\p{M}_\- ]/u', '', mb_strtolower(trim($heading), 'UTF-8')));
}

/** @param array<string, int> $ids このページにある見出し。無い見出しへのリンクは文字だけにする */
function markdown_inline(string $text, array $ids): string
{
    // `コード` の中は飾りを付けないので、先に分ける
    $out = '';
    foreach (preg_split('/(`[^`]+`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        if ($i % 2 === 1) {
            $out .= '<code>' . h(substr($part, 1, -1)) . '</code>';
            continue;
        }
        $s = h($part);
        $s = preg_replace('/&lt;(https:\/\/[^\s&]+)&gt;/', '<a href="$1">$1</a>', $s);
        $s = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m) use ($ids): string {
            $ok = str_starts_with($m[2], 'https://') || ($m[2][0] === '#' && isset($ids[substr($m[2], 1)]));
            return $ok ? '<a href="' . $m[2] . '">' . $m[1] . '</a>' : $m[1];
        }, $s);
        $out .= $s;
    }
    return preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $out);
}

/** @param list<string> $lines */
function markdown_blocks(array $lines, array $ids): string
{
    $html = '';
    $n = count($lines);
    for ($i = 0; $i < $n;) {
        $line = $lines[$i];
        if (trim($line) === '') {
            $i++;
        } elseif (preg_match('/^(#{1,4}) (.+)$/', $line, $m)) {
            $tag = 'h' . max(2, strlen($m[1]));
            $html .= "<$tag id=\"" . h(markdown_slug($m[2])) . '">' . markdown_inline($m[2], $ids) . "</$tag>\n";
            $i++;
        } elseif (preg_match('/^---+$/', $line)) {
            $html .= "<hr>\n";
            $i++;
        } elseif (str_starts_with($line, '```')) {
            $code = [];
            for ($i++; $i < $n && !str_starts_with($lines[$i], '```'); $i++) {
                $code[] = $lines[$i];
            }
            $i++;
            $html .= '<pre><code>' . h(implode("\n", $code)) . "</code></pre>\n";
        } elseif ($line[0] === '|') {
            $rows = [];
            for (; $i < $n && str_starts_with($lines[$i], '|'); $i++) {
                $rows[] = array_map('trim', explode('|', trim($lines[$i], '| ')));
            }
            $row = static fn (array $cells, string $tag): string => '<tr>' . implode('', array_map(
                static fn (string $c): string => "<$tag>" . markdown_inline($c, $ids) . "</$tag>", $cells)) . '</tr>';
            $html .= '<table><thead>' . $row($rows[0], 'th') . '</thead><tbody>'
                . implode('', array_map(static fn (array $r): string => $row($r, 'td'), array_slice($rows, 2))) . "</tbody></table>\n";
        } elseif (preg_match('/^(- |\d+\. )/', $line, $m)) {
            $ordered = $m[1] !== '- ';
            $html .= $ordered ? '<ol>' : '<ul>';
            while ($i < $n && preg_match($ordered ? '/^(\d+\. )(.*)$/' : '/^(- )(.*)$/', $lines[$i], $m)) {
                $html .= '<li>' . markdown_inline($m[2], $ids);
                // 字下げした続き（間の空行も含む）は、この項目の中身
                $inner = [];
                for ($i++; $i < $n && (str_starts_with($lines[$i], '  ')
                    || (trim($lines[$i]) === '' && str_starts_with($lines[$i + 1] ?? '', '  '))); $i++) {
                    $inner[] = preg_replace('/^ {1,3}/', '', $lines[$i]);
                }
                $html .= ($inner === [] ? '' : markdown_blocks($inner, $ids)) . '</li>';
                if ($i + 1 < $n && trim($lines[$i]) === '' && preg_match($ordered ? '/^\d+\. /' : '/^- /', $lines[$i + 1])) {
                    $i++;
                }
            }
            $html .= $ordered ? "</ol>\n" : "</ul>\n";
        } else {
            $p = [];
            for (; $i < $n && trim($lines[$i]) !== '' && !preg_match('/^(#|\||```|- |\d+\. |---)/', $lines[$i]); $i++) {
                $p[] = $lines[$i];
            }
            $html .= '<p>' . markdown_inline(implode("\n", $p), $ids) . "</p>\n";
        }
    }
    return $html;
}
