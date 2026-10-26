<?php
declare(strict_types=1);

/**
 * NFC が読めないスマホ用の QR コード。
 *
 * QR の中身は、その店舗のタグにタッチしたときと同じ形の URL（/t?uid=..&ctr=..&cmac=..）。
 * ctr を本物のタグのカウンタ（0 から 1 ずつ増える）が届かない範囲 QR_CTR_BASE 以上にし、
 * 発行した時刻（秒）から作る。uid + ctr の組は一度しか使えないので、QR も一度しか使えない。
 * 写真に撮って後で使い回せないよう、発行から qr_ttl_sec 秒たった QR は無効にする。
 */

const QR_CTR_BASE = 0x800000; // ここから 0xFFFFFF までを QR 用にする（約 97 日で一周）

/** 発行から何秒まで使えるか */
function qr_ttl(): int
{
    return max(30, int_config('qr_ttl_sec', 90));
}

/** 店舗ごとの QR ページの鍵。リンクを知っている人だけが QR を出せる。qr_link_salt を変えると全リンクが無効になる */
function qr_link_key(string $uid): string
{
    $key = parse_key(config('sdm_mac_key'));
    return substr(hash_hmac('sha256', 'qr-link:' . (string) config('qr_link_salt') . ':' . $uid, $key), 0, 20);
}

/** QR ページの URL（管理画面に一覧で出す） */
function qr_page_url(string $uid): string
{
    return request_origin() . url('/qr?' . http_build_query(['s' => $uid, 'k' => qr_link_key($uid)]));
}

/** QR ページ・QR 用 API のパラメータ（s=UID, k=鍵）が正しければ UID を返す */
function qr_authorized_uid(mixed $uid, mixed $k): ?string
{
    if (!is_string($uid) || !is_string($k) || !preg_match(UID_RE, $uid)) {
        return null;
    }
    return hash_equals(qr_link_key($uid), $k) ? $uid : null;
}

/** QR 用の ctr なら発行からの秒数、タグの ctr なら null */
function qr_age(int $ctr, ?int $now = null): ?int
{
    if ($ctr < QR_CTR_BASE) {
        return null;
    }
    $age = (($now ?? time()) % QR_CTR_BASE) - ($ctr - QR_CTR_BASE);
    if ($age < -QR_CTR_BASE / 2) {
        $age += QR_CTR_BASE; // 一周した直後
    } elseif ($age > QR_CTR_BASE / 2) {
        $age -= QR_CTR_BASE;
    }
    return $age;
}

/** 期限切れの QR か（タグなら常に false）。発行直後に時計がずれても困らないよう、少し先の時刻までは許す */
function qr_expired(array $params, ?int $now = null): bool
{
    $age = qr_age($params['ctr'], $now);
    return $age !== null && ($age > qr_ttl() || $age < -10);
}

/** 新しい QR を発行する。$avoidCtr と同じ番号にならないようにする（同じ秒に 2 枚目を出すとき） */
function qr_issue(string $uid, ?int $avoidCtr = null): array
{
    $now = time();
    $ctr = QR_CTR_BASE + $now % QR_CTR_BASE;
    if ($ctr === $avoidCtr) {
        $ctr = QR_CTR_BASE + ($now + 1) % QR_CTR_BASE;
    }
    return qr_payload($uid, $ctr);
}

/** ctr から QR の URL と残り時間を作る */
function qr_payload(string $uid, int $ctr): array
{
    $ctrHex = sprintf('%06X', $ctr);
    $cmac = strtoupper(bin2hex(compute_sdm_mac(parse_key(config('sdm_mac_key')), $uid, $ctrHex)));
    $url = request_origin() . url('/t?' . http_build_query(['uid' => $uid, 'ctr' => $ctrHex, 'cmac' => $cmac]));
    return ['url' => $url, 'ctr' => $ctrHex, 'expiresIn' => qr_ttl() - (int) qr_age($ctr)];
}

/** この QR が使われたか */
function qr_used(string $uid, int $ctr): bool
{
    return sb_select('taps', ['select' => 'ctr', 'uid' => 'eq.' . $uid, 'ctr' => 'eq.' . $ctr, 'limit' => 1]) !== [];
}

function store_name(string $uid): ?string
{
    $rows = sb_select('stores', ['select' => 'name', 'uid' => 'eq.' . $uid]);
    return $rows[0]['name'] ?? null;
}
