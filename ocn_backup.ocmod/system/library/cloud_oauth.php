<?php
declare(strict_types=1);

namespace OcnBackup;

require_once __DIR__ . '/control_file.php';

use Closure;
use RuntimeException;
use Throwable;

/** A private directory per installation, separate from both the site and snapshots. */
final class CloudOAuth {
    private const PROVIDERS = [
        'google' => [
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'revoke' => 'https://oauth2.googleapis.com/revoke',
            'scope' => 'https://www.googleapis.com/auth/drive.appdata'
        ],
        'dropbox' => [
            'authorize' => 'https://www.dropbox.com/oauth2/authorize',
            'token' => 'https://api.dropboxapi.com/oauth2/token',
            'revoke' => 'https://api.dropboxapi.com/2/auth/token/revoke',
            'scope' => 'files.content.read files.content.write files.metadata.read'
        ],
        'yandex' => [
            'authorize' => 'https://oauth.yandex.ru/authorize',
            'token' => 'https://oauth.yandex.ru/token',
            'revoke' => 'https://oauth.yandex.ru/revoke_token',
            'scope' => 'cloud_api:disk.app_folder'
        ]
    ];

    private string $base;
    private array $endpoints;
    private ?string $generation = null;

    public function __construct(private string $provider, string $directory, private Closure $post) {
        self::check(isset(self::PROVIDERS[$provider]) && DIRECTORY_SEPARATOR === '/'
            && is_dir($directory) && realpath($directory) === $directory && (fileperms($directory) & 0777) === 0700);
        foreach ([defined('DIR_OPENCART') ? DIR_OPENCART : '', getenv('OCN_WEBROOT'), getenv('OCN_BACKUP_DIR'),
            defined('DIR_STORAGE') ? DIR_STORAGE : '', getenv('OCN_STORAGE')] as $root) {
            if ($root && realpath($root)) {
                self::check(!str_starts_with($directory . '/', rtrim(realpath($root), '/') . '/'));
            }
        }
        $this->base = "$directory/$provider";
        $this->endpoints = self::PROVIDERS[$provider];
    }

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('oauth');
        }
    }

    private function locked(Closure $action): mixed {
        $path = $this->base . '.lock';
        $lock = ControlFile::open($path, 'c', 'oauth');
        try {
            self::check(flock($lock, LOCK_EX));
            clearstatcache(true);
            return $action();
        } finally {
            fclose($lock);
        }
    }

    private function read(string $suffix): array {
        $path = $this->base . $suffix;
        self::check(!is_link($path));
        if (!file_exists($path)) {
            return [];
        }
        self::check(is_file($path) && realpath($path) === $path && (fileperms($path) & 0177) === 0
            && stat($path)['nlink'] === 1 && filesize($path) <= 65536);
        $data = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        self::check(is_array($data) && count($data) > 0);
        return $data;
    }

    private function write(array $data): void {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        self::check(strlen($json) <= 65536);
        $path = $this->base . '.oauth.json';
        $tmp = $path . '.' . bin2hex(random_bytes(12));
        $stream = fopen($tmp, 'xb');
        self::check((bool)$stream);
        try {
            self::check(chmod($tmp, 0600) && fwrite($stream, $json) === strlen($json)
                && fsync($stream) && rename($tmp, $path));
        } finally {
            fclose($stream);
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function config(): array {
        $config = $this->read('.json');
        foreach (['client_id', 'redirect_uri', ...($this->provider === 'dropbox' ? [] : ['client_secret'])] as $name) {
            self::check(is_string($config[$name] ?? null) && $config[$name] !== '' && !preg_match('/[\x00-\x20]/', $config[$name]));
        }
        $uri = parse_url($config['redirect_uri']);
        self::check(filter_var($config['redirect_uri'], FILTER_VALIDATE_URL) && isset($uri['host'], $uri['scheme'])
            && !array_intersect(['user', 'pass', 'fragment'], array_keys($uri))
            && ($uri['scheme'] === 'https' || ($uri['scheme'] === 'http'
                && in_array($uri['host'], ['127.0.0.1', '[::1]', 'localhost'], true))));
        return $config;
    }

    private function request(string $endpoint, array $form, array $headers = []): array {
        try {
            $result = ($this->post)($this->endpoints[$endpoint], $headers, $form);
        } catch (Throwable $e) {
            // Only an explicit transient status survives the transport boundary.
            throw new RuntimeException($e->getMessage() === 'paused' ? 'paused' : 'oauth');
        }
        if (in_array($result['error'] ?? null, ['temporarily_unavailable','server_error'], true)) {
            throw new RuntimeException('paused');
        }
        if (($form['grant_type'] ?? '') === 'refresh_token' && ($result['error'] ?? '') === 'invalid_grant') {
            throw new RuntimeException('revoked');
        }
        self::check(is_array($result) && !isset($result['error']));
        return $result;
    }

    public function authorize(bool $reconnect = false): string {
        return $this->locked(function () use ($reconnect) {
            $config = $this->config();
            $current = $this->read('.oauth.json');
            self::check(isset($current['access_token']) === $reconnect
                && isset($current['refresh_token']) === $reconnect);
            if ($reconnect) $this->bind($current);
            $state = bin2hex(random_bytes(32));
            $verifier = bin2hex(random_bytes(32));
            $session = [
                'client_id' => $config['client_id'], 'redirect_uri' => $config['redirect_uri'],
                'state_hash' => hash('sha256', $state), 'verifier' => $verifier, 'deadline' => time() + 600,
                'device_id' => $reconnect ? bin2hex(random_bytes(16)) : ($current['device_id'] ?? bin2hex(random_bytes(16)))
            ];
            $query = [
                'client_id' => $config['client_id'], 'redirect_uri' => $config['redirect_uri'],
                'response_type' => 'code', 'scope' => $this->endpoints['scope'], 'state' => $state,
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256'
            ] + match ($this->provider) {
                'google' => ['access_type' => 'offline', 'prompt' => 'consent'],
                'dropbox' => ['token_access_type' => 'offline'],
                'yandex' => ['device_id' => $session['device_id'], 'device_name' => 'OCN Backup']
            };
            // Keep the current grant available, including to a CLI worker refreshing it.
            if ($reconnect) $current['pending'] = $session;
            $this->write($reconnect ? $current : $session);
            return $this->endpoints['authorize'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        });
    }

    private function grant(array $session, array $form): array {
        $config = $this->config();
        self::check($session['client_id'] === $config['client_id'] && $session['redirect_uri'] === $config['redirect_uri']);
        $form['client_id'] = $config['client_id'];
        if ($this->provider !== 'dropbox') {
            $form['client_secret'] = $config['client_secret'];
        }
        $start = time();
        $response = $this->request('token', $form);
        if (isset($response['scope'])) {
            $expected = explode(' ', $this->endpoints['scope']);
            $scopes = preg_split('/\s+/', trim($response['scope']));
            self::check(!array_diff($expected, $scopes) && !array_diff($scopes, $expected));
        }
        $refresh = $response['refresh_token'] ?? $session['refresh_token'] ?? null;
        $access = $response['access_token'] ?? null;
        $ttl = filter_var($response['expires_in'] ?? null, FILTER_VALIDATE_INT);
        self::check(is_string($access) && preg_match('/^[!-~]+$/D', $access)
            && is_string($refresh) && $refresh !== '' && $ttl > 0 && $ttl <= 2147483647);
        $session['access_token'] = $access;
        $session['refresh_token'] = $refresh;
        // Yandex refresh tokens expire with the access token. Renew ahead of expiry on regular runs.
        $margin = $this->provider === 'yandex' ? min(7 * 86400, intdiv($ttl, 2)) : 60;
        $session['renew_at'] = $start + $ttl - $margin;
        $this->write($session);
        return $session;
    }

    public function exchange(string $code, string $state, bool $reconnect = false): void {
        $this->locked(function () use ($code, $state, $reconnect) {
            $current = $this->read('.oauth.json');
            self::check(isset($current['refresh_token']) === $reconnect);
            if ($reconnect) $this->bind($current);
            $session = $reconnect ? ($current['pending'] ?? []) : $current;
            self::check(isset($session['state_hash']) && hash_equals($session['state_hash'], hash('sha256', $state))
                && $session['deadline'] > time() && $code !== '' && strlen($code) <= 8192
                && preg_match('/^[0-9a-f]{64}$/D', $session['verifier'] ?? ''));
            $form = ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $session['verifier']];
            if ($this->provider === 'yandex') {
                $form += ['device_id' => $session['device_id'], 'device_name' => 'OCN Backup'];
            } else {
                $form['redirect_uri'] = $session['redirect_uri'];
            }
            unset($session['state_hash'], $session['deadline'], $session['verifier']);
            // Consume the challenge before the network call. Never inherit a refresh
            // token from another account, even if the provider omits a new token.
            unset($current['pending']);
            $this->write($reconnect ? $current : $session);
            $session['generation'] = bin2hex(random_bytes(16));
            $this->grant($session, $form);
            $this->generation = $session['generation'];
        });
    }

    // Pin a running transfer to one grant, while allowing normal token refresh.
    private function bind(array $session): string {
        self::check(isset($session['access_token'], $session['refresh_token']));
        $generation = $session['generation'] ?? 'legacy';
        self::check(($generation === 'legacy' || preg_match('/^[0-9a-f]{32}$/D', $generation))
            && ($this->generation === null || $this->generation === $generation));
        return $this->generation = $generation;
    }

    public function generation(): string {
        return $this->locked(fn() => $this->bind($this->read('.oauth.json')));
    }

    private function current(array $session): array {
        $this->bind($session);
        self::check(isset($session['access_token'], $session['refresh_token'], $session['renew_at']));
        if (!empty($session['reauthorize'])) throw new RuntimeException('revoked');
        if ($session['renew_at'] <= time()) {
            try {
                return $this->grant($session, ['grant_type' => 'refresh_token', 'refresh_token' => $session['refresh_token']]);
            } catch (RuntimeException $error) {
                if ($error->getMessage() === 'revoked') {
                    // Preserve pending PKCE challenges and generation for the reconnect flow.
                    $session['reauthorize'] = true;
                    $this->write($session);
                }
                throw $error;
            }
        }
        return $session;
    }

    public function token(): string {
        return $this->locked(fn() => $this->current($this->read('.oauth.json'))['access_token']);
    }

    public function needsReconnect(): bool {
        return $this->locked(function () {
            $session = $this->read('.oauth.json');
            $this->bind($session);
            return !empty($session['reauthorize']);
        });
    }

    public function connected(): bool {
        return $this->locked(fn() => isset($this->read('.oauth.json')['refresh_token']));
    }

    public function revoke(): void {
        $this->locked(function () {
            $session = $this->read('.oauth.json');
            if (isset($session['access_token'])) {
                $this->bind($session);
                if ($this->provider === 'google') {
                    $this->request('revoke', ['token' => $session['refresh_token']]);
                } elseif ($this->provider === 'dropbox') {
                    $this->request('revoke', [], ['Authorization: Bearer ' . $this->current($session)['access_token']]);
                } else {
                    $config = $this->config();
                    $response = $this->request('revoke', [
                        'client_id' => $config['client_id'], 'client_secret' => $config['client_secret'],
                        'access_token' => $this->current($session)['access_token']
                    ]);
                    self::check(($response['status'] ?? '') === 'ok');
                }
            }
            if ($session) {
                self::check(unlink($this->base . '.oauth.json'));
                $this->generation = null;
            }
        });
    }
}
