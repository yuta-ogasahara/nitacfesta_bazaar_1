<?php
declare(strict_types=1);

/** RFC 4180 形式の CSV。Excel で文字化けしないよう UTF-8 BOM を付ける */
function to_csv(array $header, array $rows): string
{
    $esc = static function (mixed $v): string {
        if ($v === null) {
            return '';
        }
        $s = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        // 数式インジェクション対策
        if (preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'" . $s;
        }
        return preg_match('/[",\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
    };
    $lines = [];
    foreach (array_merge([$header], $rows) as $r) {
        $lines[] = implode(',', array_map($esc, $r));
    }
    return "\u{FEFF}" . implode("\r\n", $lines) . "\r\n";
}
