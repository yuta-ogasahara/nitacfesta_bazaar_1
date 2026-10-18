<?php
declare(strict_types=1);

/**
 * 単体テスト（PHPUnit なしで動く小さなテストランナー）
 *   php xserver/tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false; // @ で抑えた警告
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

const APP_DIR = __DIR__ . '/../bazaar-app';
require_once APP_DIR . '/lib/cmac.php';
require_once APP_DIR . '/lib/csv.php';
require_once APP_DIR . '/lib/vote.php';
require_once APP_DIR . '/lib/tap.php';
require_once APP_DIR . '/lib/session.php';

$GLOBALS['tests'] = [];

function test(string $name, callable $fn): void
{
    $GLOBALS['tests'][] = [$name, $fn];
}

final class AssertionFailed extends Exception
{
}

function expect_same(mixed $expected, mixed $actual, string $label = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($label !== '' ? "$label: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function expect_true(bool $cond, string $label = ''): void
{
    expect_same(true, $cond, $label);
}

function expect_throws(callable $fn, string $label = ''): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }
    throw new AssertionFailed(($label !== '' ? "$label: " : '') . 'expected an exception');
}

foreach (glob(__DIR__ . '/*_test.php') as $file) {
    require $file;
}

$failed = 0;
foreach ($GLOBALS['tests'] as [$name, $fn]) {
    try {
        $fn();
        echo "  ✓ $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $name\n      " . $e->getMessage() . "\n";
    }
}
$count = count($GLOBALS['tests']);
echo "\n" . ($count - $failed) . " / $count passed\n";
exit($failed === 0 ? 0 : 1);
