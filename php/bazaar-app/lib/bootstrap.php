<?php
declare(strict_types=1);

/**
 * 公開フォルダの各 PHP から最初に読み込む。設定の読み込みと共通ライブラリの読み込みを行う。
 */

const APP_DIR = __DIR__ . '/..';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (is_dir(APP_DIR . '/logs') || @mkdir(APP_DIR . '/logs', 0700)) {
    ini_set('error_log', APP_DIR . '/logs/php-error.log');
}
date_default_timezone_set('Asia/Tokyo');

/** config.php の値。テストでは環境変数 BAZAAR_CONFIG で別の設定ファイルを指定できる */
function config(string $name): mixed
{
    static $config = null;
    if ($config === null) {
        $path = getenv('BAZAAR_CONFIG') ?: APP_DIR . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException("config not found: $path");
        }
        $config = require $path;
    }
    return $config[$name] ?? null;
}

require_once __DIR__ . '/cmac.php';
require_once __DIR__ . '/csv.php';
require_once __DIR__ . '/vote.php';
require_once __DIR__ . '/tap.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ballot.php';
require_once __DIR__ . '/queries.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/qr.php';
require_once __DIR__ . '/manage.php';
require_once __DIR__ . '/tagwriter.php';
require_once __DIR__ . '/export.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/view.php';
