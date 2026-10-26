<?php
declare(strict_types=1);

// 古い PHP では本体を読み込んだ時点で文法エラーになり、原因の分からない 500 エラーになるので先に確かめる
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'PHP 8.1 以上が必要です（現在 ' . PHP_VERSION . '）。XServer の「PHP Ver.切替」で変更してください。';
    exit;
}

// 公開フォルダ（この Bazaarforms/）の場所
const PUBLIC_DIR = __DIR__;

// プログラム本体と設定（bazaar-app/）の場所。Web から見えないよう public_html の外に置く:
//   nitacfesta.com/
//     public_html/Bazaarforms/   ← このファイル
//     bazaar-app/                ← ここ
require_once (getenv('BAZAAR_APP_DIR') ?: dirname(__DIR__, 2) . '/bazaar-app') . '/lib/bootstrap.php';
