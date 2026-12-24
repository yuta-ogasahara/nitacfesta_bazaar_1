<?php
declare(strict_types=1);

/**
 * 新品の NTAG 424 DNA を本番用に仕上げる。
 *
 * 鍵を使う計算はすべてここ（サーバー）で行い、ブラウザはカードリーダーとの間でデータを運ぶだけ。
 * 手順は tag_writer_flow() に上から順に書いてある。タグへ送るデータを yield し、タグの応答を受け取る。
 * HTTP のリクエストをまたいで続けるため、それまでの応答と乱数の種を暗号化してブラウザに預け、毎回最初からたどり直す。
 *
 * 途中でタグが外れても、置き直せば続きから仕上がる（どの段階のタグでも、Key 0 が初期値か本番の鍵なら書き直せる）。
 * 参照: NXP NT4H2421Gx データシート, AN12196。tools/ntag/ntag424.py と同じ内容を書き込む
 */

const TAG_URL_DEFAULT = 'https://www.nitacfesta.com/Bazaarforms/t';
const TAG_FACTORY_KEY = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";
const TAG_FACTORY_SETTINGS = '0000e0ee000100';
const TAG_WRITER_TTL_SEC = 300;

/** 全タグ共通の Key 0（マスターキー）。未設定・形が違う・初期値のままなら null */
function tag_master_key(): ?string
{
    $hex = config('ntag_key0');
    $hex = is_string($hex) ? strtoupper(trim($hex)) : '';
    $key = preg_match(KEY_RE, $hex) ? hex2bin($hex) : null;
    return $key === TAG_FACTORY_KEY ? null : $key;
}

/** タグに書き込む URL（?uid= より前）。今あるページの住所ではなく決まった値を使い、別の住所で開いて書いてしまうのを防ぐ */
function tag_base_url(): string
{
    return (string) (config('tag_url') ?? TAG_URL_DEFAULT);
}

/** NDEF ファイルの中身と、UID・ctr・cmac の位置（ファイルの先頭からのバイト数） */
function tag_ndef_file(): array
{
    $url = tag_base_url();
    if (!str_starts_with($url, 'https://') || strlen($url) > 150) {
        throw new RuntimeException('tag_url must start with https://');
    }
    // 0x04 は "https://" を表す
    $payload = "\x04" . substr($url, 8) . '?uid=' . str_repeat('0', 14) . '&ctr=' . str_repeat('0', 6) . '&cmac=' . str_repeat('0', 16);
    $record = "\xD1\x01" . chr(strlen($payload)) . 'U' . $payload;
    $content = pack('n', strlen($record)) . $record;
    return [$content, strpos($content, '?uid=') + 5, strpos($content, '&ctr=') + 5, strpos($content, '&cmac=') + 6];
}

/** SDM の設定（ChangeFileSettings で送る中身）。UID・ctr を平文で、cmac を Key 1 で計算して URL に入れる */
function tag_sdm_settings(): string
{
    [, $uid, $ctr, $cmac] = tag_ndef_file();
    $o3 = static fn (int $v): string => substr(pack('V', $v), 0, 3);
    return "\x40"       // SDM 有効、通信は平文
        . "\x00\xE0"    // 読むのは誰でも。書き込みと設定の変更は Key 0
        . "\xC1"        // UID と ctr を ASCII で URL に入れる
        . "\xF1\xE1"    // ctr の読み出し = Key 1 / 平文で入れる / cmac = Key 1
        . $o3($uid) . $o3($ctr) . $o3($cmac) . $o3($cmac);
}

/** 仕上がったタグの GetFileSettings の応答 */
function tag_target_settings(): string
{
    $s = tag_sdm_settings();
    return bin2hex("\x00" . substr($s, 0, 3) . "\x00\x01\x00" . substr($s, 3));
}

// ---------------------------------------------------------------- 暗号
function tag_aes_cbc(bool $encrypt, string $key, string $iv, string $data): string
{
    $fn = $encrypt ? 'openssl_encrypt' : 'openssl_decrypt';
    $out = $fn($data, 'aes-128-cbc', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
    if ($out === false) {
        throw new RuntimeException("$fn failed");
    }
    return $out;
}

/** CMAC の奇数番目のバイト 8 バイト */
function tag_mac(string $key, string $data): string
{
    $full = aes_cmac($key, $data);
    $out = '';
    for ($i = 1; $i < 16; $i += 2) {
        $out .= $full[$i];
    }
    return $out;
}

/** 認証したあとの通信（セッション鍵とコマンドの通し番号） */
final class TagSession
{
    public int $counter = 0;

    public function __construct(public string $encKey, public string $macKey, public string $ti)
    {
    }
}

// ---------------------------------------------------------------- タグとのやりとり
/** @return Generator<int, string, string, array{0: string, 1: string}> [データ, 状態（16 進 4 桁）] */
function tag_send(string $apdu): Generator
{
    $r = yield $apdu;
    if (strlen($r) < 2) {
        throw new InputError('タグの応答が途中で切れました。タグを置き直してください。');
    }
    return [substr($r, 0, -2), bin2hex(substr($r, -2))];
}

function tag_native(int $cmd, string $data = ''): Generator
{
    return yield from tag_send("\x90" . chr($cmd) . "\0\0" . ($data === '' ? '' : chr(strlen($data)) . $data) . "\0");
}

function tag_expect(string $sw, string $want, string $what): void
{
    if ($sw !== $want) {
        throw new InputError("{$what}に失敗しました（{$sw}）。タグを置き直してください。");
    }
}

function tag_select_app(): Generator
{
    [, $sw] = yield from tag_send(hex2bin('00A4040007D276000085010100'));
    if ($sw !== '9000') {
        throw new InputError('NTAG 424 DNA ではないタグです。外してください。');
    }
}

/** 選び直してから AuthenticateEV2First。鍵が違えば null */
function tag_authenticate(callable $random, string $key): Generator
{
    yield from tag_select_app();
    [$d, $sw] = yield from tag_native(0x71, "\x00\x00");
    if ($sw === '91ad') {
        throw new InputError('タグが一時的に認証を止めています。タグを置いたまま少し待つか、しばらくしてからやり直してください。');
    }
    if ($sw !== '91af' || strlen($d) !== 16) {
        throw new InputError("認証を始められませんでした（{$sw}）。タグを置き直してください。");
    }
    $iv = str_repeat("\0", 16);
    $rndB = tag_aes_cbc(false, $key, $iv, $d);
    $rndA = $random();
    [$d, $sw] = yield from tag_native(0xAF, tag_aes_cbc(true, $key, $iv, $rndA . substr($rndB, 1) . $rndB[0]));
    if ($sw === '91ae') {
        return null;
    }
    tag_expect($sw, '9100', '認証');
    $plain = strlen($d) === 32 ? tag_aes_cbc(false, $key, $iv, $d) : '';
    if (!hash_equals(substr($rndA, 1) . $rndA[0], substr($plain, 4, 16))) {
        return null;
    }
    $ctx = substr($rndA, 0, 2) . (substr($rndA, 2, 6) ^ substr($rndB, 0, 6)) . substr($rndB, 6) . substr($rndA, 8);
    return new TagSession(
        aes_cmac($key, hex2bin('A55A00010080') . $ctx), aes_cmac($key, hex2bin('5AA500010080') . $ctx), substr($plain, 0, 4));
}

/** 暗号化と MAC を付けたコマンド。状態を返す */
function tag_full(TagSession $s, int $cmd, string $header, string $data): Generator
{
    $data .= "\x80";
    $data = str_pad($data, (int) ceil(strlen($data) / 16) * 16, "\0");
    $counter = pack('v', $s->counter);
    $iv = aes_ecb_encrypt_block($s->encKey, "\xA5\x5A" . $s->ti . $counter . str_repeat("\0", 8));
    $enc = tag_aes_cbc(true, $s->encKey, $iv, $data);
    [$d, $sw] = yield from tag_native($cmd, $header . $enc . tag_mac($s->macKey, chr($cmd) . $counter . $s->ti . $header . $enc));
    if ($sw === '9100') {
        $s->counter++;
        // Key 0 自身を変えたときは認証が切れるので MAC は付かない
        if ($d !== '' && !hash_equals(tag_mac($s->macKey, "\0" . pack('v', $s->counter) . $s->ti . substr($d, 0, -8)), substr($d, -8))) {
            throw new InputError('タグの応答が正しくありません。タグを置き直してください。');
        }
    }
    return $sw;
}

function tag_file_settings(): Generator
{
    [$d, $sw] = yield from tag_native(0xF5, "\x02");
    tag_expect($sw, '9100', '設定の読み取り');
    return bin2hex($d);
}

/** 本番の URL が入っていて cmac も正しければ ['uid', 'ctr', 'ctrHex', 'cmac']、そうでなければ null */
function tag_read_url(string $sdmKey): Generator
{
    [, $sw] = yield from tag_send(hex2bin('00A4000C02E104'));
    tag_expect($sw, '9000', 'ファイルの選択');
    [$expected, $uidAt] = tag_ndef_file();
    [$d, $sw] = yield from tag_send("\x00\xB0\x00\x00" . chr(strlen($expected)));
    if ($sw !== '9000' || strlen($d) !== strlen($expected) || substr($d, 0, $uidAt) !== substr($expected, 0, $uidAt)
        || !preg_match('/^([0-9A-F]{14})&ctr=([0-9A-F]{6})&cmac=([0-9A-F]{16})\z/', substr($d, $uidAt), $m)) {
        return null;
    }
    $params = parse_sun_params($m[1], $m[2], $m[3]);
    return $params !== null && verify_sun_mac($sdmKey, $params) ? $params : null;
}

/** 書き込みの手順。最後に、仕上がったタグの URL の中身を返す */
function tag_writer_flow(string $seed, string $key0, string $sdmKey): Generator
{
    $n = 0;
    $random = static function () use ($seed, &$n): string {
        return substr(hash_hmac('sha256', 'rnd-a:' . $n++, $seed, true), 0, 16);
    };
    // 前の手順で使えた鍵なので、違うと言われたら通信の失敗とみなす
    $login = static function (string $key) use ($random): Generator {
        return (yield from tag_authenticate($random, $key)) ?? throw new InputError('認証に失敗しました。タグを置き直してください。');
    };

    yield from tag_select_app();
    $settings = yield from tag_file_settings();

    // Key 0 が初期値か、本番の鍵か。失敗の回数がタグに残るので、当たりそうな方から試す
    $current = null;
    foreach ($settings === TAG_FACTORY_SETTINGS ? [TAG_FACTORY_KEY, $key0] : [$key0, TAG_FACTORY_KEY] as $key) {
        if ((yield from tag_authenticate($random, $key)) !== null) {
            $current = $key;
            break;
        }
    }
    if ($current === null) {
        throw new InputError('書き直せないタグです。Key 0 が、初期値でも config.php の ntag_key0 でもありません。外してください。');
    }

    $target = tag_target_settings();
    yield from tag_select_app();
    $done = $settings === $target && (yield from tag_read_url($sdmKey)) !== null;
    if (!$done) {
        // 1. 前に別の設定で使われたタグは、書き込める設定に戻す
        if ($settings !== TAG_FACTORY_SETTINGS) {
            $s = yield from $login($current);
            tag_expect(yield from tag_full($s, 0x5F, "\x02", "\x00\xE0\xEE"), '9100', '設定の変更');
        }
        // 2. URL を書く
        [$content] = tag_ndef_file();
        yield from tag_select_app();
        [, $sw] = yield from tag_send(hex2bin('00A4000C02E104'));
        tag_expect($sw, '9000', 'ファイルの選択');
        [, $sw] = yield from tag_send("\x00\xD6\x00\x00" . chr(strlen($content)) . $content);
        tag_expect($sw, '9000', 'URLの書き込み');
        // 3. SDM の設定
        $s = yield from $login($current);
        tag_expect(yield from tag_full($s, 0x5F, "\x02", tag_sdm_settings()), '9100', '設定の書き込み');
        // 4. Key 1（cmac を計算する鍵）。今の鍵との差を送るので、初期値の場合と、すでに本番の鍵の場合を試す
        $check = pack('V', crc32($sdmKey) ^ 0xFFFFFFFF);
        $sw = yield from tag_full($s, 0xC4, "\x01", ($sdmKey ^ TAG_FACTORY_KEY) . "\x01" . $check);
        if ($sw !== '9100') {
            $s = yield from $login($current);
            $sw = yield from tag_full($s, 0xC4, "\x01", ($sdmKey ^ $sdmKey) . "\x01" . $check);
        }
        if ($sw !== '9100') {
            throw new InputError('書き直せないタグです。Key 1 が分からない鍵に変えられています。外してください。');
        }
    }
    // 5. Key 0 を本番の鍵に
    if ($current !== $key0) {
        $s = yield from $login($current);
        tag_expect(yield from tag_full($s, 0xC4, "\x00", $key0 . "\x01"), '9100', 'Key 0の変更');
    }

    // 6. 確認
    yield from $login($key0);
    yield from tag_select_app();
    if ((yield from tag_file_settings()) !== $target || ($params = yield from tag_read_url($sdmKey)) === null) {
        throw new InputError('書き込んだ内容を確かめられませんでした。タグを置き直してください。');
    }
    return $params;
}

// ---------------------------------------------------------------- HTTP をまたいだ続き
function tag_writer_seal_key(): string
{
    return hash_hmac('sha256', 'tag-writer-state', parse_key(config('sdm_mac_key')), true);
}

function tag_writer_seal(array $state): string
{
    $iv = random_bytes(12);
    $enc = openssl_encrypt(json_encode($state, JSON_THROW_ON_ERROR), 'aes-256-gcm', tag_writer_seal_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $enc);
}

function tag_writer_open(string $sealed): array
{
    $raw = (string) base64_decode($sealed, true);
    $json = strlen($raw) > 28
        ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', tag_writer_seal_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)) : false;
    $state = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($state) || $state['expires'] < time()) {
        throw new InputError('時間がかかりすぎました。タグを置き直してください。');
    }
    return $state;
}

/**
 * 1 回分進める。
 * @param ?string $sealed 前回の戻り値の state（最初は null）
 * @param string $response タグの応答（16 進）
 * @return array ['state' => 次に渡すもの, 'apdu' => タグへ送るもの（16 進）] または ['done' => URL の中身]
 */
function tag_writer_step(?string $sealed, string $response): array
{
    $key0 = tag_master_key() ?? throw new InputError('config.php に ntag_key0 が設定されていません。');
    if ($sealed === null) {
        $state = ['seed' => bin2hex(random_bytes(32)), 'expires' => time() + TAG_WRITER_TTL_SEC, 'responses' => []];
    } else {
        $state = tag_writer_open($sealed);
        if (!preg_match('/^([0-9A-Fa-f]{2}){0,300}\z/', $response) || count($state['responses']) > 100) {
            throw new InputError('タグの応答が正しくありません。タグを置き直してください。');
        }
        $state['responses'][] = strtolower($response);
    }
    $flow = tag_writer_flow($state['seed'], $key0, parse_key(config('sdm_mac_key')));
    $flow->current();
    foreach ($state['responses'] as $r) {
        $flow->send((string) hex2bin($r));
    }
    return $flow->valid()
        ? ['state' => tag_writer_seal($state), 'apdu' => bin2hex($flow->current())]
        : ['done' => $flow->getReturn()];
}

/**
 * 仕上がったタグを登録する。すでに登録してあれば名前を変えない。
 * $toOrganizations なら、まだタグがない団体に上から順に割り当て、全部にあれば予備にする
 * @return array{name: string, isNew: bool}
 */
function register_written_tag(array $params, bool $toOrganizations): array
{
    return db_transaction(static function () use ($params, $toOrganizations): array {
        // 同時に 2 台で書いても同じ団体に割り当てないよう、団体の一覧をロックする
        $orgs = db_all('SELECT o.id, o.is_active, EXISTS (SELECT 1 FROM tags t WHERE t.organization_id = o.id) AS has_tag
            FROM organizations o ORDER BY o.sort_order, o.id FOR UPDATE');
        $tag = find_tag($params['uid']);
        if ($tag === null) {
            $free = $toOrganizations ? array_values(array_filter($orgs, static fn (array $o): bool => $o['is_active'] && !$o['has_tag'])) : [];
            $label = '';
            if ($free === []) {
                $used = array_column(db_all('SELECT label FROM tags'), 'label');
                for ($i = 1; in_array($label = "予備$i", $used, true); $i++);
            }
            db_run('INSERT INTO tags (uid, organization_id, label) VALUES (?, ?, ?)', [$params['uid'], $free[0]['id'] ?? null, $label]);
        }
        // 書き込みの確認で読んだ URL を、あとで使えないようにする
        if (db_one('SELECT 1 FROM taps WHERE uid = ? LIMIT 1', [$params['uid']]) === null) {
            raise_tag_counter($params['uid'], $params['ctr']);
        }
        $saved = $tag ?? find_tag($params['uid']);
        return ['name' => tag_display_name($params['uid'], $saved['org_name'], $saved['label']), 'isNew' => $tag === null];
    });
}
