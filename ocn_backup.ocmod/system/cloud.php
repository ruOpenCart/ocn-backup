<?php
declare(strict_types=1);

use OcnBackup\{Cloud, CloudHttp, CloudOAuth, CloudStore, Runtime, Notice};

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_error_handler(static function (): never {
    throw new RuntimeException('io');
});

function privateDirectory(string $path, array $outside): string {
    if (!$path || realpath($path) !== $path || !is_dir($path) || (fileperms($path) & 0777) !== 0700) {
        throw new RuntimeException('path');
    }
    foreach ($outside as $root) {
        if (!$root || str_starts_with($path . '/', rtrim($root, '/') . '/') || str_starts_with($root . '/', $path . '/')) {
            throw new RuntimeException('path');
        }
    }
    return $path;
}

function readKey(string $path): string {
    if (!is_file($path) || realpath($path) !== $path || (fileperms($path) & 0777) !== 0600 || filesize($path) !== 32) {
        throw new RuntimeException('key');
    }
    return file_get_contents($path);
}

function writeKey(string $path, string $key): void {
    $file = fopen($path, 'xb');
    try {
        if (fwrite($file, $key) !== 32 || !fsync($file)) {
            throw new RuntimeException('key');
        }
    } finally {
        fclose($file);
    }
}

try {
    if (($argv[1] ?? '') === 'worker') {
        require __DIR__ . '/library/cloud_worker.php';
        exit;
    }
    require_once __DIR__ . '/library/cloud.php';
    require_once __DIR__ . '/library/runtime.php';
    require_once __DIR__ . '/library/notice.php';
    $root = (string)(getenv('OCN_WEBROOT') ?: dirname(__DIR__, 3));
    if (!$root || realpath($root) !== $root || !is_dir($root)) {
        throw new RuntimeException('root');
    }
    $outside = [$root, (string)getenv('OCN_BACKUP_DIR'), (string)(getenv('OCN_STORAGE') ?: "$root/system/storage")];
    if (getenv('OCN_RESTORE_DIR')) {
        $outside[] = getenv('OCN_RESTORE_DIR');
    }
    $dir = privateDirectory((string)getenv('OCN_CLOUD_DIR'), $outside);
    $action = $argv[1] ?? '';
    $provider = $argv[2] ?? '';
    if ($action === 'rehearse') {
        fwrite(STDERR, Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
        if (($argv[4] ?? '') !== '--tested' || !getenv('OCN_RESTORE_DIR') || !getenv('OCN_URL')) {
            throw new RuntimeException('confirmation');
        }
        require_once __DIR__ . '/library/rehearsal.php';
        $target = [
            'host' => (string)getenv('OCN_DB_HOST'), 'port' => (int)(getenv('OCN_DB_PORT') ?: 3306),
            'user' => (string)getenv('OCN_DB_USER'), 'password' => (string)getenv('OCN_DB_PASSWORD'),
            'database' => (string)getenv('OCN_DB_DATABASE'), 'prefix' => (string)getenv('OCN_PREFIX'),
            'url' => (string)getenv('OCN_URL')
        ];
        $engine = Runtime::open($root, $target['host'], $target['port'], $target['user'], $target['password'],
            $target['database'], $target['prefix']);
        $id = $argv[2];
        $verified = $engine->verifyUpdate($id, $argv[3]);
        if ($verified['profile'] !== 'full' || $verified['opencart'] !== '4.1.0.4') {
            throw new RuntimeException('profile');
        }
        $result = $engine->restore($id, $argv[3]);
        $release = getenv('OCN_RESTORE_DIR');
        \OcnBackup\Rehearsal::configure($release, $target);
        \OcnBackup\Rehearsal::smoke($release, $target);
        echo json_encode(['tables' => count($result['tables']), 'files' => $result['files'], 'catalog' => true]), PHP_EOL;
        exit;
    }
    if ($action === 'keygen' || $action === 'restore-key') {
        $kit = privateDirectory((string)getenv('OCN_RECOVERY_KIT'), [...$outside, $dir]);
        if ($action === 'keygen') {
            if (file_exists("$dir/cloud.key")) {
                throw new RuntimeException('key');
            }
            writeKey("$kit/cloud.key", sodium_crypto_secretstream_xchacha20poly1305_keygen());
        }
        writeKey("$dir/cloud.key", readKey("$kit/cloud.key"));
        exit("OK\n");
    }
    if (getenv('OCN_CLOUD_MODE') !== 'live' || !in_array($provider, Cloud::PROVIDERS, true)) {
        throw new RuntimeException('offline');
    }
    require_once __DIR__ . '/library/cloud_store.php';
    require_once __DIR__ . '/library/cloud_http.php';
    require_once __DIR__ . '/library/cloud_oauth.php';
    $authDir = getenv('OCN_CLOUD_AUTH_DIR') ?: $dir;
    $oauth = new CloudOAuth($provider, privateDirectory($authDir, $outside), CloudHttp::oauth(...));
    if ($action === 'authorize') {
        exit($oauth->authorize() . PHP_EOL);
    }
    if ($action === 'exchange') {
        $oauth->exchange(trim(fgets(STDIN, 8192)), trim(fgets(STDIN, 8192)));
        exit("OK\n");
    }
    if ($action === 'revoke') {
        $oauth->revoke();
        Cloud::revoked($provider);
        exit("OK\n");
    }
    if (!$oauth->connected()) {
        throw new RuntimeException('revoked');
    }
    if ($action === 'delete') {
        fwrite(STDERR, Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
        if (($argv[5] ?? '') !== '--tested-delete') {
            throw new RuntimeException('confirmation');
        }
    }
    if (getenv('OCN_DB_DATABASE')) {
        $engine = Runtime::open($root, (string)getenv('OCN_DB_HOST'), (int)(getenv('OCN_DB_PORT') ?: 3306),
            (string)getenv('OCN_DB_USER'), (string)getenv('OCN_DB_PASSWORD'), getenv('OCN_DB_DATABASE'), (string)getenv('OCN_PREFIX'));
    } else {
        require $root . '/config.php';
        $engine = Runtime::open($root, DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
    }
    $store = new CloudStore($provider, $oauth->token(...), CloudHttp::send(...));
    $cloud = new Cloud($provider, $engine, $store, readKey("$dir/cloud.key"));
    $data = $cloud->run($action, $argv[3] ?? '', $argv[4] ?? '', ($argv[5] ?? '') === '--tested-delete');
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    $code = $e->getMessage();
    fwrite(STDERR, 'OCN Backup: ' . (in_array($code, ['paused','quota','revoked','offline','key','oauth','confirmation','path'], true) ? $code : 'error') . PHP_EOL);
    exit(1);
}
