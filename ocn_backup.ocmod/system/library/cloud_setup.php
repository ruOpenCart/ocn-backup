<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

require_once __DIR__ . '/cloud_oauth.php';

/** Provision or replace a grant. Cloud archive transfers and token refresh remain CLI-only. */
final class CloudSetup {
    private const YANDEX = 'https://oauth.yandex.ru/verification_code';
    private const ENDPOINTS = [
        'yandex' => 'https://oauth.yandex.ru/token',
        'google' => 'https://oauth2.googleapis.com/token',
        'dropbox' => 'https://api.dropboxapi.com/oauth2/token'
    ];

    private CloudOAuth $oauth;
    private string $path;

    private static function check(bool $ok): void {
        if (!$ok) throw new RuntimeException('cloud_setup');
    }

    public static function available(array $server, string $admin): bool {
        if (getenv('OCN_CLOUD_SETUP') !== '1' || getenv('OCN_CLOUD_MODE') === 'mock'
            || !extension_loaded('curl') || DIRECTORY_SEPARATOR !== '/') return false;
        $local = ['localhost', '127.0.0.1', '[::1]'];
        $host = strtolower((string)parse_url($admin, PHP_URL_HOST));
        $secure = in_array(strtolower((string)($server['HTTPS'] ?? '')), ['on','1'], true)
            && parse_url($admin, PHP_URL_SCHEME) === 'https';
        if (!$secure && !(in_array($host, $local, true)
            && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/iD', $server['HTTP_HOST'] ?? '')
            && parse_url($admin, PHP_URL_SCHEME) === 'http')) return false;
        $dir = getenv('OCN_CLOUD_DIR');
        if (!$dir || realpath($dir) !== $dir || !is_dir($dir) || !is_writable($dir)
            || (fileperms($dir) & 0777) !== 0700) return false;
        foreach ([DIR_OPENCART, DIR_STORAGE, $server['DOCUMENT_ROOT'] ?? '', getenv('OCN_BACKUP_DIR'),
            getenv('OCN_RESTORE_DIR'), getenv('OCN_PROBE_DIR'), getenv('OCN_RECOVERY_KIT')] as $path) {
            if (!$path) continue;
            $root = realpath($path);
            if (!$root || str_starts_with($dir . '/', rtrim($root, '/') . '/')
                || str_starts_with($root . '/', $dir . '/')) return false;
        }
        return true;
    }

    public function __construct(private string $provider) {
        self::check(isset(self::ENDPOINTS[$provider]));
        $dir = getenv('OCN_CLOUD_DIR');
        $this->path = "$dir/$provider.json";
        $this->oauth = new CloudOAuth($provider, $dir, $this->exchangeToken(...));
    }

    // CloudHttp intentionally permits only CLI. Never accept a URL from the browser here.
    private function exchangeToken(string $url, array $headers, array $form): array {
        self::check($url === self::ENDPOINTS[$this->provider] && !$headers
            && $form['grant_type'] === 'authorization_code' && !empty($form['code_verifier']));
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => http_build_query($form, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) return 0;
                $body .= $chunk;
                return strlen($chunk);
            }
        ]);
        self::check(curl_exec($curl) === true && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200);
        return json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    }

    public function status(): array {
        return ['connected' => $this->oauth->connected(), 'configured' => is_file($this->path)];
    }

    private function redirect(string $uri): string {
        if ($this->provider === 'yandex') {
            self::check($uri === '' || $uri === self::YANDEX);
            return self::YANDEX;
        }
        self::check(strlen($uri) < 256 && preg_match(
            '~^http://(?:127\.0\.0\.1|localhost):([1-9][0-9]{0,4})(?:/[a-zA-Z0-9_-]+)*/?$~D',
            $uri, $match) && (int)$match[1] >= 1024 && (int)$match[1] <= 65535);
        return $uri;
    }

    private function provision(array $post): void {
        $id = $post['client_id'] ?? '';
        $secret = $post['client_secret'] ?? '';
        $pattern = match ($this->provider) {
            'yandex' => '/^[a-f0-9]{32}$/D',
            'google' => '/^[a-zA-Z0-9_-]{5,180}\.apps\.googleusercontent\.com$/D',
            'dropbox' => '/^[a-zA-Z0-9_-]{6,128}$/D'
        };
        self::check(preg_match($pattern, $id) === 1);
        $config = ['client_id' => $id, 'redirect_uri' => $this->redirect($post['redirect_uri'] ?? '')];
        if ($this->provider !== 'dropbox') {
            self::check(preg_match('/^[a-zA-Z0-9_-]{16,256}$/D', $secret) === 1);
            $config['client_secret'] = $secret;
        }
        $json = json_encode($config, JSON_THROW_ON_ERROR);
        // Publish only a complete file. The provider lock is shared with CloudOAuth and CLI.
        $lock = ControlFile::open(substr($this->path, 0, -5) . '.lock', 'c', 'cloud_setup');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB));
            clearstatcache();
            self::check(!file_exists($this->path) && !is_link($this->path));
            $tmp = $this->path . '.' . bin2hex(random_bytes(16));
            $file = fopen($tmp, 'xb');
            try {
                self::check(chmod($tmp, 0600) && fwrite($file, $json) === strlen($json)
                    && fsync($file) && link($tmp, $this->path));
            } finally {
                fclose($file);
                unlink($tmp);
            }
        } finally {
            fclose($lock);
        }
    }

    public function authorize(array $post, array &$pending): array {
        $reconnect = ($post['reconnect'] ?? '') === '1';
        self::check($this->oauth->connected() === $reconnect);
        if (!is_file($this->path)) {
            self::check(!$reconnect);
            $this->provision($post);
        } else {
            self::check(empty($post['client_id']) && empty($post['client_secret']) && empty($post['redirect_uri']));
        }
        $url = $this->oauth->authorize($reconnect);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $pending[$this->provider] = ['state' => $query['state'], 'uri' => $this->redirect($query['redirect_uri']),
            'reconnect' => $reconnect];
        return ['url' => $url];
    }

    public function exchange(string $code, array &$pending): array {
        $session = $pending[$this->provider] ?? null;
        unset($pending[$this->provider]);
        $reconnect = $session['reconnect'] ?? false;
        self::check($session && $this->oauth->connected() === $reconnect && strlen($code) <= 8192);
        if ($this->provider === 'yandex') {
            self::check(preg_match('/^[a-zA-Z0-9_-]{4,256}$/D', $code) === 1);
        } else {
            [$uri, $query] = explode('?', html_entity_decode($code, ENT_QUOTES, 'UTF-8'), 2) + [1 => ''];
            self::check($uri === $session['uri'] && !str_contains($query, '#'));
            $params = [];
            foreach (explode('&', $query) as $pair) {
                [$name, $value] = explode('=', $pair, 2) + [1 => ''];
                $name = urldecode($name);
                self::check($name !== '' && !isset($params[$name]) && !str_contains($name, '['));
                $params[$name] = urldecode($value);
            }
            self::check(hash_equals($session['state'], $params['state'] ?? '') && !isset($params['error']));
            $code = $params['code'] ?? '';
        }
        self::check(preg_match('/^[!-~]+$/D', $code) === 1);
        $this->oauth->exchange($code, $session['state'], $reconnect);
        return ['connected' => true, 'reconnected' => $reconnect];
    }
}
