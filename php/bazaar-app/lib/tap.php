<?php
declare(strict_types=1);

/**
 * タップ処理本体。
 *   1. パラメータ形式チェック
 *   2. CMAC 検証（定数時間比較）
 *   3. リプレイ防止付きで投票権を付与
 *
 * $redeem は uid+ctr の記録と残高加算を原子的に行う関数（本番は Supabase の redeem_tap）。
 *   fn(string $sessionId, string $uid, int $ctr): 'ok' | 'already_mine' | 'used' | 'closed'
 *
 * 戻り値: ['kind' => 'granted' | 'already_mine' | 'used' | 'closed' | 'invalid' | 'expired' | 'error', 'error' => ?Throwable]
 *   expired は期限切れの QR コード（lib/qr.php）
 */
function process_tap(array $query, string $sessionId, string $key, callable $redeem): array
{
    $params = parse_sun_params($query['uid'] ?? null, $query['ctr'] ?? null, $query['cmac'] ?? null);
    if ($params === null || !verify_sun_mac($key, $params)) {
        return ['kind' => 'invalid'];
    }
    if (qr_expired($params)) {
        return ['kind' => 'expired'];
    }

    try {
        $status = $redeem($sessionId, $params['uid'], $params['ctr']);
    } catch (Throwable $e) {
        return ['kind' => 'error', 'error' => $e];
    }
    return match ($status) {
        'ok' => ['kind' => 'granted'],
        'already_mine' => ['kind' => 'already_mine'],
        'closed' => ['kind' => 'closed'],
        default => ['kind' => 'used'],
    };
}

/** 副作用なしで URL の正当性だけを確認する（GET /t 用） */
function check_tap_url(array $query, string $key): ?array
{
    $params = parse_sun_params($query['uid'] ?? null, $query['ctr'] ?? null, $query['cmac'] ?? null);
    if ($params === null || !verify_sun_mac($key, $params)) {
        return null;
    }
    return $params;
}

/** Supabase の redeem_tap() を呼ぶ */
function supabase_redeem(string $sessionId, string $uid, int $ctr): string
{
    $data = sb_rpc('redeem_tap', ['p_session' => $sessionId, 'p_uid' => $uid, 'p_ctr' => $ctr]);
    $row = is_array($data) && array_is_list($data) ? ($data[0] ?? null) : $data;
    $status = is_array($row) ? ($row['status'] ?? null) : null;
    if (!in_array($status, ['ok', 'already_mine', 'used', 'closed'], true)) {
        throw new RuntimeException('unexpected redeem_tap result: ' . json_encode($data));
    }
    return $status;
}

/**
 * GET /t が返すページ。開いた瞬間に JavaScript で POST /t を送り、そこで初めて投票権を消費する。
 * リンクプレビューやセキュリティ製品の URL 検査は JavaScript を実行しないため、
 * それらのアクセスで投票権が消費されることはない。
 */
function render_claim_page(array $params, string $action): string
{
    $hidden = static fn (string $name, string $value): string =>
        '<input type="hidden" name="' . $name . '" value="' . preg_replace('/[^0-9A-F]/', '', $value) . '">';
    $action = htmlspecialchars($action, ENT_QUOTES);
    return <<<HTML
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>投票権を受け取っています…</title>
<style>
body{margin:0;background:#fbec9d;color:#222;font-family:-apple-system,BlinkMacSystemFont,"Hiragino Sans","Noto Sans JP",sans-serif}
main{max-width:560px;margin:0 auto;padding:48px 16px;text-align:center}
p{font-size:1.15rem;font-weight:700}
button{width:100%;padding:14px;border:none;border-radius:12px;background:#9f3b42;color:#fff;font-size:1.1rem;font-weight:700}
</style>
</head>
<body>
<main>
<form id="claim" method="post" action="{$action}">
{$hidden('uid', $params['uid'])}
{$hidden('ctr', $params['ctrHex'])}
{$hidden('cmac', $params['cmac'])}
<p id="msg">投票権を受け取っています…</p>
<noscript><button type="submit">投票権を受け取る</button></noscript>
</form>
</main>
<script>document.getElementById("claim").submit();</script>
</body>
</html>
HTML;
}
