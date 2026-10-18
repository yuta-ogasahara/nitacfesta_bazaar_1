<?php
declare(strict_types=1);

const SESSION_COOKIE = 'bz_sid';
const SESSION_MAX_AGE = 60 * 60 * 24 * 3; // 3 日

/** 256bit の乱数トークン（base64url, 43 文字） */
function new_session_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function is_valid_session_token(mixed $token): bool
{
    return is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}\z/', $token) === 1;
}

/** DB に保存するのはトークンの SHA-256 のみ（DB 漏洩時のなりすまし対策） */
function session_id_from_token(string $token): string
{
    return hash('sha256', $token);
}

/**
 * 来場者の匿名セッション ID（DB 用の SHA-256）を返す。Cookie が無ければここで発行する。
 * ヘッダーを送る前（何かを出力する前）に呼ぶこと。
 */
function current_session_id(): string
{
    static $sessionId = null;
    if ($sessionId !== null) {
        return $sessionId;
    }

    $token = $_COOKIE[SESSION_COOKIE] ?? null;
    if (!is_valid_session_token($token)) {
        $token = new_session_token();
        setcookie(SESSION_COOKIE, $token, [
            'expires' => time() + SESSION_MAX_AGE,
            // 同じドメインの他のページには送らない
            'path' => base_path(),
            'secure' => (bool) config('cookie_secure'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $sessionId = session_id_from_token($token);
}
