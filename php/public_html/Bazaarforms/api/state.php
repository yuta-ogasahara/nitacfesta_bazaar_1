<?php
declare(strict_types=1);
require dirname(__DIR__) . '/_init.php';

/**
 * 投票画面のタブに戻ってきたとき、表示が古くなっていないか確かめるための軽い API。
 * 変わっていれば画面側が再読み込みする（変わっていなければ選択中の票数を残したままにする）
 */

allow_methods('GET');
$sessionId = current_session_id();

try {
    ['view' => $view, 'voting' => $voting] = load_home_data($sessionId, false);
} catch (Throwable $e) {
    log_error('state', $e);
    send_json(['error' => 'failed'], 503);
}

send_json([
    'balance' => $view['balance'],
    'closed' => $voting['closed'],
    'history' => count($view['history']),
]);
