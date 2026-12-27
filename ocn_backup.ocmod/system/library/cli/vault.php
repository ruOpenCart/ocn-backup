<?php
declare(strict_types=1);

use OcnBackup\{Notice, Vault};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
set_error_handler(static function (): never {
    throw new RuntimeException('io');
});
require_once dirname(__DIR__) . '/vault.php';
require_once dirname(__DIR__) . '/notice.php';

try {
    // Use only explicit operator-provided credentials. Never execute recovered
    // files (including the original config.php) to obtain database settings.
    define('DB_HOSTNAME', (string)getenv('OCN_DB_HOST'));
    define('DB_PORT', (int)(getenv('OCN_DB_PORT') ?: 3306));
    define('DB_USERNAME', (string)getenv('OCN_DB_USER'));
    define('DB_DATABASE', (string)getenv('OCN_DB_DATABASE'));
    $args = array_slice($argv, 1);
    $action = array_shift($args);
    $tested = end($args) === '--tested';
    if ($tested) array_pop($args);
    if (in_array($action, ['profiles','dispatch'], true)) {
        if ($args || !$tested) throw new RuntimeException('confirmation');
        require_once dirname(__DIR__) . '/destinations.php';
        fwrite(STDERR, Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
        $summary = \OcnBackup\Destinations::worker($action);
        echo json_encode($summary, JSON_THROW_ON_ERROR), PHP_EOL;
        exit($summary['errors'] ? 1 : 0);
    }
    $count = match ($action) {
        'keygen','restore-key'=>0,
        'check','list','probe','tick','status'=>1,
        'seal','verify','open'=>2,
        'upload','download','delete','verify-remote'=>3,
        default=>throw new RuntimeException('config')
    };
    if (count($args) !== $count) throw new RuntimeException('config');
    if (!in_array($action, ['verify','verify-remote','check','list','status'], true)) {
        fwrite(STDERR, Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
        if ($action === 'delete') {
            fwrite(STDERR, (str_starts_with(strtolower(getenv('OCN_LANG') ?: 'ru'), 'ru')
                ? 'Удаление уничтожит выбранную удалённую копию. Убедитесь, что есть независимая проверенная копия.'
                : 'Deletion destroys the selected remote backup. Make sure you have a verified independent copy.') . PHP_EOL);
        }
    }
    $provider = $count === 1 || $count === 3 ? array_shift($args) : '';
    $result = (new Vault(null))->run($action, $provider, $args[0] ?? '', $args[1] ?? '', $tested);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, json_encode(['state'=>'failed','reason'=>Vault::reason($error)]) . PHP_EOL);
    exit(1);
}
