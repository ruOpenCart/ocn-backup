<?php
declare(strict_types=1);

use OcnBackup\{Cloud, CloudHttp, CloudOAuth, CloudQueue, CloudStore, Engine, Runtime};

// Included only by "php system/cloud.php worker". Never accept an action or path from HTTP.
if (PHP_SAPI !== 'cli' || !function_exists('privateDirectory') || !function_exists('readKey')) {
    http_response_code(404);
    exit(1);
}
require_once __DIR__ . '/cloud_queue.php';
require_once __DIR__ . '/cloud_store.php';
require_once __DIR__ . '/cloud_http.php';
require_once __DIR__ . '/cloud_oauth.php';
require_once __DIR__ . '/runtime.php';

$root = (string)(getenv('OCN_WEBROOT') ?: dirname(__DIR__, 4));
if (getenv('OCN_CLOUD_MODE') !== 'live' || !is_dir($root) || realpath($root) !== $root) {
    throw new RuntimeException('offline');
}
if (getenv('OCN_DB_DATABASE')) {
    define('DB_DATABASE', getenv('OCN_DB_DATABASE'));
    define('DB_USERNAME', (string)getenv('OCN_DB_USER'));
    define('DB_HOSTNAME', (string)getenv('OCN_DB_HOST'));
    define('DB_PORT', (int)(getenv('OCN_DB_PORT') ?: 3306));
    $open = static fn(): Engine => Runtime::open($root, (string)getenv('OCN_DB_HOST'),
        (int)(getenv('OCN_DB_PORT') ?: 3306), (string)getenv('OCN_DB_USER'),
        (string)getenv('OCN_DB_PASSWORD'), getenv('OCN_DB_DATABASE'), (string)getenv('OCN_PREFIX'));
} else {
    require $root . '/config.php';
    $open = static fn(): Engine => Runtime::open($root, DB_HOSTNAME, (int)DB_PORT,
        DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
}
$outside = [$root, (string)getenv('OCN_BACKUP_DIR'),
    rtrim(defined('DIR_STORAGE') ? DIR_STORAGE : (getenv('OCN_STORAGE') ?: "$root/system/storage"), '/')];
if (getenv('OCN_RESTORE_DIR')) $outside[] = getenv('OCN_RESTORE_DIR');
$connection = static function (string $provider) use ($outside): ?array {
    $dir = privateDirectory((string)getenv('OCN_CLOUD_DIR'), $outside);
    $auth = privateDirectory(getenv('OCN_CLOUD_AUTH_DIR') ?: $dir, $outside);
    $oauth = new CloudOAuth($provider, $auth, CloudHttp::oauth(...));
    if (!$oauth->connected()) return null;
    return [$oauth->generation(), new CloudStore($provider, $oauth->token(...), CloudHttp::send(...)),
        readKey("$dir/cloud.key"), $oauth->needsReconnect(...)];
};
$queue = new CloudQueue($open());
$result = [];
foreach (Cloud::PROVIDERS as $provider) {
    try {
        $result[$provider] = $queue->process($provider, $connection, $open);
    } catch (Throwable $error) {
        $result[$provider] = $error->getMessage() === 'busy' ? 'busy' : 'error';
    }
}
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
exit(in_array('error', $result, true) ? 1 : 0);
