<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/notify.php';
umask(0077);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
set_error_handler(static function (int $level): bool {
    if (!(error_reporting() & $level)) return true;
    throw new RuntimeException('notify');
});

try {
    $queue = new \OcnBackup\Notify();
    $result = match ($argv[1] ?? '') {
        'test' => ['queued'=>$queue->enqueue('test', 'test', '', $argv[2] ?? '')],
        'status' => $queue->status(),
        'worker' => $queue->worker(),
        default => throw new InvalidArgumentException()
    };
    echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "OCN Backup: notify status | test email | test telegram | worker. Check settings and permissions.\n");
    exit(1);
}
