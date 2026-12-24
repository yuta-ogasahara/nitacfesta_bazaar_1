<?php
declare(strict_types=1);

/**
 * PHP 版の自動テスト（本物の MySQL / MariaDB と HTTP を使う）。
 *   TEST_DB_PORT=3306 TEST_DB_USER=... TEST_DB_PASSWORD=... php tests/php/run.php
 * bazaar_test という名前のデータベースの中身をすべて消して使う。
 */

const DB = 'bazaar_test';
const PORT = 18080;
const BASE = 'http://127.0.0.1:' . PORT . '/Bazaarforms';
const UID1 = '04A1B2C3D4E5F6';
const UID2 = '04112233445566';

$dir = sys_get_temp_dir() . '/bazaar-test-' . getmypid();
mkdir($dir);
file_put_contents("$dir/config.php", '<?php return ' . var_export([
    'db_host' => '127.0.0.1', 'db_port' => (int) (getenv('TEST_DB_PORT') ?: 3306), 'db_name' => DB,
    'db_user' => getenv('TEST_DB_USER') ?: 'root', 'db_password' => getenv('TEST_DB_PASSWORD') ?: '',
    'sdm_mac_key' => '00112233445566778899AABBCCDDEEFF', 'ntag_key0' => 'A1A2A3A4A5A6A7A8A9AAABACADAEAFB0', 'admin_user' => 'admin', 'admin_password' => 'pw',
    'base_path' => '/Bazaarforms', 'cookie_secure' => false,
    'supabase_url' => 'http://127.0.0.1:' . (PORT + 1), 'supabase_service_role_key' => 'k',
], true) . ';');
putenv("BAZAAR_CONFIG=$dir/config.php");
putenv('BAZAAR_APP_DIR=' . dirname(__DIR__, 2) . '/php/bazaar-app');
require dirname(__DIR__, 2) . '/php/bazaar-app/lib/bootstrap.php';
ini_set('error_log', "$dir/error.log");

const APP_LOG = __DIR__ . '/../../php/bazaar-app/logs/php-error.log';
$logStart = (int) @filesize(APP_LOG);

$servers = [];
foreach ([[PORT, 'router.php', '8'], [PORT + 1, 'fake-supabase.php', '1']] as [$port, $script, $workers]) {
    $servers[] = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-S', "127.0.0.1:$port", __DIR__ . "/$script"],
        [['file', '/dev/null', 'r'], ['file', "$dir/$script.log", 'w'], ['file', "$dir/$script.log", 'a']], $pipes, null,
        ['PHP_CLI_SERVER_WORKERS' => $workers] + getenv());
}
register_shutdown_function(static function () use ($servers): void {
    foreach ($servers as $s) {
        proc_terminate($s);
    }
    clear_summary_cache();
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', PORT); $i++) {
    usleep(100000);
}
usleep(300000);

$failed = 0;
$count = 0;
function same(mixed $actual, mixed $expected, string $what): void
{
    global $failed, $count;
    $count++;
    if ($actual !== $expected) {
        $failed++;
        echo "NG  $what\n    期待: " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n    実際: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
function has(string $body, string $needle, string $what): void
{
    same(str_contains($body, $needle), true, $what);
}

function handle(string $method, string $path, mixed $body = null, array $o = []): CurlHandle
{
    $c = curl_init(BASE . $path);
    $headers = [];
    if (($o['origin'] ?? true) !== false) {
        $headers[] = 'Origin: ' . (is_string($o['origin'] ?? null) ? $o['origin'] : 'http://127.0.0.1:' . PORT);
    }
    if ($o['json'] ?? false) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($body);
    } elseif (is_array($body)) {
        $body = http_build_query($body);
    }
    if (isset($o['cookie'])) {
        $headers[] = 'Cookie: ' . $o['cookie'];
    }
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
    if ($body !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, $body);
    }
    if ($o['admin'] ?? false) {
        curl_setopt($c, CURLOPT_USERPWD, 'admin:pw');
    }
    return $c;
}
function parse(CurlHandle $c, string $raw): array
{
    [$head, $body] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
    preg_match('/^Location: (.*)$/mi', $head, $m);
    return ['status' => curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'head' => $head, 'body' => $body,
        'to' => isset($m[1]) ? str_replace('/Bazaarforms', '', trim($m[1])) : null];
}
function http(string $method, string $path, mixed $body = null, array $o = []): array
{
    $c = handle($method, $path, $body, $o);
    return parse($c, (string) curl_exec($c));
}
/** 同時に送る */
function parallel(array $handles): array
{
    $m = curl_multi_init();
    array_map(static fn ($c) => curl_multi_add_handle($m, $c), $handles);
    do {
        curl_multi_exec($m, $running);
        curl_multi_select($m, 0.1);
    } while ($running > 0);
    return array_map(static fn ($c) => parse($c, (string) curl_multi_getcontent($c)), $handles);
}
function admin(string $method, string $path, mixed $body = null, array $o = []): array
{
    return http($method, $path, $body, ['admin' => true] + $o);
}
function person(string $name): string
{
    return SESSION_COOKIE . '=' . str_pad($name, 43, '_');
}
function tap_params(string $uid, int $ctr): array
{
    $hex = sprintf('%06X', $ctr);
    return ['uid' => $uid, 'ctr' => $hex, 'cmac' => strtoupper(bin2hex(compute_sdm_mac(parse_key(config('sdm_mac_key')), $uid, $hex)))];
}
function tap(string $who, string $uid, int $ctr): ?string
{
    return http('POST', '/t', tap_params($uid, $ctr), ['cookie' => person($who)])['to'];
}
function vote(string $who, string $key, array $alloc, bool $send = true): mixed
{
    $body = ['idempotencyKey' => $key, 'allocations' => array_map(
        static fn ($id, $n) => ['organizationId' => $id, 'count' => $n], array_keys($alloc), $alloc)];
    $h = handle('POST', '/api/vote', $body, ['json' => true, 'cookie' => person($who)]);
    return $send ? json_decode(parse($h, (string) curl_exec($h))['body'], true) : $h;
}
function voting(bool $closed): array
{
    return json_decode(admin('POST', '/api/admin/voting', ['closed' => $closed], ['json' => true])['body'], true);
}
function reset_db(): void
{
    db()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_merge(...array_map('array_values', db_all('SHOW TABLES'))) as $t) {
        db()->exec("DROP TABLE `$t`");
    }
    db()->exec('SET FOREIGN_KEY_CHECKS = 1');
    clear_summary_cache();
}

// ---------------------------------------------------------------- 引っ越し
reset_db();
same(http('GET', '/admin/')['status'], 401, '管理画面は認証が必要');
foreach (['organizations', 'tags', 'tag?uid=' . UID1, 'year', 'archive?id=1&file=votes.csv', 'import'] as $p) {
    same(http('GET', "/admin/$p")['status'], 401, "/admin/$p は認証が必要");
}
same(admin('GET', '/admin/')['to'], '/admin/import', '空の DB なら取り込みを案内する（テーブルも自動で作る）');
same(admin('POST', '/admin/import', [])['to'], '/admin/?msg=imported', '取り込み');
same(admin('POST', '/admin/import', [])['to'], '/admin/', '2 回目の取り込みはできない');
same(db_all('SELECT id, name, description, is_active FROM organizations ORDER BY id'), [
    ['id' => 3, 'name' => '1年1組', 'description' => '', 'is_active' => 1],
    ['id' => 7, 'name' => '1年2組', 'description' => 'たこ焼き', 'is_active' => 0],
    ['id' => 9, 'name' => '軽音楽部', 'description' => '', 'is_active' => 1]], '団体の取り込み（ページ分割）');
same(array_column(list_tags(), 'name'), ['1年1組', '予備1'], 'タグの取り込み');
same(db_int('SELECT COUNT(*) FROM taps'), 3, 'タップの取り込み');
same(db_one('SELECT created_at FROM votes')['created_at'], '2026-11-01 10:00:00.123456', '日時は日本時間になる');
same(get_voting_status()['closed'], true, '取り込んだら締め切り状態');
$csv = admin('GET', '/api/admin/export?type=votes')['body'];
has($csv, "5,2026-11-01 10:00:00,3,1年1組,2,aaaaaaaaaaaa", '全投票の CSV');

// ---------------------------------------------------------------- 年度の切り替え
voting(false);
$r = admin('POST', '/admin/year', ['label' => '2026年度', 'organizations' => 'keep', 'sure' => '1']);
has($r['body'], '投票を受付中です', '受付中は切り替えできない');
same(db_int('SELECT COUNT(*) FROM votes'), 1, '受付中の切り替えで何も消えない');
voting(true);
$r = admin('POST', '/admin/year', ['label' => '2026年度', 'organizations' => 'keep']);
has($r['body'], 'チェックを入れてください', '確認のチェックが必要');
same(admin('POST', '/admin/year', ['label' => '2026年度', 'organizations' => 'keep', 'sure' => '1'], ['origin' => 'https://evil.example'])['status'], 403, '他サイトからの送信は拒否');
same(admin('POST', '/admin/year', ['label' => '2026年度', 'organizations' => 'keep', 'sure' => '1'], ['origin' => false])['status'], 403, 'Origin なしも拒否');
same(admin('POST', '/admin/year', ['label' => '2026年度', 'organizations' => 'keep', 'sure' => '1'])['to'], '/admin/year?msg=done', '切り替え');
same([db_int('SELECT COUNT(*) FROM votes'), db_int('SELECT COUNT(*) FROM taps'), db_int('SELECT COUNT(*) FROM sessions'), db_int('SELECT COUNT(*) FROM organizations')], [0, 0, 0, 3], '記録だけ空になる');
$a = list_archives()[0]['id'];
foreach (ARCHIVE_EXPORTS as $type) {
    same(admin('GET', "/admin/archive?id=$a&file=$type.csv")['status'], 200, "記録 $type.csv");
}
same(admin('GET', "/admin/archive?id=$a&file=votes.csv")['body'], $csv, '保存した CSV は切り替え前と同じ');
$backup = json_decode(admin('GET', "/admin/archive?id=$a&file=backup.json")['body'], true);
same([count($backup['taps']), count($backup['votes']), $backup['votes'][0]['session_id']], [3, 1, str_repeat('a', 64)], '全データの控え');
same(admin('GET', "/admin/archive?id=$a&file=../x.csv")['status'], 404, '存在しない記録');
has(admin('GET', '/admin/year')['body'], '2026年度', '記録の一覧');

has(http('GET', '/')['body'], 'ただいま準備中です', '切り替えたら準備中');
same(tap('p1', UID1, 100), '/tap-error?reason=preparing', '準備中はタッチできない');
same(voting(false)['preparing'], false, '受付を始める');
same(tap('p1', UID1, 42), '/tap-error?reason=used', '前の年度の URL は使えない');
same(tap('p1', UID1, 7), '/tap-error?reason=used', '前の年度のさらに前の URL も使えない');
same(tap('p1', UID1, 43), '/?tap=ok', '新しい URL は使える');

// ---------------------------------------------------------------- タップと投票
same(tap('p1', UID1, 43), '/?tap=already', '同じ人の再送');
same(tap('p2', UID1, 43), '/tap-error?reason=used', '他人の使い回し');
same(http('POST', '/t', ['cmac' => str_repeat('0', 16)] + tap_params(UID1, 44))['to'], '/tap-error?reason=invalid', '偽造');
same(http('GET', '/t?' . http_build_query(tap_params(UID1, 50)), null, ['cookie' => person('p1')])['status'], 200, 'GET は確認ページ');
same(db_int('SELECT COUNT(*) FROM taps WHERE ctr = 50'), 0, 'GET では消費しない');
$qr = qr_issue(UID1);
same(tap('p3', UID1, hexdec($qr['ctr'])), '/?tap=ok', 'QR');
same(tap('p3', UID1, QR_CTR_BASE + (time() - 200) % QR_CTR_BASE), '/tap-error?reason=expired', '期限切れの QR');
same(vote('p1', 'key-aaaa1', [3 => 2])['status'], 'insufficient', '残高不足');
same(vote('p1', 'key-aaaa2', [7 => 1])['status'], 'invalid', '投票先に出していない団体');
same(vote('p1', 'key-aaaa3', [999 => 1])['status'], 'invalid', '存在しない団体');
same(vote('nobody', 'key-aaaa4', [3 => 1])['status'], 'insufficient', 'セッションなし');
same(vote('p1', 'key-aaaa5', [3 => 1]), ['status' => 'ok', 'balance' => 0], '投票');
same(vote('p1', 'key-aaaa5', [3 => 1])['status'], 'duplicate', '同じキーの再送');
has(http('GET', '/', null, ['cookie' => person('p1')])['body'], '1年1組：1票', '投票履歴');
same(json_decode(http('GET', '/api/state', null, ['cookie' => person('p1')])['body'], true), ['balance' => 0, 'closed' => false, 'history' => 1], '状態の API');

// ---------------------------------------------------------------- 同時アクセス
$n = 40;
$r = parallel(array_map(static fn ($i) => handle('POST', '/t', tap_params(UID1, 1000), ['cookie' => person("race$i")]), range(1, $n)));
$to = array_count_values(array_column($r, 'to'));
ksort($to);
same($to, ['/?tap=ok' => 1, '/tap-error?reason=used' => $n - 1], '同じ URL を同時に開いても 1 人だけ');
$r = parallel(array_map(static fn ($i) => handle('POST', '/t', tap_params(UID1, 2000 + $i), ['cookie' => person('multi')]), range(1, $n)));
same(array_count_values(array_column($r, 'to')), ['/?tap=ok' => $n], '同じ人の同時タップがすべて通る');
same(db_int('SELECT balance FROM sessions WHERE id = ?', [session_id_from_token(str_pad('multi', 43, '_'))]), $n, '残高が正しい');
$r = parallel(array_map(static fn ($i) => vote('multi', "race-key-$i", [3 => 3], false), range(1, $n)));
$st = array_count_values(array_map(static fn ($x) => json_decode($x['body'], true)['status'], $r));
ksort($st);
same($st, ['insufficient' => $n - 13, 'ok' => 13], '同時に投票しても残高を超えない');
$r = parallel(array_map(static fn () => vote('multi', 'same-key-1', [3 => 1], false), range(1, 10)));
$st = array_count_values(array_map(static fn ($x) => json_decode($x['body'], true)['status'], $r));
ksort($st);
same($st, ['duplicate' => 9, 'ok' => 1], '同じキーを同時に送っても 1 回だけ');
$r = parallel(array_map(static fn ($i) => $i === 20 ? handle('POST', '/api/admin/voting', ['closed' => true], ['json' => true, 'admin' => true])
    : handle('POST', '/t', tap_params(UID2, $i + 1), ['cookie' => person("c$i")]), range(0, $n)));
$ok = count(array_filter($r, static fn ($x) => $x['to'] === '/?tap=ok'));
$closed = count(array_filter($r, static fn ($x) => $x['to'] === '/tap-error?reason=closed'));
same([$ok + $closed, db_int('SELECT COUNT(*) FROM taps WHERE uid = ?', [UID2])], [$n, $ok], '締め切りと同時のタップに取りこぼしがない');
same(db_int('SELECT COALESCE(SUM(total_earned - balance), 0) FROM sessions'), db_int('SELECT SUM(count) FROM votes'), '使った票と投票数が合う');
voting(false);

// ---------------------------------------------------------------- 集計と不正の判定
clear_summary_cache();
$s = json_decode(admin('GET', '/api/admin/stats')['body'], true);
same($s['summary']['taps'], db_int('SELECT COUNT(*) FROM taps'), '集計のタップ数');
same([$s['organizations'][0]['name'], $s['organizations'][0]['votes']], ['1年1組', 1 + 39 + 1], '集計の得票数');
$sus = json_decode(admin('GET', '/api/admin/suspicious')['body'], true);
same([$sus['items'][0]['level'], $sus['items'][0]['taps']], ['high', $n], '連続タッチを「高」にする');
same(count(array_filter($sus['items'][0]['reasons'], static fn ($x) => str_contains($x['text'], '自分の店への投票'))), 1, '自分の店への投票の判定');
same($sus['excluding_high']['organizations'][0]['adjusted'], 1, '「高」を除いた得票');

// ---------------------------------------------------------------- 団体
same(admin('POST', '/admin/organizations', ['action' => 'add', 'list' => "2年1組、クレープ\r\n\r\n2年2組\tポテト, 大盛り\r\n　文芸部　\r\n"])['to'], '/admin/organizations?msg=added', '団体の追加');
same(array_map(static fn ($o) => [$o['name'], $o['description']], array_slice(list_organizations(), 3)),
    [['2年1組', 'クレープ'], ['2年2組', 'ポテト, 大盛り'], ['文芸部', '']], '区切りと空白');
has(admin('POST', '/admin/organizations', ['action' => 'add', 'list' => "新団体\n文芸部"])['body'], 'すでに登録されています', '同じ名前は追加できない');
same(db_one("SELECT 1 FROM organizations WHERE name = '新団体'"), null, '誤りがあれば 1 件も追加しない');
$id = db_int("SELECT id FROM organizations WHERE name = '文芸部'");
admin('POST', '/admin/organizations', ['action' => 'up', 'id' => $id]);
same(array_column(list_organizations(), 'name'), ['1年1組', '1年2組', '軽音楽部', '2年1組', '文芸部', '2年2組'], '並べ替え');
same(admin('POST', '/admin/organizations', ['action' => 'save', 'id' => $id, 'name' => '<b>文芸部</b>', 'description' => 'x', 'active' => '1'])['to'], '/admin/organizations?msg=saved', '変更');
has(http('GET', '/', null, ['cookie' => person('multi')])['body'], '投票', '投票画面');
same(str_contains(admin('GET', '/admin/organizations')['body'], '<b>文芸部'), false, 'HTML はそのまま出さない');
has(admin('POST', '/admin/organizations', ['action' => 'delete', 'id' => 3])['body'], 'すでに票が入っている', '票のある団体は削除できない');
same(admin('POST', '/admin/organizations', ['action' => 'delete', 'id' => $id])['to'], '/admin/organizations?msg=deleted', '削除');

// ---------------------------------------------------------------- タグ
$new = '04AABBCCDDEEFF';
$q = http_build_query(tap_params($new, 5));
$r = admin('POST', '/admin/tags', ['action' => 'mode_on']);
has($r['head'], TAG_MODE_COOKIE . '=1', 'タッチで登録を始める');
$mode = person('admin') . '; ' . TAG_MODE_COOKIE . '=1';
same(http('GET', "/t?$q", null, ['cookie' => $mode])['to'], "/admin/tag?$q", '登録中は登録画面へ移る');
has(admin('GET', "/admin/tag?$q")['body'], 'まだ登録されていません', '新しいタグ');
same(admin('GET', "/admin/tag?uid=$new")['to'], '/admin/tags', 'タッチせずに新しいタグは登録できない');
same(admin('POST', '/admin/tag', ['uid' => $new, 'ctr' => '000005', 'cmac' => str_repeat('0', 16), 'target' => '9', 'active' => '1'])['to'], '/admin/tags', '偽の番号では登録できない');
has(admin('POST', '/admin/tag', tap_params($new, 5) + ['target' => '', 'active' => '1'])['body'], '選んでください', '団体を選ばないと誤り');
same(admin('POST', '/admin/tag', tap_params($new, 5) + ['target' => '9', 'active' => '1'])['to'], '/admin/tags?msg=saved', 'タグの登録');
same(find_tag($new)['org_name'], '軽音楽部', 'タグの団体');
same(tap('p9', $new, 5), '/tap-error?reason=used', '登録に使った URL では票をもらえない');
same(tap('p9', $new, 6), '/?tap=ok', '次のタッチは使える');
admin('POST', '/admin/tag', ['uid' => $new, 'target' => '9']);
same(tap('p9', $new, 7), '/tap-error?reason=disabled', '停止したタグは使えない');
same(tap('p9', $new, hexdec(qr_issue($new)['ctr'])), '/tap-error?reason=disabled', '停止したタグの QR も使えない');
admin('POST', '/admin/tag', ['uid' => $new, 'target' => 'other', 'label' => '予備9', 'active' => '1']);
same(tag_names()['u' . $new], '予備9', '予備にする');
foreach (['/admin/', '/admin/organizations', '/admin/tags', "/admin/tag?uid=$new", '/admin/year', '/qr?s=' . UID1 . '&k=' . qr_link_key(UID1)] as $p) {
    same(admin('GET', $p)['status'], 200, "$p が開ける");
}
same(admin('POST', '/admin/tag', ['uid' => $new, 'action' => 'delete'])['to'], '/admin/tags?msg=deleted', 'タグの登録を消す');

// ---------------------------------------------------------------- 団体も空にする切り替え
voting(true);
same(admin('POST', '/admin/year', ['label' => '2027年度', 'organizations' => 'clear', 'sure' => '1'])['to'], '/admin/year?msg=done', '2 回目の切り替え');
same([db_int('SELECT COUNT(*) FROM organizations'), db_int('SELECT COUNT(*) FROM tags'), count(list_archives())], [0, 2, 2], '団体は消え、タグと記録は残る');
same(find_tag(UID1)['organization_id'], null, 'タグの割り当てが外れる');
voting(false);
same(tap('p1', UID1, 2000 + $n), '/tap-error?reason=used', '2 年目に使った URL も使えない');
same(admin('GET', '/admin/import')['to'], '/admin/', '切り替え後に取り込みは出ない');

// ---------------------------------------------------------------- 設定
same(http('GET', '/admin/settings')['status'], 401, '設定は認証が必要');
same(http('GET', '/admin/help')['status'], 401, '使い方は認証が必要');
db()->exec('DROP TABLE app_settings');
same([http('GET', '/')['status'], http('GET', '/logo')['status']], [200, 404], '更新直後（テーブルなし）でも投票画面は出る');
same(admin('GET', '/admin/settings')['status'], 200, '管理画面を開くと足りないテーブルができる');
$set = static fn (array $body, array $o = []): array => admin('POST', '/admin/settings', $body, $o);
same($set(['action' => 'name', 'site_name' => 'x'], ['origin' => 'https://evil.example'])['status'], 403, '他サイトから設定できない');
same($set(['action' => 'name', 'site_name' => '<i>投票2027</i>'])['to'], '/admin/settings?msg=name', 'サイト名');
$home = http('GET', '/')['body'];
same([substr_count($home, '&lt;i&gt;投票2027&lt;/i&gt;'), str_contains($home, '<i>')], [2, false], 'サイト名が見出しとタブに出る');
has($set(['action' => 'name', 'site_name' => '　'])['body'], 'サイト名を入力', '空のサイト名');

$png = "$dir/logo.png";
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$upload = static function (string $file): array {
    $c = handle('POST', '/admin/settings', null, ['admin' => true]);
    curl_setopt($c, CURLOPT_POSTFIELDS, ['action' => 'logo', 'logo' => new CURLFile($file, 'image/png', 'logo.png')]);
    return parse($c, (string) curl_exec($c));
};
has(http('GET', '/')['body'], 'nitacfesta-logo.png', '最初のロゴ');
same($upload($png)['to'], '/admin/settings?msg=logo', 'ロゴの変更');
preg_match('#/logo\?v=[0-9a-f]+#', http('GET', '/')['body'], $m);
$r = http('GET', $m[0] ?? '/none');
same([$r['status'], $r['body'] === file_get_contents($png), str_contains($r['head'], 'image/png')], [200, true, true], 'ロゴの画像');
file_put_contents("$dir/bad.png", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
has($upload("$dir/bad.png")['body'], 'PNG・JPEG・WebP', '画像でないファイルは断る');
file_put_contents("$dir/big.png", file_get_contents($png) . str_repeat('x', LOGO_MAX_BYTES));
has($upload("$dir/big.png")['body'], '2MBまで', '大きすぎる画像は断る');
$set(['action' => 'logo_none']);
same(str_contains(http('GET', '/')['body'], '<img'), false, 'ロゴを出さない');
$set(['action' => 'logo_default']);
has(http('GET', '/')['body'], 'nitacfesta-logo.png', '最初のロゴに戻す');

$old = qr_link_key(UID1);
$set(['action' => 'qr']);
load_settings(fresh: true);
same([http('GET', '/qr?s=' . UID1 . "&k=$old")['status'], http('GET', '/qr?s=' . UID1 . '&k=' . qr_link_key(UID1))['status']], [403, 200], 'QR リンクの作り直し');

$th = ['suspicious_same_store_window_sec' => '10', 'suspicious_same_store_burst' => '6', 'suspicious_same_store_total' => '8', 'suspicious_min_move_sec' => '0',
    'suspicious_self_vote_min_taps' => '7', 'suspicious_self_vote_percent' => '80', 'suspicious_total_taps' => '30'];
same($set(['action' => 'thresholds'] + $th)['to'], '/admin/settings?msg=thresholds', '判定の数字');
load_settings(fresh: true);
same(suspicious_thresholds(), ['sameStoreWindowSec' => 600, 'sameStoreBurst' => 6, 'sameStoreTotal' => 8, 'minMoveSec' => 0, 'selfVoteMinTaps' => 7, 'selfVotePercent' => 80, 'totalTaps' => 30], '判定に使われる');
has($set(['action' => 'thresholds', 'suspicious_self_vote_percent' => '101'] + $th)['body'], '範囲から外れている', '範囲外の数字は断る');
$set(['action' => 'thresholds_default']);
load_settings(fresh: true);
same(suspicious_thresholds()['sameStoreWindowSec'], 300, '標準に戻す');

$login = static function (string $userpwd): int {
    $c = handle('GET', '/api/admin/stats');
    curl_setopt($c, CURLOPT_USERPWD, $userpwd);
    return parse($c, (string) curl_exec($c))['status'];
};
has($set(['action' => 'login', 'user' => 'admin', 'password' => 'short', 'confirm' => 'short'])['body'], '10文字以上', '短いパスワードは断る');
has($set(['action' => 'login', 'user' => 'admin', 'password' => 'new-password-1', 'confirm' => 'new-password-2'])['body'], '違います', '確認の入力が違う');
same($login('admin:pw'), 200, '誤りのときは変わらない');
same($set(['action' => 'login', 'user' => 'festa', 'password' => 'new-password-1', 'confirm' => 'new-password-1'])['to'], '/admin/settings?msg=login', 'ログインの変更');
same([$login('admin:pw'), $login('festa:new-password-1'), $login('festa:pw'), $login('admin:new-password-1')], [401, 200, 401, 401], '新しいログインだけが使える');
$config = file_get_contents("$dir/config.php");
file_put_contents("$dir/config.php", str_replace("'pw'", "'reset-by-config'", $config));
same([$login('admin:reset-by-config'), $login('festa:new-password-1')], [200, 401], '忘れたときは config.php を書き換えると戻る');
file_put_contents("$dir/config.php", str_replace("'" . DB . "'", "'no_such_db'", $config));
$r = admin('GET', '/admin/');
same([$r['status'], str_contains($r['body'], 'データベースにつながりません')], [503, true], 'DB につながらないときは案内を出し、中には入れない');
same(http('GET', '/')['status'], 200, 'DB につながらなくても投票画面はエラーの案内を出す');
file_put_contents("$dir/config.php", $config);
db()->exec('DELETE FROM app_settings');

// ---------------------------------------------------------------- 新品タグの書き込み（リーダーとタグは模擬）
same(http('POST', '/api/admin/tagwriter', [], ['json' => true])['status'], 401, 'タグの書き込みは認証が必要');
same(admin('POST', '/api/admin/tagwriter', [], ['json' => true, 'origin' => 'https://evil.example'])['status'], 403, '他サイトからは書き込めない');
same(bin2hex("\x00") . '4000e0000100c1f1e12c00003f00004b00004b0000', tag_target_settings(), '設定が tools/ntag と同じ');
has(admin('GET', '/admin/writer')['body'], 'writer-start', '書き込みの画面');
$config = file_get_contents("$dir/config.php");
file_put_contents("$dir/config.php", str_replace("'A1A2A3A4A5A6A7A8A9AAABACADAEAFB0'", "'" . str_repeat('0', 32) . "'", $config));
has(admin('GET', '/admin/writer')['body'], 'まだ使えません', 'Key 0 が初期値のままなら使わせない');
file_put_contents("$dir/config.php", $config);
db()->exec('DELETE FROM taps');
db()->exec('DELETE FROM tags');
add_organizations('書込テスト団体');
exec('node --version 2>/dev/null', $o, $noNode);
if ($noNode === 0) {
    $out = [];
    exec('node ' . escapeshellarg(__DIR__ . '/writer.test.mjs') . ' ' . BASE . ' ' . config('ntag_key0') . ' ' . config('sdm_mac_key') . ' 2>&1', $out, $code);
    same($code, 0, "タグの書き込み\n" . implode("\n", $out));
    echo '書き込み: ', end($out), "\n";
    $written = '04C0FFEE000001';
    same(find_tag($written)['org_name'], '書込テスト団体', '書き込んだタグが登録される');
    same(tap('w1', $written, 1), '/tap-error?reason=used', '書き込みの確認で読んだ URL は使えない');
    $n = db_int('SELECT min_ctr FROM tag_counters WHERE uid = ?', [$written]);
    same(tap('w1', $written, $n + 1), '/?tap=ok', '次のタッチから使える');
} else {
    echo "node がないので、タグの書き込みのテストは飛ばしました\n";
}

// ---------------------------------------------------------------- 使い方
require __DIR__ . '/sync-manual.php';
same(file_get_contents(APP_DIR . '/manual.md') === manual_from_readme(), true, '使い方が README と同じ（違うときは php tests/php/sync-manual.php）');
$help = admin('GET', '/admin/help')['body'];
$article = substr($help, strpos($help, '<article'));
preg_match_all('/href="#([^"]+)"/', $help, $links);
preg_match_all('/ id="([^"]+)"/', $help, $ids);
same(array_values(array_diff($links[1], $ids[1])), [], '使い方の中のリンク先がある');
same(preg_match('/\*\*|```|^\||\]\(/m', strip_tags($article)), 0, '使い方に変換もれがない');
// 飾りの記号と空白を除いた文章が、元と 1 文字も違わない
$plain = preg_replace(['/^```.*$/m', '/^\|[-| ]+\|$/m', '/^---+$/m', '/^\s*(#{1,4} |- |\d+\. )/m', '/\]\([^)\s]+\)/', '/[\s|*`\[\]<>]+/u'], '', file_get_contents(APP_DIR . '/manual.md'));
$shown = preg_replace('/[\s|*`\[\]<>]+/u', '', html_entity_decode(strip_tags(substr($article, 0, strpos($article, '</article>'))), ENT_QUOTES, 'UTF-8'));
same($shown === $plain, true, '使い方の文章が欠けていない');
same(markdown_html("1. a\n\n   ```\n   <x>\n   ```\n\n2. **b**"), "<ol><li>a<pre><code>&lt;x&gt;</code></pre>\n</li><li><strong>b</strong></li></ol>\n", '番号つきの中のコード');

// サーバー側のエラーは bazaar-app/logs に出る。テスト開始後に増えた分だけを見る
$log = (string) @file_get_contents("$dir/error.log") . substr((string) @file_get_contents(APP_LOG), $logStart);
same(preg_match('/PHP (Warning|Fatal|Notice|Deprecated).*/', $log, $m) ? $m[0] : null, null, 'PHP の警告・エラーがない');
if ($failed === 0) {
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
}
echo $failed === 0 ? "OK: $count 件\n" : "NG: $count 件中 $failed 件\n(ログ: $dir)\n";
exit($failed === 0 ? 0 : 1);
