<?php
declare(strict_types=1);

use OcnBackup\Recovery;
use OcnBackup\RecoveryView;

if (!in_array(PHP_SAPI, ['cli','cli-server'], true)) {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_error_handler(static function (int $code, string $message, string $file, int $line): never {
    throw new ErrorException('io', 0, $code, $file, $line);
});
define('OCN_RESCUE_LOCAL', true);
const ADDRESS = '127.0.0.1:8797';

function assist(string $vault, bool $rescue): void {
    // Transfer takes the regular console lock itself during each authenticated operation.
    if ($rescue) {
        $lock = \OcnBackup\ControlFile::open("$vault/.offline.lock", 'c');
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('busy');
    } else {
        $lock = Recovery::consoleLock($vault);
    }
    $key = bin2hex(random_bytes(24));
    $end = time() + 900;
    $dir = "$vault/.console-" . bin2hex(random_bytes(12));
    mkdir($dir, 0700);
    mkdir("$dir/empty", 0700);
    $permit = "$dir/lease";
    file_put_contents($permit, hash('sha256', $key));
    $child = null;
    try {
        $env = getenv();
        $env['OCN_CONSOLE_KIND'] = $rescue ? 'rescue' : 'recovery';
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $env['OCN_CONSOLE'] = $dir;
        $env['OCN_EXPIRES'] = (string)$end;
        $child = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=0',
            '-S', ADDRESS, '-t', "$dir/empty", __FILE__], [
                ['file','/dev/null','r'], ['file','/dev/null','w'], ['file','/dev/null','w']
            ], $pipes, $dir, $env);
        usleep(300000);
        if (!is_resource($child) || !proc_get_status($child)['running']) {
            throw new RuntimeException('console');
        }
        echo $key, PHP_EOL;
        flush();
        while (time() < $end && !is_file("$dir/closed") && proc_get_status($child)['running']) {
            usleep(200000);
        }
    } finally {
        // Expiry stops admission. Never interrupt an already admitted restore.
        $drain = fopen($dir, 'rb');
        if (!flock($drain, LOCK_EX)) throw new RuntimeException('drain');
        if (is_resource($child)) {
            proc_terminate($child);
            proc_close($child);
        }
        foreach (scandir($dir) as $name) {
            if (in_array($name, ['lease','closed'], true) || preg_match('/^sess_[A-Za-z0-9,-]+$/D', $name)) {
                unlink("$dir/$name");
            }
        }
        rmdir("$dir/empty");
        rmdir($dir);
        fclose($drain);
    }
}

function consolePage(string $vault): void {
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    header('Referrer-Policy: same-origin');
    header('X-Content-Type-Options: nosniff');
    $dir = (string)getenv('OCN_CONSOLE');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true)
        || realpath($dir) !== $dir || !is_dir($dir) || dirname($dir) !== $vault
        || !preg_match('/^\.console-[0-9a-f]{24}$/D', basename($dir))) {
        http_response_code(404);
        return;
    }
    $admission = fopen($dir, 'rb');
    if (!flock($admission, LOCK_SH | LOCK_NB)) {
        http_response_code(404);
        return;
    }
    // The CLI server processes one request at a time. Keep the lock through session writes.
    register_shutdown_function(static function () use ($admission): void {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        fclose($admission);
    });
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['HTTP_HOST'] ?? '') !== ADDRESS
        || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/' || dirname($dir) !== $vault
        || time() >= (int)getenv('OCN_EXPIRES') || is_file("$dir/closed")) {
        http_response_code(404);
        return;
    }
    require_once __DIR__ . '/library/recovery_view.php';
    session_save_path($dir);
    session_name('ocn_recovery');
    session_set_cookie_params(['lifetime'=>0, 'path'=>'/', 'domain'=>'', 'httponly'=>true, 'samesite'=>'Strict']);
    session_start(['use_strict_mode'=>1, 'cookie_httponly'=>1, 'cookie_samesite'=>'Strict', 'use_only_cookies'=>1]);
    $lang = ($_POST['lang'] ?? $_GET['lang'] ?? 'ru') === 'en' ? 'en' : 'ru';
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    $action = 'status';
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])
            || ($_SERVER['HTTP_ORIGIN'] ?? 'http://' . ADDRESS) !== 'http://' . ADDRESS) {
            http_response_code(403);
            return;
        }
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $csrf = $_SESSION['csrf'] = bin2hex(random_bytes(24));
        if ($action === 'login' && empty($_SESSION['access'])) {
            $lease = "$dir/lease";
            if (is_file($lease) && is_string($_POST['key'] ?? null)
                && hash_equals(file_get_contents($lease), hash('sha256', $_POST['key'])) && unlink($lease)) {
                session_regenerate_id(true);
                $_SESSION['access'] = true;
                $action = 'status';
            } else {
                http_response_code(403);
                $error = 'access';
            }
        }
    }
    if (empty($_SESSION['access'])) {
        RecoveryView::render([], $csrf, $lang, $error);
        return;
    }
    if ($action === 'close') {
        session_destroy();
        touch("$dir/closed");
        http_response_code(200);
        echo $lang === 'ru' ? 'Сеанс завершён.' : 'Session closed.';
        return;
    }
    if (getenv('OCN_CONSOLE_KIND') === 'rescue') {
        define('OCN_OFFLINE_TARGET', true);
        require_once __DIR__.'/library/rescue_view.php';
        \OcnBackup\RescueView::render($action, $lang, $csrf);
        return;
    }
    if (!in_array($action, ['rehearse','activate','rollback','recover','status'], true)) {
        http_response_code(403);
        return;
    }
    $recovery = new Recovery();
    try {
        $state = $recovery->run($action, $_POST);
    } catch (Throwable $e) {
        $state = $recovery->run('status');
        $error = 'operation';
        http_response_code(409);
    }
    RecoveryView::render($state, $csrf, $lang, $error);
}

try {
    $vault = (string)getenv('OCN_BACKUP_DIR');
    if (!$vault || realpath($vault) !== $vault || !is_dir($vault) || (fileperms($vault) & 0077)) {
        throw new RuntimeException('vault');
    }
    if (PHP_SAPI === 'cli' && in_array($argv[1] ?? '', ['serve','rescue'], true)) {
        if (class_exists(\OcnBackup\Writers::class, false)) {
            throw new RuntimeException('disable-prepend');
        }
        require_once __DIR__ . '/library/recovery.php';
        if ($argv[1] === 'rescue' && (!preg_match('/^[a-f0-9]{32}$/D', (string)getenv('OCN_RESCUE_ID'))
            || !preg_match('/^[a-f0-9]{64}$/D', (string)getenv('OCN_RESCUE_SHA256')))) {
            throw new RuntimeException('receipt');
        }
        assist($vault, $argv[1] === 'rescue');
        exit;
    }
    if (PHP_SAPI !== 'cli-server' || getenv('OCN_CONSOLE_KIND') !== 'rescue') {
        require_once __DIR__ . '/guard.php';
    }
    require_once __DIR__ . '/library/recovery.php';
    if (PHP_SAPI === 'cli-server') {
        consolePage($vault);
    } else {
        $action = $argv[1] ?? 'status';
        $args = match ($action) {
            'init' => ['id' => $argv[2] ?? '', 'digest' => $argv[3] ?? ''],
            'activate' => ['confirm' => $argv[2] ?? '', 'accept' => ($argv[3] ?? '') === '--accept-loss' ? '1' : ''],
            'rollback' => ['accept' => ($argv[2] ?? '') === '--accept-loss' ? '1' : ''],
            default => []
        };
        if (in_array($action, ['activate','rollback'], true)) {
            $args['tested'] = in_array('--tested', $argv, true) ? '1' : '';
            require_once __DIR__ . '/library/notice.php';
            fwrite(STDERR, \OcnBackup\Notice::text(getenv('OCN_LANG') ?: 'ru') . PHP_EOL);
        }
        echo json_encode((new Recovery())->run($action, $args), JSON_THROW_ON_ERROR), PHP_EOL;
    }
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Recovery failed: ' . get_class($e) . ' #' . $e->getCode() . ' ' .
            basename($e->getFile()) . ':' . $e->getLine() . PHP_EOL);
    } else {
        http_response_code(409);
    }
    exit(1);
}
