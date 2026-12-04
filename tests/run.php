<?php

declare(strict_types=1);

/*
 * Minimal test runner, no dependencies.
 *   php tests/run.php [filter]     (or: php erp test [filter])
 * Runs every tests/*Test.php on a throwaway SQLite database migrated from scratch.
 * The filter matches "ClassName::method" (substring, case-insensitive).
 */

if (!extension_loaded('pdo_sqlite')) {
    // Many Windows PHP builds ship pdo_sqlite disabled: re-run with it.
    $cmd = escapeshellarg(PHP_BINARY) . ' -d extension=pdo_sqlite ' . escapeshellarg(__FILE__);
    foreach (array_slice($argv, 1) as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    passthru($cmd, $code);
    exit($code);
}

$dbFile = tempnam(sys_get_temp_dir(), 'erp-test-');
// Real environment variables win over .env, so the suite never touches the configured database.
foreach ([
    'APP_ENV' => 'testing',
    'APP_DEBUG' => '1',
    'APP_URL' => 'https://erp.test',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'TRUST_PROXY' => '0',
    'DB_DRIVER' => 'sqlite',
    'DB_PATH' => $dbFile,
    'MODULES_DISABLED' => '',
] as $name => $value) {
    putenv("$name=$value");
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/src/bootstrap.php';
require __DIR__ . '/TestCase.php';

$app = App\Core\App::boot();
(new App\Core\Migrator($app->db))->migrate();

$filter = strtolower($argv[1] ?? '');
$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);
$passed = 0;
$failures = [];

foreach ($files as $file) {
    require_once $file;
    $class = 'Tests\\' . basename($file, '.php');
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }
        $name = basename($file, '.php') . '::' . $method;
        if ($filter !== '' && !str_contains(strtolower($name), $filter)) {
            continue;
        }
        $test = new $class($app);
        try {
            $test->setUp();
            $test->$method();
            $passed++;
            echo '.';
        } catch (Throwable $e) {
            $failures[] = [$name, $e];
            echo 'F';
        }
    }
}

echo PHP_EOL . PHP_EOL;
foreach ($failures as [$name, $e]) {
    echo "FAIL $name" . PHP_EOL . '  ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
    echo '  at ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL . PHP_EOL;
}
echo sprintf('%d passed, %d failed', $passed, count($failures)) . PHP_EOL;

unset($app);
@unlink($dbFile);
exit($failures ? 1 : 0);
