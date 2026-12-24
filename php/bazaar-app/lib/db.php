<?php
declare(strict_types=1);

/** MySQL / MariaDB への接続と、小さな補助関数 */

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) config('db_host'), (int) (config('db_port') ?? 3306), (string) config('db_name'));
        $pdo = new PDO($dsn, (string) config('db_user'), (string) config('db_password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        // サーバーの設定に左右されないようにする。日時は日本時間で保存し、長すぎる値などは黙って切らずにエラーにする
        $pdo->exec("SET SESSION time_zone = '+09:00', "
            . "sql_mode = 'STRICT_ALL_TABLES,ONLY_FULL_GROUP_BY,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $pdo;
}

function db_run(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/** @return list<array<string, mixed>> */
function db_all(string $sql, array $params = []): array
{
    return db_run($sql, $params)->fetchAll();
}

function db_one(string $sql, array $params = []): ?array
{
    $row = db_run($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function db_int(string $sql, array $params = []): int
{
    return (int) db_run($sql, $params)->fetchColumn();
}

/** MySQL のエラー番号（1062 = 重複、1213 = デッドロック、1205 = ロック待ちの時間切れ、1146 = テーブルが無い） */
function db_errno(Throwable $e): int
{
    return $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
}

/** トランザクションの中で $fn を実行する。他の処理とぶつかったら最初からやり直す（$fn は DB 以外に影響を与えないこと） */
function db_transaction(callable $fn): mixed
{
    for ($try = 1; ; $try++) {
        db()->beginTransaction();
        try {
            $result = $fn();
            db()->commit();
            return $result;
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($try >= 5 || !in_array(db_errno($e), [1213, 1205], true)) {
                throw $e;
            }
            usleep(random_int(5000, 30000) * $try);
        }
    }
}

/** たくさんの行をまとめて追加する */
function db_insert_many(string $table, array $columns, array $rows): void
{
    foreach (array_chunk($rows, 200) as $chunk) {
        $one = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        db_run("INSERT INTO $table (" . implode(',', $columns) . ') VALUES ' . implode(',', array_fill(0, count($chunk), $one)),
            array_merge(...array_map('array_values', $chunk)));
    }
}

/** DB の日時（日本時間）を、時差つきの形（2026-11-01T10:00:00.123456+09:00）にする */
function iso_time(?string $at): ?string
{
    return $at === null ? null : str_replace(' ', 'T', $at) . '+09:00';
}

/** 画面や CSV に出す日時（2026-11-01 10:00:00） */
function plain_time(?string $at): string
{
    return $at === null ? '' : substr($at, 0, 19);
}

/** 足りないテーブルがあれば作る。管理画面を開いたときに呼ぶ */
function ensure_schema(): void
{
    try {
        // 最後に足したテーブルまであれば、すべてそろっている。テーブルを足したらここも変える
        db_int('SELECT COUNT(*) FROM app_settings');
        if (db_int('SELECT COUNT(*) FROM settings') === 1) {
            return;
        }
    } catch (PDOException $e) {
        if (db_errno($e) !== 1146) {
            throw $e;
        }
    }
    $sql = preg_replace('/^--.*$/m', '', (string) file_get_contents(APP_DIR . '/sql/schema.sql'));
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            db()->exec($statement);
        }
    }
}
