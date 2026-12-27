<?php
declare(strict_types=1);

namespace OcnBackup;

use Closure;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/runtime.php';
require_once __DIR__ . '/vault_store.php';
require_once __DIR__ . '/vault_remote.php';

final class Vault {
    use VaultRemote;

    private string $dir;
    private string $keys;
    private array $outside;
    private string $key;
    private string $stateFile;
    private string $provider;
    private int $limit;
    private VaultStore $store;

    public function __construct(private ?Engine $engine, private ?Closure $transport = null, private bool $dispatch = false) {
        self::check(PHP_SAPI === 'cli' && DIRECTORY_SEPARATOR === '/' && extension_loaded('sodium'), 'unsupported');
        $root = (string)getenv('OCN_WEBROOT');
        self::check($root !== '' && is_dir($root) && realpath($root) === $root);
        $outside = [$root, (string)(getenv('OCN_STORAGE') ?: "$root/system/storage"),
            (string)(getenv('OCN_ADMIN') ?: "$root/admin")];
        foreach (['OCN_RESTORE_DIR','OCN_PROBE_DIR','OCN_CLOUD_DIR','OCN_CLOUD_AUTH_DIR','OCN_TRANSFER_DIR','OCN_RECOVERY_KIT'] as $name) {
            if (getenv($name)) $outside[] = getenv($name);
        }
        foreach ($outside as $path) self::check(realpath($path) === $path && is_dir($path));
        $this->dir = self::directory((string)getenv('OCN_BACKUP_DIR'), $outside);
        $this->keys = self::directory((string)getenv('OCN_VAULT_KEYS'), [...$outside, $this->dir]);
        $this->outside = [...$outside, $this->dir, $this->keys];
    }

    private static function check(bool $ok, string $reason = 'config'): void {
        if (!$ok) throw new RuntimeException($reason);
    }

    private static function directory(string $path, array $outside): string {
        self::check($path !== '' && realpath($path) === $path && is_dir($path) && (fileperms($path) & 0777) === 0700);
        foreach ($outside as $base) {
            self::check(!str_starts_with($path . '/', $base . '/') && !str_starts_with($base . '/', $path . '/'));
        }
        return $path;
    }

    public static function privateFile(string $path): void {
        clearstatcache(true, $path);
        self::check(is_file($path) && realpath($path) === $path && !is_link($path)
            && (fileperms($path) & 0777) === 0600 && stat($path)['nlink'] === 1, 'key');
    }

    private static function read(string $path, int $max = 16384): string {
        self::privateFile($path);
        $file = ControlFile::open($path, 'rb');
        try {
            $bytes = stream_get_contents($file, $max + 1);
            self::check(is_string($bytes) && strlen($bytes) <= $max, 'key');
            return $bytes;
        } finally {
            fclose($file);
        }
    }

    private static function save(string $path, string $bytes, bool $replace = false): void {
        if (file_exists($path) || is_link($path)) {
            self::check($replace, 'occupied');
            self::privateFile($path);
        }
        $tmp = $path . '.' . bin2hex(random_bytes(16));
        $stream = fopen($tmp, 'xb');
        try {
            self::check(chmod($tmp, 0600) && fwrite($stream, $bytes) === strlen($bytes) && fsync($stream), 'disk');
            if ($replace) self::check(rename($tmp, $path), 'disk');
            else self::check(link($tmp, $path), 'occupied');
        } finally {
            fclose($stream);
            if (is_file($tmp)) unlink($tmp);
        }
    }

    private static function readKey(string $path): string {
        $raw = self::read($path, 32);
        self::check(strlen($raw) === 32, 'key');
        return $raw;
    }

    private function keygen(bool $restore): array {
        $kit = self::directory((string)getenv('OCN_VAULT_KIT'), $this->outside);
        $local = $this->keys . '/vault.key';
        self::check(!file_exists($local) && !is_link($local), 'occupied');
        if (!$restore) self::save("$kit/vault.key", sodium_crypto_secretstream_xchacha20poly1305_keygen());
        self::save($local, self::readKey("$kit/vault.key"));
        return ['state'=>$restore ? 'restored-key' : 'created-key'];
    }

    private static function space(string $dir, int $required): void {
        self::check(disk_free_space($dir) > $required + 16777216, 'disk');
    }

    private function archive(string $id): string {
        return $this->dispatch ? "$this->dir/.dispatch-$id.enc" : "$this->dir/.vault-$id.enc";
    }

    private function inspect(string $path, string $id, string $digest, bool $probe = false): array {
        self::privateFile($path);
        self::space($this->dir, filesize($path));
        return $this->engine->inspectArchive($id, $digest, $path, $this->key, $probe);
    }

    private function connect(): void {
        if ($this->engine) return;
        $this->engine = Runtime::open((string)getenv('OCN_WEBROOT'), DB_HOSTNAME, DB_PORT, DB_USERNAME,
            (string)getenv('OCN_DB_PASSWORD'), DB_DATABASE, (string)getenv('OCN_PREFIX'));
    }

    private function local(string $action, string $id, string $digest): array {
        $path = $this->archive($id);
        if ($action === 'seal') {
            self::check(!file_exists($path) && !is_link($path), 'occupied');
            $tmp = $path . '.' . bin2hex(random_bytes(16));
            try {
                $this->engine->cloudArchive($id, $digest, $tmp, $this->key, false);
                $meta = $this->inspect($tmp, $id, $digest);
                self::check(link($tmp, $path), 'occupied');
            } finally {
                if (is_file($tmp)) unlink($tmp);
            }
        } elseif ($action === 'open') {
            self::privateFile($path);
            self::space($this->dir, filesize($path));
            $this->engine->cloudArchive($id, $digest, $path, $this->key, true);
            return ['state'=>'imported', 'id'=>$id];
        } else {
            $meta = $this->inspect($path, $id, $digest);
        }
        return ['state'=>'verified', 'bytes'=>filesize($path), 'sha256'=>hash_file('sha256', $path)] + $meta;
    }

    public static function reason(Throwable $error): string {
        if ($error instanceof \mysqli_sql_exception) return 'database';
        $code = $error->getMessage();
        return in_array($code, ['config','remote','disk','key','quota','paused','revoked','unsupported',
            'busy','database','protected','occupied','confirmation','limit','verify'], true) ? $code : 'verify';
    }

    private function configuration(string $provider): array {
        self::check(in_array($provider, VaultStore::PROVIDERS, true));
        $c = json_decode(self::read("$this->keys/$provider.json"), true, 8, JSON_THROW_ON_ERROR);
        self::check(is_int($c['interval_hours']) && $c['interval_hours'] >= 1 && $c['interval_hours'] <= 8760
            && is_int($c['max_bytes']) && $c['max_bytes'] > 0 && $c['max_bytes'] <= VaultStore::PART * 100000000);
        return $c;
    }

    public function profile(string $provider): string {
        $c = $this->configuration($provider);
        self::readKey("$this->keys/vault.key");
        if (!$this->transport) {
            self::check(function_exists('curl_init') && ($provider === 'sftp' || class_exists('DOMDocument'))
                && (!in_array($provider, ['s3','minio'], true) || defined('CURLOPT_AWS_SIGV4'))
                && ($provider !== 'sftp' || (defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')
                    && in_array('sftp', curl_version()['protocols'], true))), 'unsupported');
        }
        return (new VaultStore($provider, $c, $this->keys, $this->transport))->target();
    }

    public function run(string $action, string $provider = '', string $id = '', string $digest = '', bool $tested = false,
            string $target = '', int $rate = 0): array {
        self::check(in_array($action, ['check','list','verify','verify-remote','status'], true) || $tested, 'confirmation');
        $lock = ControlFile::open($this->dir . '/.vault.lock', 'c');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB), 'busy');
            if ($action === 'keygen' || $action === 'restore-key') return $this->keygen($action === 'restore-key');
            if (!in_array($action, ['list','status','check','tick','probe'], true)) {
                self::check(preg_match('/^[a-f0-9]{32}$/D', $id) && preg_match('/^[a-f0-9]{64}$/D', $digest));
            }
            if (in_array($action, ['seal','verify','open'], true)) {
                $this->connect();
                $this->key = self::readKey($this->keys . '/vault.key');
                return $this->local($action, $id, $digest);
            }
            self::check(in_array($provider, VaultStore::PROVIDERS, true));
            $this->provider = $provider;
            $this->stateFile = "$this->dir/.vault-$provider.json";
            $state = ['state'=>'pending','last'=>null,'next'=>0];
            if (file_exists($this->stateFile) || is_link($this->stateFile)) {
                $state = json_decode(self::read($this->stateFile), true, 8, JSON_THROW_ON_ERROR);
                self::check(is_array($state) && isset($state['state'], $state['next']));
            }
            unset($this->store);
            try {
                $c = $this->configuration($provider);
                $this->limit = $c['max_bytes'];
                $hours = $c['interval_hours'];
                if ($rate && (empty($c['rate_kib']) || $rate < $c['rate_kib'])) $c['rate_kib'] = $rate;
                $this->store = new VaultStore($provider, $c, $this->keys, $this->transport);
                self::check($target === '' || hash_equals($target, $this->store->target()), 'config');
                if (($state['target'] ?? '') !== $this->store->target()) {
                    $state = ['state'=>'pending','last'=>null,'next'=>0];
                }
                unset($state['target']);
                if ($action === 'status') return $state;
                if ($action === 'tick' && time() < $state['next']) return ['state'=>'early'] + $state;
                if (!in_array($action, ['list','check'], true)) $this->connect();
                $this->key = self::readKey($this->keys . '/vault.key');
                return $this->remote($action, $id, $digest, $state, $hours);
            } catch (Throwable $error) {
                if (in_array($action, ['probe','tick'], true)) {
                    $reason = self::reason($error);
                    try {
                        $this->record(['state'=>'failed','at'=>time(),'reason'=>$reason,'next'=>time()+300,'last'=>$state['last']]);
                    } finally {
                        if ($this->engine) {
                            $this->engine->notifyFailure('probe', $reason, $provider);
                        } else {
                            require_once __DIR__ . '/notify.php';
                            Notify::signal('probe', 'verify', $provider);
                        }
                    }
                }
                throw $error;
            }
        } finally {
            if (isset($this->key)) sodium_memzero($this->key);
            fclose($lock);
        }
    }
}
