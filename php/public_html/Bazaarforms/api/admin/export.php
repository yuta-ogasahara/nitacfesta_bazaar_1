<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/_init.php';

/** CSV エクスポート。?type=organizations | stores | suspicious | excluding_high | taps | votes */

require_admin();
allow_methods('GET');

function build_export(string $type): ?array
{
    switch ($type) {
        case 'organizations':
            $s = get_admin_summary(fresh: true);
            return [
                ['団体ID', '団体名', '得票数', '有効'],
                array_map(static fn (array $o): array => [$o['id'], $o['name'], $o['votes'], $o['is_active'] ? '1' : '0'], $s['organizations']),
            ];
        case 'stores':
            $s = get_admin_summary(fresh: true);
            return [
                ['UID', '店舗名', 'タップ数', 'セッション数', '最終タップ'],
                array_map(static fn (array $x): array => [$x['uid'], $x['name'] ?? '', $x['taps'], $x['sessions'], $x['last_tap_at']], $s['stores']),
            ];
        case 'suspicious':
            $s = get_suspicious();
            $levels = ['high' => '高', 'mid' => '中', 'info' => '参考'];
            $join = static fn (array $list): string => implode(' / ', array_map(
                static fn (array $p): string => $p['name'] . ' ×' . $p['count'], $list));
            return [
                ['段階', 'セッション(先頭12桁)', '理由', '合計タップ数', '残高', '店舗数', 'タップした店舗', '投票先', '作成', '最終操作'],
                array_map(static fn (array $x): array => [
                    $levels[$x['level']], $x['session'], implode(' / ', array_column($x['reasons'], 'text')),
                    $x['taps'], $x['balance'], $x['distinct_uids'],
                    $join($x['tap_stores']), $join($x['votes_by_org']), $x['created_at'], $x['last_seen_at'],
                ], $s['items']),
            ];
        case 'excluding_high':
            $s = get_suspicious()['excluding_high'];
            return [
                ['順位(除外後)', '団体ID', '団体名', '得票数', '「高」のセッションの票', '除外後の得票数', '有効'],
                array_map(static fn (array $o): array => [
                    $o['rank'], $o['id'], $o['name'], $o['votes'], $o['excluded'], $o['adjusted'], $o['is_active'] ? '1' : '0',
                ], $s['organizations']),
            ];
        case 'taps':
            $rows = fetch_all('taps', 'uid,ctr,session_id,created_at', 'created_at.asc,uid.asc,ctr.asc');
            return [
                ['日時', 'UID', 'カウンタ', 'セッション(先頭12桁)'],
                array_map(static fn (array $r): array => [$r['created_at'], $r['uid'], $r['ctr'], substr($r['session_id'], 0, 12)], $rows),
            ];
        case 'votes':
            $rows = fetch_all('votes', 'id,organization_id,count,session_id,created_at', 'id.asc');
            return [
                ['票ID', '日時', '団体ID', '票数', 'セッション(先頭12桁)'],
                array_map(static fn (array $r): array => [$r['id'], $r['created_at'], $r['organization_id'], $r['count'], substr($r['session_id'], 0, 12)], $rows),
            ];
        default:
            return null;
    }
}

$type = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'organizations';
try {
    $result = build_export($type);
} catch (Throwable $e) {
    log_error('admin', 'export failed: ' . $e->getMessage());
    send_json(['error' => 'failed'], 503);
}
if ($result === null) {
    send_json(['error' => 'unknown type'], 400);
}

$stamp = gmdate('Y-m-d\TH-i-s') . '-' . sprintf('%03d', (int) (microtime(true) * 1000) % 1000) . 'Z';
no_store();
header('Content-Type: text/csv; charset=utf-8');
header("Content-Disposition: attachment; filename=\"{$type}-{$stamp}.csv\"");
echo to_csv($result[0], $result[1]);
