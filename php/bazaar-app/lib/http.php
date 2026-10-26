<?php
declare(strict_types=1);

/** 公開場所のパス（例: /Bazaarforms）。末尾の / は付かない */
function base_path(): string
{
    return rtrim((string) config('base_path'), '/');
}

/** アプリ内のパスを公開 URL のパスにする。url('/t') → /Bazaarforms/t */
function url(string $path): string
{
    return base_path() . $path;
}

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** このサイト自身のオリジン（https://www.nitacfesta.com） */
function request_origin(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
}

/** 他サイトから送られたリクエスト（CSRF）でないか。$required なら Origin ヘッダーが無いものも拒否する */
function same_origin(bool $required = false): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin === null || $origin === '') {
        return !$required;
    }
    return $origin === request_origin();
}

function no_store(): void
{
    header('Cache-Control: no-store');
}

/** 303 See Other でアプリ内のページへ移動して終了する */
function redirect_to(string $path): never
{
    no_store();
    header('Location: ' . url($path), true, 303);
    exit;
}

function send_json(mixed $body, int $status = 200): never
{
    http_response_code($status);
    no_store();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

/** 許可していないメソッドなら 405 で終了する */
function allow_methods(string ...$methods): void
{
    if (!in_array(request_method(), $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        send_json(['error' => 'method not allowed'], 405);
    }
}

/** JSON のリクエストボディ。読めなければ null */
function read_json_body(): mixed
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return null;
    }
    try {
        return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
}

function log_error(string $context, Throwable|string $e): void
{
    error_log("[$context] " . ($e instanceof Throwable ? get_class($e) . ': ' . $e->getMessage() : $e));
}
