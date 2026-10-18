<?php
declare(strict_types=1);

/**
 * Supabase（PostgREST）への最小限のクライアント。service_role キーを使うのでサーバー側専用。
 */

final class SupabaseError extends RuntimeException
{
}

/** @return mixed デコード済みの JSON */
function sb_request(string $method, string $path, mixed $body = null, array $headers = []): mixed
{
    static $curl = null; // 同じリクエスト内では接続を使い回す
    $base = rtrim((string) config('supabase_url'), '/');
    $key = (string) config('supabase_service_role_key');
    if ($base === '' || $key === '') {
        throw new SupabaseError('supabase_url / supabase_service_role_key is not set');
    }

    $curl ??= curl_init();
    curl_reset($curl);
    $headers = array_merge([
        'apikey: ' . $key,
        'Authorization: Bearer ' . $key,
        'Accept: application/json',
    ], $headers);
    $options = [
        CURLOPT_URL => $base . $path,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($curl, $options);

    $response = curl_exec($curl);
    if ($response === false) {
        throw new SupabaseError("$method $path: " . curl_error($curl));
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status < 200 || $status >= 300) {
        throw new SupabaseError("$method $path: HTTP $status " . substr((string) $response, 0, 500));
    }
    if ($response === '') {
        return null;
    }
    try {
        return json_decode((string) $response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new SupabaseError("$method $path: invalid JSON", 0, $e);
    }
}

/** DB 関数を呼ぶ（POST /rest/v1/rpc/<name>） */
function sb_rpc(string $fn, array $args = []): mixed
{
    // 引数なしでも JSON オブジェクト {} を送る
    return sb_request('POST', '/rest/v1/rpc/' . rawurlencode($fn), $args === [] ? new stdClass() : $args);
}

/** テーブルを読む。$query は PostgREST のクエリ（select / フィルタ / order / limit） */
function sb_select(string $table, array $query): array
{
    $data = sb_request('GET', '/rest/v1/' . rawurlencode($table) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    if (!is_array($data)) {
        throw new SupabaseError("GET $table: unexpected response");
    }
    return $data;
}
