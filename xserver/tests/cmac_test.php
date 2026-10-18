<?php
declare(strict_types=1);

// RFC 4493 テストベクタ
$rfcKey = hex2bin('2b7e151628aed2a6abf7158809cf4f3c');
$rfcMsg = hex2bin('6bc1bee22e409f96e93d7e117393172aae2d8a571e03ac9c9eb76fac45af8e5130c81c46a35ce411e5fbc1191a0a52eff69f2445df4f9b17ad2b417be66c3710');
foreach ([
    [0, 'bb1d6929e95937287fa37d129b756746'],
    [16, '070a16b46b4d4144f79bdd9dd04a287c'],
    [40, 'dfa66747de9ae63030ca32611497c827'],
    [64, '51f0bebf7e3b9d92fc49741779363cfe'],
] as [$len, $expected]) {
    test("AES-128 CMAC (RFC 4493): 長さ {$len} バイト", static function () use ($rfcKey, $rfcMsg, $len, $expected) {
        expect_same($expected, bin2hex(aes_cmac($rfcKey, substr($rfcMsg, 0, $len))));
    });
}

// NXP AN12196 の例: 鍵 = 00..00, UID=041E3C8A2D6B80, ctr=000006 → 4B00064004B0B3D3
$zeroKey = str_repeat("\0", 16);

test('SDMMAC: AN12196 の公開例と一致する（正常系）', static function () use ($zeroKey) {
    expect_same('4B00064004B0B3D3', strtoupper(bin2hex(compute_sdm_mac($zeroKey, '041E3C8A2D6B80', '000006'))));
    $p = parse_sun_params('041E3C8A2D6B80', '000006', '4B00064004B0B3D3');
    expect_true(verify_sun_mac($zeroKey, $p));
});

test('SDMMAC: 小文字の HEX も受け付ける', static function () use ($zeroKey) {
    $p = parse_sun_params('041e3c8a2d6b80', '000006', '4b00064004b0b3d3');
    expect_true($p !== null);
    expect_true(verify_sun_mac($zeroKey, $p));
});

$key = parse_key('00112233445566778899AABBCCDDEEFF');
$uid = '04A1B2C3D4E5F6';
$ctr = '00002A';
$good = strtoupper(bin2hex(compute_sdm_mac($key, $uid, $ctr)));

test('SDMMAC: README に載せている例の値と一致する', static function () use ($good) {
    expect_same('0E0FFFB31F4C25E8', $good);
});

test('SDMMAC: 任意の鍵で生成した正しい MAC を受理する', static function () use ($key, $uid, $ctr, $good) {
    expect_true(verify_sun_mac($key, parse_sun_params($uid, $ctr, $good)));
});

test('改ざん検知: cmac を 1 文字変えると拒否', static function () use ($key, $uid, $ctr, $good) {
    $bad = substr($good, 0, -1) . (str_ends_with($good, '0') ? '1' : '0');
    expect_same(false, verify_sun_mac($key, parse_sun_params($uid, $ctr, $bad)));
});
test('改ざん検知: ctr を書き換えると拒否（カウンタ偽造）', static function () use ($key, $uid, $good) {
    expect_same(false, verify_sun_mac($key, parse_sun_params($uid, '00002B', $good)));
});
test('改ざん検知: uid を書き換えると拒否（店舗なりすまし）', static function () use ($key, $ctr, $good) {
    expect_same(false, verify_sun_mac($key, parse_sun_params('04A1B2C3D4E5F7', $ctr, $good)));
});
test('改ざん検知: 別の鍵では拒否', static function () use ($uid, $ctr, $good) {
    $other = parse_key('FFEEDDCCBBAA99887766554433221100');
    expect_same(false, verify_sun_mac($other, parse_sun_params($uid, $ctr, $good)));
});
test('改ざん検知: 全ゼロの MAC は拒否', static function () use ($key, $uid, $ctr) {
    expect_same(false, verify_sun_mac($key, parse_sun_params($uid, $ctr, '0000000000000000')));
});

foreach ([
    'cmac なし' => [$uid, $ctr, null],
    'uid が短い' => [substr($uid, 1), $ctr, $good],
    'ctr が短い' => [$uid, '2A', $good],
    'cmac が長い' => [$uid, $ctr, $good . '00'],
    'uid に HEX 以外' => ['ZZA1B2C3D4E5F6', $ctr, $good],
    'ctr に余計な文字' => [$uid, '00002A&x=1', $good],
    '途中に改行' => ["04A1B2C\n3D4E5F6", $ctr, $good],
    '配列' => [[$uid], $ctr, $good],
] as $label => $q) {
    test("形式チェック: 不正なパラメータは null（{$label}）", static function () use ($q) {
        expect_same(null, parse_sun_params(...$q));
    });
}

test('形式チェック: 前後の空白は取り除く（Node 版の trim() と同じ）', static function () use ($uid, $ctr, $good) {
    expect_same($uid, parse_sun_params(" $uid\n", $ctr, $good)['uid'] ?? null);
});

test('形式チェック: 鍵の形式が不正なら例外', static function () {
    expect_throws(static fn () => parse_key('1234'));
    expect_throws(static fn () => parse_key(null));
});
