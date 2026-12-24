<?php
declare(strict_types=1);

/** 時差つきの日時を、Excel で読める形（2026-11-01 10:00:00、日本時間）にする */
function csv_time(?string $iso): string
{
    return $iso === null ? '' : str_replace('T', ' ', substr($iso, 0, 19));
}

/** CSV の見出しと行。知らない種類なら null */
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
                array_map(static fn (array $x): array => [$x['uid'], $x['name'] ?? '', $x['taps'], $x['sessions'], csv_time($x['last_tap_at'])], $s['stores']),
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
                    $join($x['tap_stores']), $join($x['votes_by_org']), csv_time($x['created_at']), csv_time($x['last_seen_at']),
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
            $rows = db_all('SELECT uid, ctr, session_id, created_at FROM taps ORDER BY created_at, uid, ctr');
            $names = tag_names();
            return [
                ['日時', '店舗名', 'UID', 'カウンタ', 'セッション(先頭12桁)'],
                array_map(static fn (array $r): array => [plain_time($r['created_at']), $names['u' . $r['uid']] ?? '', $r['uid'], $r['ctr'], substr($r['session_id'], 0, 12)], $rows),
            ];
        case 'votes':
            $rows = db_all('SELECT v.id, v.organization_id, o.name, v.count, v.session_id, v.created_at
                FROM votes v JOIN organizations o ON o.id = v.organization_id ORDER BY v.id');
            return [
                ['票ID', '日時', '団体ID', '団体名', '票数', 'セッション(先頭12桁)'],
                array_map(static fn (array $r): array => [$r['id'], plain_time($r['created_at']), $r['organization_id'], $r['name'], $r['count'], substr($r['session_id'], 0, 12)], $rows),
            ];
        default:
            return null;
    }
}
