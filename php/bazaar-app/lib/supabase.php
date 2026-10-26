<?php
declare(strict_types=1);

/**
 * Supabase（PostgREST）への最小限のクライアント。service_role キーを使うのでサーバー側専用。
 */

final class SupabaseError extends RuntimeException
{
}

/** curl に渡すオプション（接続先・認証ヘッダー・タイムアウト） */
function sb_curl_options(string $method, string $path, mixed $body = null, array $headers = []): array
{
    $base = rtrim((string) config('supabase_url'), '/');
    $key = (string) config('supabase_service_role_key');
    if ($base === '' || $key === '') {
        throw new SupabaseError('supabase_url / supabase_service_role_key is not set');
    }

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
    return $options;
}

/** @return mixed デコード済みの JSON */
function sb_request(string $method, string $path, mixed $body = null, array $headers = []): mixed
{
    static $curl = null; // 同じリクエスト内では接続を使い回す
    $options = sb_curl_options($method, $path, $body, $headers);
    $curl ??= curl_init();
    curl_reset($curl);
    curl_setopt_array($curl, $options);

    $response = curl_exec($curl);
    if ($response === false) {
        throw new SupabaseError("$method $path: " . curl_error($curl));
    }
    return sb_decode($method, $path, (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $response);
}

/** 応答の確認と JSON のデコード */
function sb_decode(string $method, string $path, int $status, string $response): mixed
{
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

function sb_table_path(string $table, array $query): string
{
    return '/rest/v1/' . rawurlencode($table) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/** テーブルを読む。$query は PostgREST のクエリ（select / フィルタ / order / limit） */
function sb_select(string $table, array $query): array
{
    $data = sb_request('GET', sb_table_path($table, $query));
    if (!is_array($data)) {
        throw new SupabaseError("GET $table: unexpected response");
    }
    return $data;
}

/**
 * いくつかのテーブルを同時に読む。DB が遠く 1 回ごとの往復に時間がかかるので、順番に読むより早く終わる。
 * @param array<string, array{0: string, 1: array}> $requests 名前 => [テーブル, クエリ]
 * @return array<string, array> 名前 => 結果の行
 */
function sb_select_many(array $requests): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $name => [$table, $query]) {
        $path = sb_table_path($table, $query);
        $curl = curl_init();
        curl_setopt_array($curl, sb_curl_options('GET', $path));
        curl_multi_add_handle($multi, $curl);
        $handles[$name] = [$curl, $path];
    }
    try {
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0 && curl_multi_select($multi, 1.0) === -1) {
                usleep(1000);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $name => [$curl, $path]) {
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($code === 0) {
                throw new SupabaseError("GET $path: " . (curl_error($curl) ?: 'no response'));
            }
            $data = sb_decode('GET', $path, $code, (string) curl_multi_getcontent($curl));
            if (!is_array($data)) {
                throw new SupabaseError("GET $path: unexpected response");
            }
            $out[$name] = $data;
        }
        return $out;
    } finally {
        foreach ($handles as [$curl]) {
            curl_multi_remove_handle($multi, $curl);
        }
    }
}
