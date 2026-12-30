<?php
declare(strict_types=1);

use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Keep the public CLI surface compatible with the 1.1.0 installer allowlist.
if (in_array($argv[1] ?? '', ['transfer','vault','notify'], true)) {
    array_shift($argv);
    $argc = count($argv);
    umask(0077);
    ini_set('display_errors','0');
    ini_set('zend.exception_ignore_args','1');
    require __DIR__ . '/library/cli/' . $argv[0] . '.php';
    exit;
}

require __DIR__ . '/library/kit/package.php';
$version = Package::current()->version();
if (($argv[1] ?? '') === 'version') {
    echo $version, PHP_EOL;
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_error_handler(static function (): never {
    throw new RuntimeException('I/O failure');
});

try {
    require __DIR__ . '/library/runtime.php';
    $action = $argv[1] ?? '';
    if ($action === 'restore') {
        require_once __DIR__ . '/library/notice.php';
        fwrite(STDERR, \OcnBackup\Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
    }
    $schema = $argv[2] ?? '';
    $prefix = $action === 'restore' ? 'oc_' : ($argv[3] ?? '');
    if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $schema)) {
        throw new InvalidArgumentException();
    }
    $engine = \OcnBackup\Runtime::open((string)getenv('OCN_WEBROOT'), (string)getenv('OCN_DB_HOST'),
        (int)(getenv('OCN_DB_PORT') ?: 3306), (string)getenv('OCN_DB_USER'), (string)getenv('OCN_DB_PASSWORD'), $schema, $prefix);
    $options = json_decode(getenv('OCN_OPTIONS') ?: '{}', true, 32, JSON_THROW_ON_ERROR);
    require_once __DIR__.'/library/monitor.php';
    require_once __DIR__.'/library/operations.php';
    require_once __DIR__.'/library/destinations.php';
    $result = match ($action) {
        'audit' => (new \OcnBackup\Operations($engine))->audit($argv[4] ?? '', ($argv[5] ?? '') === 'queue'),
        'push','pull' => (new \OcnBackup\Operations($engine))->move($action,$argv[4],$argv[5],
            ($argv[6] ?? '') === 'TESTED_BACKED_UP_OFFLINE'),
        'service' => ($argv[4]??'')==='--tested' ? \OcnBackup\Destinations::service($engine) : throw new InvalidArgumentException(),
        'health' => $engine->health(),
        'monitor' => \OcnBackup\Monitor::report($engine->overview()),
        'chain' => $engine->chain($argv[4]),
        'preview' => $engine->preview($argv[4] ?? 'database', array_slice($argv, 5), $options),
        'start', 'create' => $engine->start($argv[4] ?? 'database', array_slice($argv, 5), $options),
        'enqueue' => $engine->enqueue($argv[4] ?? 'full'),
        'worker' => $engine->worker($argv[4] ?? null),
        'progress' => $engine->progress(),
        'step' => $engine->step($argv[4], (int)$argv[5]),
        'status' => $engine->overview(),
        'compare' => $engine->compare($argv[4], $argv[5], $argv[6], $argv[7]),
        'verify-update' => $engine->verifyUpdate($argv[4], $argv[5]),
        'restore' => $engine->restore($argv[3], $argv[4]),
        default => throw new InvalidArgumentException()
    };
    if ($action === 'create') {
        while (!in_array($result['state'], ['done', 'failed'], true)) {
            $result = $engine->step($result['id'], $result['cursor']);
        }
    }
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    if (($result['state'] ?? '') === 'failed') {
        exit(1);
    }
} catch (Throwable $e) {
    if ($e->getMessage() === 'busy') {
        fwrite(STDERR, "Backup busy\n");
        exit(75);
    }
    fwrite(STDERR, 'Backup failed: ' . get_class($e) . ' #' . $e->getCode() . ' line ' . $e->getLine() . PHP_EOL);
    exit(1);
}
