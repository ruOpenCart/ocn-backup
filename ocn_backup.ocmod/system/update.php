<?php
declare(strict_types=1);

use OcnBackup\Runtime;
use OcnBackup\UpdatePoint;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_error_handler(static function (): never {
    throw new RuntimeException('IO');
});

try {
    require_once __DIR__ . '/library/runtime.php';
    require_once __DIR__ . '/library/update_point.php';
    $action = $argv[1] ?? '';
    $worker = $action === 'worker' && count($argv) === 2;
    if (!$worker && (!in_array($action, ['prepare', 'check'], true) || count($argv) !== 3)) {
        throw new RuntimeException('Input');
    }
    $engine = Runtime::open((string)getenv('OCN_WEBROOT'), (string)getenv('OCN_DB_HOST'),
        (int)(getenv('OCN_DB_PORT') ?: 3306), (string)getenv('OCN_DB_USER'),
        (string)getenv('OCN_DB_PASSWORD'), (string)getenv('OCN_DB_DATABASE'), (string)getenv('OCN_PREFIX'));
    if ($worker) {
        $result = UpdatePoint::worker($engine);
        echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
        exit($result['state'] === 'failed' ? 1 : 0);
    }
    $point = new UpdatePoint($engine, $argv[2]);
    $result = $action === 'prepare' ? $point->prepare() :
        $point->check(json_decode(stream_get_contents(STDIN, 4097), true, 8, JSON_THROW_ON_ERROR));
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "OCN Backup: update point unavailable\n");
    exit(1);
}
