<?php
declare(strict_types=1);

/** supabase/schema.sql の redeem_tap() と同じ意味論を持つインメモリ実装 */
final class MemoryTapStore
{
    /** @var array<string, string> "uid:ctr" → sessionId */
    public array $taps = [];
    /** @var array<string, int> */
    public array $balances = [];
    public bool $failNext = false;

    public function __invoke(string $sessionId, string $uid, int $ctr): string
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new RuntimeException('network down');
        }
        $k = "$uid:$ctr";
        if (isset($this->taps[$k])) {
            return $this->taps[$k] === $sessionId ? 'already_mine' : 'used';
        }
        $this->taps[$k] = $sessionId;
        $this->balances[$sessionId] = ($this->balances[$sessionId] ?? 0) + 1;
        return 'ok';
    }
}

$tapKey = parse_key('00112233445566778899AABBCCDDEEFF');

function tap_url(int $ctr): array
{
    global $tapKey;
    $uid = '04A1B2C3D4E5F6';
    $ctrHex = sprintf('%06X', $ctr);
    return ['uid' => $uid, 'ctr' => $ctrHex, 'cmac' => strtoupper(bin2hex(compute_sdm_mac($tapKey, $uid, $ctrHex)))];
}

test('processTap: 正しい URL で投票権が 1 個付与される', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    expect_same('granted', process_tap(tap_url(1), 'alice', $tapKey, $store)['kind']);
    expect_same(1, $store->balances['alice']);
});

test('processTap: 連続タップ（ctr が進む）はそれぞれ付与される', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    for ($i = 1; $i <= 3; $i++) {
        process_tap(tap_url($i), 'alice', $tapKey, $store);
    }
    expect_same(3, $store->balances['alice']);
});

test('リプレイ検知: 他人が同じ URL を開くと used で拒否、残高は増えない', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    $url = tap_url(10);
    process_tap($url, 'alice', $tapKey, $store);
    expect_same('used', process_tap($url, 'mallory', $tapKey, $store)['kind']);
    expect_same(false, isset($store->balances['mallory']));
});

test('リプレイ検知: 本人が履歴から再訪しても二重付与されない', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    $url = tap_url(11);
    process_tap($url, 'alice', $tapKey, $store);
    expect_same('already_mine', process_tap($url, 'alice', $tapKey, $store)['kind']);
    expect_same(1, $store->balances['alice']);
});

test('リプレイ検知: ctr だけ書き換えた再利用は CMAC で拒否される', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    $url = tap_url(12);
    process_tap($url, 'alice', $tapKey, $store);
    expect_same('invalid', process_tap(['ctr' => '00000D'] + $url, 'mallory', $tapKey, $store)['kind']);
    expect_same(1, count($store->taps));
});

test('processTap: 改ざん URL は DB に触れずに拒否される', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    expect_same('invalid', process_tap(['cmac' => '0123456789ABCDEF'] + tap_url(20), 'alice', $tapKey, $store)['kind']);
    expect_same(0, count($store->taps));
});

test('processTap: DB 障害時は error を返し、同じ URL で再試行すると付与される（投票権を失わない）', static function () use ($tapKey) {
    $store = new MemoryTapStore();
    $url = tap_url(30);
    $store->failNext = true;
    expect_same('error', process_tap($url, 'alice', $tapKey, $store)['kind']);
    expect_same('granted', process_tap($url, 'alice', $tapKey, $store)['kind']);
    expect_same(1, $store->balances['alice']);
});

test('GET /t: 正しい URL は検証に通る（ストアには触れない）', static function () use ($tapKey) {
    $params = check_tap_url(tap_url(40), $tapKey);
    expect_true($params !== null);
    expect_same(40, $params['ctr']);
});

test('GET /t: 改ざん URL は検証で弾く', static function () use ($tapKey) {
    expect_same(null, check_tap_url(['ctr' => '00002A'] + tap_url(41), $tapKey));
});

test('GET /t: 返すページは POST /t を自動送信するフォーム', static function () use ($tapKey) {
    $url = tap_url(42);
    $html = render_claim_page(check_tap_url($url, $tapKey), '/Bazaarforms/t');
    expect_true(str_contains($html, '<form id="claim" method="post" action="/Bazaarforms/t">'), 'form');
    expect_true(str_contains($html, 'name="cmac" value="' . $url['cmac'] . '"'), 'cmac');
    expect_true(str_contains($html, 'document.getElementById("claim").submit()'), 'submit');
});

test('締め切り後: 正しい URL でも closed を返す', static function () use ($tapKey) {
    expect_same('closed', process_tap(tap_url(50), 'alice', $tapKey, static fn () => 'closed')['kind']);
});

test('締め切り後: 改ざん URL は締め切りに関係なく invalid', static function () use ($tapKey) {
    expect_same('invalid', process_tap(['cmac' => '0123456789ABCDEF'] + tap_url(51), 'alice', $tapKey, static fn () => 'closed')['kind']);
});
