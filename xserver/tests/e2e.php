<?php
declare(strict_types=1);

/**
 * 結合テスト。偽 Supabase とアプリを php -S で起動し、HTTP で一通りの流れを確かめる。
 *   php xserver/tests/e2e.php
 */

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false; // @ で抑えた警告
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});
require __DIR__ . '/../bazaar-app/lib/cmac.php';

const APP_PORT = 18080;
const SB_PORT = 18081;
const APP = 'http://127.0.0.1:' . APP_PORT;
const ORIGIN = APP;
const BASE = APP . '/Bazaarforms';
const MAC_KEY = '00112233445566778899AABBCCDDEEFF';
const UID = '04A1B2C3D4E5F6';

$xserver = realpath(__DIR__ . '/..');
$tmp = sys_get_temp_dir() . '/bazaar-e2e-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'supabase_url' => 'http://127.0.0.1:' . SB_PORT,
    'supabase_service_role_key' => 'test-service-role-key',
    'sdm_mac_key' => MAC_KEY,
    'admin_user' => 'admin',
    'admin_password' => 'secret-password',
    'suspicious_tap_threshold' => 2,
    'suspicious_burst_window_sec' => 300,
    'suspicious_burst_count' => 6,
    'base_path' => '/Bazaarforms',
    'cookie_secure' => false,
], true) . ';');
file_put_contents("$tmp/state.json", '');

function start_server(int $port, string $docRoot, string $router, array $env): mixed
{
    if (@fsockopen('127.0.0.1', $port)) {
        throw new RuntimeException("port $port is already in use (前回のテストのサーバーが残っていないか確認してください)");
    }
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $docRoot, $router];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
    for ($i = 0; $i < 50; $i++) {
        if (@fsockopen('127.0.0.1', $port)) {
            return $proc;
        }
        usleep(100000);
    }
    throw new RuntimeException("server on $port did not start");
}

$servers = [
    start_server(SB_PORT, $tmp, "$xserver/tests/fake-supabase.php", ['FAKE_SB_STATE' => "$tmp/state.json"]),
    start_server(APP_PORT, "$xserver/public_html", "$xserver/tools/dev-router.php", [
        'BAZAAR_CONFIG' => "$tmp/config.php",
    ]),
];
register_shutdown_function(static function () use ($servers, $tmp) {
    foreach ($servers as $p) {
        proc_terminate($p);
    }
    exec('rm -rf ' . escapeshellarg($tmp));
    @unlink(__DIR__ . '/../bazaar-app/cache/admin-summary.json');
});

/** 1 人の来場者（Cookie を持つブラウザ）の代わり */
final class Browser
{
    public array $cookies = [];
    public array $setCookieHeaders = [];

    public function request(string $method, string $url, array $opts = []): array
    {
        $ch = curl_init($url);
        $headers = $opts['headers'] ?? [];
        if ($this->cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))][] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if (isset($opts['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opts['form']));
        } elseif (isset($opts['json'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json']));
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        $body = (string) curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        foreach ($respHeaders['set-cookie'] ?? [] as $sc) {
            $this->setCookieHeaders[] = $sc;
            [$pair] = explode(';', $sc, 2);
            [$k, $v] = explode('=', $pair, 2);
            $this->cookies[$k] = $v;
        }
        return ['status' => $status, 'body' => $body, 'location' => $respHeaders['location'][0] ?? null, 'headers' => $respHeaders];
    }

    public function get(string $path, array $opts = []): array
    {
        return $this->request('GET', BASE . $path, $opts);
    }

    public function post(string $path, array $opts = []): array
    {
        $opts['headers'] = array_merge(['Origin: ' . ORIGIN], $opts['headers'] ?? []);
        return $this->request('POST', BASE . $path, $opts);
    }

    /** タグにタッチしたときと同じ流れ: GET /t → 自動送信される POST /t */
    public function tap(int $ctr): array
    {
        $q = tap_query($ctr);
        $page = $this->get('/t?' . http_build_query($q));
        check(200, $page['status'], "GET /t ctr=$ctr");
        return $this->post('/t', ['form' => $q]);
    }
}

function tap_query(int $ctr): array
{
    $ctrHex = sprintf('%06X', $ctr);
    return ['uid' => UID, 'ctr' => $ctrHex, 'cmac' => strtoupper(bin2hex(compute_sdm_mac(hex2bin(MAC_KEY), UID, $ctrHex)))];
}

$failures = 0;
$checks = 0;
function check(mixed $expected, mixed $actual, string $label): void
{
    global $failures, $checks;
    $checks++;
    if ($expected === $actual) {
        echo "  ✓ $label\n";
        return;
    }
    $failures++;
    echo "  ✗ $label\n      expected " . var_export($expected, true) . "\n      got      " . var_export($actual, true) . "\n";
}
function check_contains(string $needle, string $haystack, string $label): void
{
    check(true, str_contains($haystack, $needle), $label);
}
function balance_of(string $html): ?int
{
    return preg_match('/<span class="num">(\d+)<\/span>/', $html, $m) ? (int) $m[1] : null;
}
function admin_auth(string $pass = 'secret-password'): array
{
    return ['headers' => ['Authorization: Basic ' . base64_encode("admin:$pass")]];
}

$alice = new Browser();
$mallory = new Browser();

echo "■ 投票画面とセッション\n";
check(301, $alice->request('GET', BASE)['status'], '/Bazaarforms は /Bazaarforms/ へ移動');
$r = $alice->get('/');
check(200, $r['status'], '投票画面が表示される');
check(0, balance_of($r['body']), '最初の残高は 0');
check_contains('食品を購入して', $r['body'], '残高 0 の案内が出る');
check(true, isset($alice->cookies['bz_sid']) && strlen($alice->cookies['bz_sid']) === 43, 'セッション Cookie が発行される');
$sc = strtolower($alice->setCookieHeaders[0] ?? '');
check(true, str_contains($sc, 'path=/bazaarforms') && str_contains($sc, 'httponly') && str_contains($sc, 'samesite=lax'), 'Cookie は /Bazaarforms 限定・HttpOnly・SameSite=Lax');
check_contains('/Bazaarforms/assets/style.css', $r['body'], 'CSS の URL に /Bazaarforms が付く');
check(200, $alice->get('/assets/home.js')['status'], 'JavaScript を配信できる');
$sid = $alice->cookies['bz_sid'];
$alice->get('/');
check($sid, $alice->cookies['bz_sid'], '2 回目のアクセスでは Cookie を作り直さない');

echo "\n■ タップ\n";
$q = tap_query(1);
$page = $alice->get('/t?' . http_build_query($q));
check(200, $page['status'], 'GET /t は 200');
check_contains('<form id="claim" method="post" action="/Bazaarforms/t">', $page['body'], 'GET /t は POST /Bazaarforms/t を自動送信するページ');
check(0, balance_of($alice->get('/')['body']), 'GET /t だけでは投票権は増えない');
$r = $alice->post('/t', ['form' => $q]);
check([303, '/Bazaarforms/?tap=ok'], [$r['status'], $r['location']], 'POST /t で投票権を獲得');
$r = $alice->get('/?tap=ok');
check(1, balance_of($r['body']), '残高が 1 になる');
check_contains('投票権を1個獲得しました！', $r['body'], '獲得メッセージが出る');
check_contains('投票先を選ぶ', $r['body'], '投票フォームが出る');
check(false, str_contains($r['body'], '終了した団体'), '無効な団体は投票先に出ない');

$r = $alice->post('/t', ['form' => $q]);
check('/Bazaarforms/?tap=already', $r['location'], '同じ URL の再送は「受け取り済み」');
$r = $mallory->tap(1);
check('/Bazaarforms/tap-error?reason=used', $r['location'], '他人が同じ URL を開くと「使用済み」');

$bad = ['cmac' => '0123456789ABCDEF'] + tap_query(2);
check('/Bazaarforms/tap-error?reason=invalid', $alice->get('/t?' . http_build_query($bad))['location'], '改ざん URL は GET の時点で「無効」');
check('/Bazaarforms/tap-error?reason=invalid', $alice->post('/t', ['form' => $bad])['location'], '改ざん URL の POST も「無効」');
$r = $alice->request('POST', BASE . '/t', ['form' => tap_query(2), 'headers' => ['Origin: https://evil.example']]);
check('/Bazaarforms/tap-error?reason=invalid', $r['location'], '他サイトからの POST /t は拒否');

$alice->request('POST', 'http://127.0.0.1:' . SB_PORT . '/__fail_next', ['headers' => ['apikey: test-service-role-key', 'Authorization: Bearer test-service-role-key']]);
$r = $alice->tap(3);
check(true, str_starts_with((string) $r['location'], '/Bazaarforms/tap-error?reason=retry&next=%2Ft%3F'), 'DB 障害時は再試行できるエラー画面へ');
$err = $alice->request('GET', APP . $r['location']);
check_contains('通信エラーが発生しました', $err['body'], '通信エラーの画面');
preg_match('/<a class="btn" href="([^"]+)"[^>]*>もう一度試す/', $err['body'], $m);
$retry = html_entity_decode($m[1] ?? '');
check(true, str_starts_with($retry, '/Bazaarforms/t?uid='), '「もう一度試す」は /Bazaarforms/t へ戻る');
$page = $alice->request('GET', APP . $retry);
check(200, $page['status'], '再試行の GET /t');
$r = $alice->post('/t', ['form' => tap_query(3)]);
check('/Bazaarforms/?tap=ok', $r['location'], '再試行すると投票権を獲得できる');
$evil = $alice->get('/tap-error?reason=retry&next=' . rawurlencode('https://evil.example/t?x'));
check(false, str_contains($evil['body'], 'もう一度試す'), '再試行先が他サイトならボタンを出さない（オープンリダイレクト防止）');

check(2, json_decode($alice->get('/api/state')['body'], true)['balance'] ?? null, '/api/state で残高 2');

echo "\n■ 投票\n";
$vote = static fn (Browser $b, array $body, array $headers = []) => $b->post('/api/vote', ['json' => $body, 'headers' => $headers]);
$key1 = 'key-' . bin2hex(random_bytes(8));
$r = $vote($alice, ['idempotencyKey' => $key1, 'allocations' => [['organizationId' => 1, 'count' => 1], ['organizationId' => 2, 'count' => 1]]]);
check([200, 'ok', 0], [$r['status'], json_decode($r['body'], true)['status'] ?? null, json_decode($r['body'], true)['balance'] ?? null], '2 団体に 1 票ずつ投票できる');
$r = $vote($alice, ['idempotencyKey' => $key1, 'allocations' => [['organizationId' => 1, 'count' => 1], ['organizationId' => 2, 'count' => 1]]]);
check([200, 'duplicate'], [$r['status'], json_decode($r['body'], true)['status'] ?? null], '同じキーの再送は二重投票にならない');
$r = $vote($alice, ['idempotencyKey' => 'key-' . bin2hex(random_bytes(8)), 'allocations' => [['organizationId' => 1, 'count' => 1]]]);
check([409, 'insufficient'], [$r['status'], json_decode($r['body'], true)['status'] ?? null], '残高を超える投票は拒否');
$r = $vote($alice, ['idempotencyKey' => 'short', 'allocations' => [['organizationId' => 1, 'count' => 1]]]);
check([400, 'invalid'], [$r['status'], json_decode($r['body'], true)['status'] ?? null], '不正なリクエストは 400');
$r = $vote($alice, ['idempotencyKey' => 'key-' . bin2hex(random_bytes(8)), 'allocations' => [['organizationId' => 1, 'count' => 1]]], ['Origin: https://evil.example']);
check([403, 'forbidden'], [$r['status'], json_decode($r['body'], true)['status'] ?? null], '他サイトからの投票は 403');
check(405, $alice->get('/api/vote')['status'], 'GET /api/vote は 405');
$r = $alice->get('/?voted=2&n=1');
check_contains('2票を投票しました。ありがとうございました！', $r['body'], '投票完了メッセージ');
check_contains('1年1組：1票', $r['body'], '投票履歴に出る');
check_contains('投票権が足りません', $alice->get('/?err=insufficient')['body'], '残高不足のメッセージ');
check(false, str_contains($alice->get('/?tap=%3Cscript%3E')['body'], '<script>alert'), 'tap の値は画面に埋め込まれない');

echo "\n■ 管理画面\n";
$admin = new Browser();
check(401, $admin->get('/admin/')['status'], '認証なしは 401');
check(401, $admin->get('/admin/', admin_auth('wrong'))['status'], 'パスワード違いは 401');
check(401, $admin->get('/api/admin/stats')['status'], '管理用 API も認証なしは 401');
check(301, $admin->get('/admin', admin_auth())['status'], '/admin は /admin/ へ移動');
$r = $admin->get('/admin/', admin_auth());
check(200, $r['status'], '管理画面が表示される');
check_contains('data-stats-url="/Bazaarforms/api/admin/stats"', $r['body'], '管理画面の API の URL に /Bazaarforms が付く');
$stats = json_decode($admin->get('/api/admin/stats', admin_auth())['body'], true);
check([2, 2, 0, false], [$stats['summary']['taps'] ?? null, $stats['summary']['votes'] ?? null, $stats['summary']['unused_balance'] ?? null, $stats['voting']['closed'] ?? null], '集計（タップ 2・投票 2・未使用 0・受付中）');
$csv = $admin->get('/api/admin/export?type=organizations', admin_auth());
check(true, str_starts_with($csv['body'], "\u{FEFF}団体ID,団体名,得票数,有効\r\n"), '団体別得票の CSV');
check(true, str_contains($csv['headers']['content-disposition'][0] ?? '', 'attachment; filename="organizations-'), 'CSV はダウンロードされる');
foreach (['stores', 'suspicious', 'taps', 'votes'] as $type) {
    check(200, $admin->get("/api/admin/export?type=$type", admin_auth())['status'], "CSV: $type");
}
check(3, substr_count($admin->get('/api/admin/export?type=taps', admin_auth())['body'], "\r\n"), '全タップの CSV は見出し + 2 行');
check(400, $admin->get('/api/admin/export?type=nope', admin_auth())['status'], '不明な CSV の種類は 400');
$sus = json_decode($admin->get('/api/admin/suspicious', admin_auth())['body'], true);
check([1, 2], [count($sus['items'] ?? []), $sus['thresholds']['taps'] ?? null], '不正が疑われるセッション（しきい値 2 回）');

echo "\n■ 投票の締め切り\n";
$r = $admin->request('POST', BASE . '/api/admin/voting', admin_auth() + ['json' => ['closed' => true]]);
check(403, $r['status'], 'Origin のない締め切り操作は拒否');
$closeReq = static fn (bool $closed) => $admin->post('/api/admin/voting', ['json' => ['closed' => $closed], 'headers' => admin_auth()['headers']]);
$r = $closeReq(true);
check([200, true], [$r['status'], json_decode($r['body'], true)['closed'] ?? null], '投票を締め切れる');
check(true, json_decode($admin->get('/api/admin/stats', admin_auth())['body'], true)['voting']['closed'] ?? null, '締め切りがすぐ集計に出る');
check('/Bazaarforms/tap-error?reason=closed', $alice->tap(4)['location'], '締め切り後のタップは「締め切りました」');
check_contains('投票は締め切りました', $alice->get('/')['body'], '投票画面に締め切りが出る');
$r = $closeReq(false);
check([200, false], [$r['status'], json_decode($r['body'], true)['closed'] ?? null], '受付を再開できる');
check('/Bazaarforms/?tap=ok', $alice->tap(5)['location'], '再開後はまたタップできる');

echo "\n■ 直接開かせないファイル\n";
check(403, $alice->get('/_init.php')['status'], '_init.php は 403');

echo "\n" . ($checks - $failures) . " / $checks passed\n";
exit($failures === 0 ? 0 : 1);
