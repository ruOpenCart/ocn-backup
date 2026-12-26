<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

final class Rehearsal {
    private static function check(bool $ok, string $reason = 'Invalid rehearsal release'): void {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }

    // upload/install/controller/install/step_3.php, OpenCart 4.1.0.4.
    // Neither config file from the archive is parsed or included.
    private static function templates(string $release, array $config): array {
        $web = "$release/web";
        $storage = "$release/storage";
        foreach ([$release, $web, "$web/admin", "$web/catalog", "$web/system", $storage] as $dir) {
            self::check(is_dir($dir) && realpath($dir) === $dir);
        }
        foreach (['host', 'user', 'password', 'database', 'prefix', 'url'] as $key) {
            self::check(isset($config[$key]) && is_string($config[$key]) && !str_contains($config[$key], "\0"));
        }
        $url = rtrim($config['url'], '/') . '/';
        $parts = parse_url($url);
        self::check(filter_var($url, FILTER_VALIDATE_URL) !== false && $parts
            && in_array($parts['scheme'], ['http', 'https'], true) && !empty($parts['host'])
            && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)));
        self::check(filter_var($config['port'] ?? null, FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]]) !== false);
        self::check($config['host'] !== '' && $config['user'] !== ''
            && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $config['database'])
            && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $config['prefix']));
        $files = [];
        foreach (['catalog', 'admin'] as $app) {
            $admin = $app === 'admin';
            $values = [
                'APPLICATION' => ucfirst($app),
                'HTTP_SERVER' => $url . ($admin ? 'admin/' : ''),
                'DIR_OPENCART' => "$web/",
                'DIR_APPLICATION' => "$web/$app/",
                'DIR_EXTENSION' => "$web/extension/",
                'DIR_IMAGE' => "$web/image/",
                'DIR_SYSTEM' => "$web/system/",
                'DIR_STORAGE' => "$storage/",
                'DIR_LANGUAGE' => "$web/$app/language/",
                'DIR_TEMPLATE' => "$web/$app/view/template/",
                'DIR_CONFIG' => "$web/system/config/",
                'DIR_CACHE' => "$storage/cache/",
                'DIR_DOWNLOAD' => "$storage/download/",
                'DIR_LOGS' => "$storage/logs/",
                'DIR_SESSION' => "$storage/session/",
                'DIR_UPLOAD' => "$storage/upload/",
                'DB_DRIVER' => 'mysqli',
                'DB_HOSTNAME' => $config['host'],
                'DB_USERNAME' => $config['user'],
                'DB_PASSWORD' => $config['password'],
                'DB_DATABASE' => $config['database'],
                'DB_PORT' => (string)$config['port'],
                'DB_PREFIX' => $config['prefix'],
                'DB_SSL_KEY' => '',
                'DB_SSL_CERT' => '',
                'DB_SSL_CA' => ''
            ];
            if ($admin) {
                $values['HTTP_CATALOG'] = $url;
                $values['DIR_CATALOG'] = "$web/catalog/";
                $values['OPENCART_SERVER'] = 'https://www.opencart.com/';
            }
            $text = "<?php\n";
            foreach ($values as $key => $value) {
                $text .= "define('$key', " . var_export($value, true) . ");\n";
            }
            $path = $admin ? "$web/admin/config.php" : "$web/config.php";
            self::check(!is_link($path) && (!file_exists($path) || is_file($path)));
            $files[$path] = $text;
        }
        return $files;
    }

    public static function configure(string $release, array $config): void {
        foreach (self::templates($release, $config) as $path => $text) {
            $temp = "$release/storage/.config-" . bin2hex(random_bytes(16));
            $handle = fopen($temp, 'xb');
            self::check($handle !== false);
            try {
                self::check(chmod($temp, 0600) && fwrite($handle, $text) === strlen($text) && fsync($handle));
                fclose($handle);
                self::check(rename($temp, $path));
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
        }
    }

    public static function smoke(string $release, array $config, bool $loginForm = false): void {
        $web = "$release/web";
        foreach (self::templates($release, $config) as $path => $text) {
            self::check(is_file($path) && file_get_contents($path) === $text);
        }
        foreach (["$web/index.php", "$web/admin/index.php", "$release/storage/vendor/autoload.php"] as $path) {
            self::check(realpath($path) === $path && is_file($path) && filesize($path) > 0);
        }
        self::run($web, ['-l', 'admin/index.php'], false);
        // An exit or redirect inside index.php never reaches the success signal on fd 3.
        $script = <<<'PHP'
$url = parse_url(getenv('REHEARSAL_URL'));
$secure = $url['scheme'] === 'https';
$script = rtrim($url['path'] ?? '', '/') . '/index.php';
$_SERVER = [
    'HTTP_HOST' => $url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''),
    'SERVER_NAME' => $url['host'], 'SERVER_PORT' => (string)($url['port'] ?? ($secure ? 443 : 80)),
    'HTTPS' => $secure ? 'on' : 'off', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'OCN Backup rehearsal',
    'REQUEST_METHOD' => 'GET', 'DOCUMENT_ROOT' => getcwd(), 'PHP_SELF' => $script,
    'SCRIPT_FILENAME' => getcwd() . '/index.php', 'SCRIPT_NAME' => $script,
    'REQUEST_URI' => rtrim($url['path'] ?? '', '/') . '/', 'QUERY_STRING' => '', 'REQUEST_TIME' => time()
];
ob_start();
require getcwd() . '/index.php';
$html = ob_get_clean();
if (defined('VERSION') && VERSION === '4.1.0.4' && in_array(http_response_code(), [false, 200], true)
    && is_string($html) && str_contains($html, '</html>')
    && (defined('OCN_CHECK_LOGIN')
        ? str_contains($html, 'name="username"') && str_contains($html, 'name="password"')
        : preg_match('~<div\s+id="(?:common-home|product-product)"~', $html))) {
    file_put_contents('php://fd/3', 'OK');
}
PHP;
        self::run($web, ['-r', $script], true, $config['url']);
        if ($loginForm) {
            $admin = "define('OCN_CHECK_LOGIN', true);\n".$script;
            self::run("$web/admin", ['-r', $admin], true, $config['url'].'admin/');
        }
    }

    private static function run(string $web, array $args, bool $catalog, string $url = ''): void {
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
        $command = [$php, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'display_errors=0',
            '-d', 'log_errors=0', '-d', 'allow_url_fopen=0', '-d', 'opcache.enable_cli=0', ...$args];
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'w']
        ], $pipes, $web, ['REHEARSAL_URL' => $url]);
        self::check(is_resource($process), 'Cannot start rehearsal');
        try {
            stream_set_blocking($pipes[3], false);
            $deadline = hrtime(true) + 30000000000;
            while (($status = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('Rehearsal timed out');
                }
                usleep(20000);
            }
            self::check($status['exitcode'] === 0 && (!$catalog || stream_get_contents($pipes[3], 3) === 'OK'),
                $catalog ? 'Catalog rehearsal failed' : 'Admin syntax check failed');
        } finally {
            fclose($pipes[3]);
            proc_close($process);
        }
    }
}
