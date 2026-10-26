<?php
declare(strict_types=1);

/**
 * NTAG 424 DNA SUN (Secure Unique NFC) メッセージの検証。
 *
 * 参照: NXP AN12196 "NTAG 424 DNA and NTAG 424 DNA TagTamper features and hints"
 *   - UID と SDMReadCtr を平文ミラーし、SDMMAC を付与する構成を想定
 *   - SDMMACInputOffset == SDMMACOffset（MAC対象の動的データが空）の設定
 *
 * 計算手順:
 *   SV2         = 3C C3 00 01 00 80 || UID(7B) || SDMReadCtr(3B, LSB first)
 *   SesMACKey   = AES-CMAC(K_SDMFileRead, SV2)
 *   fullMAC     = AES-CMAC(SesMACKey, <空>)
 *   SDMMAC      = fullMAC の奇数番目バイト (index 1,3,5,...,15) → 8 バイト
 *
 * バイト列はすべて PHP のバイナリ文字列で扱う。
 */

const CMAC_BLOCK = 16;

// PCRE の $ は末尾の改行の手前にも一致するので、文字列の終わりは \z で判定する
const UID_RE = '/^[0-9A-F]{14}\z/';
const CTR_RE = '/^[0-9A-F]{6}\z/';
const CMAC_RE = '/^[0-9A-F]{16}\z/';
const KEY_RE = '/^[0-9A-F]{32}\z/';

function aes_ecb_encrypt_block(string $key, string $block): string
{
    $out = openssl_encrypt($block, 'aes-128-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
    if ($out === false) {
        throw new RuntimeException('openssl_encrypt failed');
    }
    return $out;
}

/** RFC 4493 の部分鍵生成で使う 1 ビット左シフト + 条件付き XOR 0x87 */
function cmac_shift_left_xor(string $input): string
{
    $out = str_repeat("\0", CMAC_BLOCK);
    $carry = 0;
    for ($i = CMAC_BLOCK - 1; $i >= 0; $i--) {
        $b = ord($input[$i]);
        $out[$i] = chr((($b << 1) & 0xff) | $carry);
        $carry = ($b >> 7) & 1;
    }
    if (ord($input[0]) & 0x80) {
        $out[CMAC_BLOCK - 1] = chr(ord($out[CMAC_BLOCK - 1]) ^ 0x87);
    }
    return $out;
}

/** AES-128 CMAC (RFC 4493)。16 バイトの MAC を返す。 */
function aes_cmac(string $key, string $message): string
{
    if (strlen($key) !== CMAC_BLOCK) {
        throw new InvalidArgumentException('AES-128 key must be 16 bytes');
    }

    $zero = str_repeat("\0", CMAC_BLOCK);
    $l = aes_ecb_encrypt_block($key, $zero);
    $k1 = cmac_shift_left_xor($l);
    $k2 = cmac_shift_left_xor($k1);

    $len = strlen($message);
    $n = max(1, intdiv($len + CMAC_BLOCK - 1, CMAC_BLOCK));
    $lastComplete = $len > 0 && $len % CMAC_BLOCK === 0;

    if ($lastComplete) {
        $lastBlock = substr($message, ($n - 1) * CMAC_BLOCK, CMAC_BLOCK) ^ $k1;
    } else {
        $tail = (string) substr($message, ($n - 1) * CMAC_BLOCK);
        $lastBlock = str_pad($tail . "\x80", CMAC_BLOCK, "\0") ^ $k2;
    }

    $x = $zero;
    for ($i = 0; $i < $n - 1; $i++) {
        $x = aes_ecb_encrypt_block($key, $x ^ substr($message, $i * CMAC_BLOCK, CMAC_BLOCK));
    }
    return aes_ecb_encrypt_block($key, $x ^ $lastBlock);
}

/**
 * クエリ文字列を正規化・形式チェックする。不正なら null。
 * 戻り値: ['uid' => 大文字HEX14桁, 'ctrHex' => 大文字HEX6桁, 'ctr' => int, 'cmac' => 大文字HEX16桁]
 */
function parse_sun_params(mixed $uid, mixed $ctr, mixed $cmac): ?array
{
    $norm = static fn (mixed $v): string => is_string($v) ? strtoupper(trim($v)) : '';
    $uid = $norm($uid);
    $ctrHex = $norm($ctr);
    $cmac = $norm($cmac);
    if (!preg_match(UID_RE, $uid) || !preg_match(CTR_RE, $ctrHex) || !preg_match(CMAC_RE, $cmac)) {
        return null;
    }
    return ['uid' => $uid, 'ctrHex' => $ctrHex, 'ctr' => hexdec($ctrHex), 'cmac' => $cmac];
}

/** 期待される SDMMAC（8 バイト）を計算する */
function compute_sdm_mac(string $key, string $uid, string $ctrHex): string
{
    // URL 上は MSB first、SV2 には LSB first で入れる
    $sv2 = hex2bin('3CC300010080') . hex2bin($uid) . strrev(hex2bin($ctrHex));
    $sessionKey = aes_cmac($key, $sv2);
    $full = aes_cmac($sessionKey, '');
    $truncated = '';
    for ($i = 0; $i < 8; $i++) {
        $truncated .= $full[$i * 2 + 1];
    }
    return $truncated;
}

/** SDMMAC を定数時間比較で検証する */
function verify_sun_mac(string $key, array $params): bool
{
    $expected = compute_sdm_mac($key, $params['uid'], $params['ctrHex']);
    return hash_equals($expected, hex2bin($params['cmac']));
}

/** 設定の HEX 文字列を鍵に変換する */
function parse_key(mixed $hex): string
{
    $normalized = is_string($hex) ? strtoupper(trim($hex)) : '';
    if (!preg_match(KEY_RE, $normalized)) {
        throw new InvalidArgumentException('sdm_mac_key must be 32 hex characters (AES-128)');
    }
    return hex2bin($normalized);
}
