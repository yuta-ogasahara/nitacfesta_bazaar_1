<?php
declare(strict_types=1);

/**
 * アップロード後の確認。公開 URL に外から HTTP でアクセスして、置き場所や設定の間違いを見つける。
 * 投票権の付与や投票はしない（データを変えない）。
 *   php xserver/tools/check-deploy.php [https://www.nitacfesta.com/Bazaarforms]
 */

$base = rtrim($argv[1] ?? 'https://www.nitacfesta.com/Bazaarforms', '/');
$failed = 0;

function fetch(string $url): array
{
    $ch = curl_init($url);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))][] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = (string) curl_exec($ch);
    return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $body, 'headers' => $headers, 'error' => curl_error($ch)];
}

function check(bool $ok, string $label, string $hint = ''): void
{
    global $failed;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . "\n";
    if (!$ok) {
        $failed++;
        if ($hint !== '') {
            echo "      → $hint\n";
        }
    }
}

$path = (string) parse_url($base, PHP_URL_PATH);
echo "確認先: $base\n\n";

$r = fetch("$base/");
check($r['status'] === 200, "投票画面が開ける（HTTP {$r['status']}）",
    $r['status'] === 500 && str_contains($r['body'], 'PHP 8.1') ? 'PHP のバージョンを 8.1 以上にしてください'
    : ($r['status'] === 404 ? 'public_html/Bazaarforms/ に index.php があるか確認してください'
    : 'bazaar-app/logs/php-error.log を確認してください。config.php が無い・値が間違っている可能性があります'));
check(str_contains($r['body'], 'あなたの投票権'), '投票画面の中身が表示される（Supabase につながっている）',
    '「読み込みに失敗しました」なら supabase_url / supabase_service_role_key を確認してください');
$cookie = strtolower(implode("\n", $r['headers']['set-cookie'] ?? []));
check(str_contains($cookie, 'bz_sid=') && str_contains($cookie, 'secure') && str_contains($cookie, 'path=' . strtolower($path ?: '/')),
    'セッション Cookie が Secure 付きで発行される', 'https で開いているか、config.php の cookie_secure / base_path を確認してください');

$css = fetch("$base/assets/style.css");
check($css['status'] === 200, 'CSS が読み込める', 'assets/ フォルダがアップロードされているか確認してください');

$t = fetch("$base/t?uid=04A1B2C3D4E5F6&ctr=000001&cmac=0000000000000000");
check($t['status'] === 303 && str_contains($t['headers']['location'][0] ?? '', '/tap-error?reason=invalid'),
    "/t が動く（でたらめな URL は「無効」へ。HTTP {$t['status']}）",
    $t['status'] === 404 ? '.htaccess がアップロードされていないか、URL の書き換えが効いていません'
    : (str_contains($t['headers']['location'][0] ?? '', 'reason=retry') ? 'sdm_mac_key の形式（HEX 32 桁）を確認してください' : ''));

$err = fetch("$base/tap-error?reason=used");
check($err['status'] === 200 && str_contains($err['body'], '使用済み'), 'エラー画面が開ける');

$state = fetch("$base/api/state");
check($state['status'] === 200 && isset(json_decode($state['body'], true)['balance']), '/api/state が動く');

$admin = fetch("$base/admin/");
check($admin['status'] === 401, "管理画面はパスワードなしでは開けない（HTTP {$admin['status']}）");
check($admin['status'] !== 401 || str_contains(implode('', $admin['headers']['www-authenticate'] ?? []), 'Basic'), '管理画面でパスワード入力欄が出る');
$stats = fetch("$base/api/admin/stats");
check($stats['status'] === 401, "管理用 API もパスワードなしでは使えない（HTTP {$stats['status']}）");

$init = fetch("$base/_init.php");
check($init['status'] === 403, '_init.php は直接開けない');

// bazaar-app が誤って public_html の中に置かれていないか。
// config.php は実行されても何も出力しないので「200 で中身が空」なら Web から届く場所にある（.htaccess で拒否されていれば 403）
$parent = preg_replace('#/[^/]+$#', '', $base);
foreach (["$parent/bazaar-app/config.php", "$base/bazaar-app/config.php"] as $u) {
    $c = fetch($u);
    check(!($c['status'] === 200 && trim($c['body']) === ''), "bazaar-app が Web から届く場所に無い: {$u}（HTTP {$c['status']}）",
        'bazaar-app/ は public_html の外（nitacfesta.com/bazaar-app/）に置いてください');
}

echo "\n" . ($failed === 0 ? 'すべて OK です。管理画面にログインできるか、ブラウザでも確かめてください。' : "$failed 件の問題があります。") . "\n";
exit($failed === 0 ? 0 : 1);
