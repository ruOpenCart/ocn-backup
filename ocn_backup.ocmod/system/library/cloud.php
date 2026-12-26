<?php
declare(strict_types=1);
namespace OcnBackup;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/control_file.php';

final class Cloud {
    public const PROVIDERS = ['yandex','google','dropbox'];
    private const PART = 4194304;
    private string $base;
    private string $vault;
    private array $info;
    private array $objects;

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('error');
        }
    }

    public static function revoked(string $provider): void {
        self::check(in_array($provider, self::PROVIDERS, true));
        $vault = getenv('OCN_BACKUP_DIR');
        self::check($vault && is_dir($vault) && realpath($vault) === $vault && !(fileperms($vault) & 0077));
        self::save("$vault/.cloud-live-$provider.json", json_encode(['state' => 'revoked', 'at' => time()], JSON_THROW_ON_ERROR));
    }

    public static function status(): array {
        $mode = getenv('OCN_CLOUD_MODE');
        $mode = in_array($mode, ['mock','live'], true) ? $mode : 'offline';
        $key = false;
        $providers = [];
        foreach (self::PROVIDERS as $provider) {
            $file = getenv('OCN_BACKUP_DIR') . "/.cloud-$mode-$provider.json";
            $data = [];
            if ($mode !== 'offline' && !is_link($file) && is_file($file)) {
                try {
                    $data = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
                    $key = $key || !empty($data['key']);
                    $lockPath = substr($file, 0, -5) . '.lock';
                    if (($data['state'] ?? '') === 'paused' && is_file($lockPath)) {
                        $probe = ControlFile::open($lockPath, 'rb');
                        try {
                            if (!flock($probe, LOCK_SH | LOCK_NB, $blocked) && $blocked) {
                                $data['state'] = 'transferring';
                            }
                        } finally {
                            fclose($probe);
                        }
                    }
                } catch (Throwable) {
                    $data = ['state' => 'error'];
                }
            }
            $providers[$provider] = [
                'state' => $data['state'] ?? 'offline', 'at' => $data['at'] ?? null,
                'bytes' => (int)($data['bytes'] ?? 0), 'offset' => (int)($data['offset'] ?? 0),
                'count' => (int)($data['count'] ?? 0)
            ];
        }
        return compact('mode', 'key', 'providers');
    }

    public function __construct(private string $provider, private Engine $engine, private CloudStore $store, private string $key) {
        $mode = getenv('OCN_CLOUD_MODE');
        self::check(in_array($mode, ['mock','live'], true) && in_array($provider, self::PROVIDERS, true)
            && strlen($key) === 32);
        $this->vault = getenv('OCN_BACKUP_DIR');
        $this->base = "$this->vault/.cloud-$mode-$provider";
        $this->info = self::status()['providers'][$provider];
    }

    private static function save(string $file, string $bytes): void {
        $tmp = $file . '.' . bin2hex(random_bytes(8));
        $stream = fopen($tmp, 'xb');
        try {
            self::check(fwrite($stream, $bytes) === strlen($bytes) && fsync($stream) && rename($tmp, $file));
        } finally {
            fclose($stream);
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function report(string $state): void {
        $this->info['state'] = $state;
        $this->info['at'] = time();
        $this->info['key'] = true;
        self::save($this->base . '.json', json_encode($this->info, JSON_THROW_ON_ERROR));
    }

    private function seal(array $meta): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox(json_encode($meta, JSON_THROW_ON_ERROR), $nonce,
            sodium_crypto_kdf_derive_from_key(32, 1, 'OCNindex', $this->key));
    }

    private function open(string $raw, string $id, string $digest): array {
        self::check(strlen($raw) > 40 && strlen($raw) < 2048);
        $json = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24),
            sodium_crypto_kdf_derive_from_key(32, 1, 'OCNindex', $this->key));
        self::check($json !== false);
        $meta = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::check($meta['id'] === $id && $meta['digest'] === $digest && $meta['provider'] === $this->provider
            && is_int($meta['bytes']) && $meta['bytes'] > 0 && $meta['bytes'] <= self::PART * 100000000);
        return $meta;
    }

    private function part(string $id, int $offset): string {
        return sprintf('ocn-%s-%08d.bin', $id, intdiv($offset, self::PART));
    }

    private function put(string $name, string $bytes): void {
        if (!isset($this->objects[$name])) {
            $this->store->put($name, $bytes);
        }
        self::check(hash_equals($bytes, $this->store->get($name)));
    }

    private function upload(string $id, string $digest, bool $resume): void {
        $path = $this->base . "-$id.enc";
        $receipt = $path . '.receipt';
        if (!$resume) {
            self::check(!file_exists($path) && !file_exists($receipt) && !isset($this->objects["ocn-$id.end"]));
            $tmp = $path . '.' . bin2hex(random_bytes(8));
            $this->engine->cloudArchive($id, $digest, $tmp, $this->key, false);
            try {
                $raw = $this->seal(compact('id','digest') + ['provider' => $this->provider,
                    'bytes' => filesize($tmp), 'hash' => hash_file('sha256', $tmp)]);
                self::save($receipt, $raw);
                self::check(rename($tmp, $path));
            } finally {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
        self::check(realpath($path) === $path && realpath($receipt) === $receipt);
        $raw = file_get_contents($receipt);
        $meta = $this->open($raw, $id, $digest);
        self::check(filesize($path) === $meta['bytes'] && hash_equals($meta['hash'], hash_file('sha256', $path)));
        $this->info['bytes'] = $meta['bytes'];
        $this->info['offset'] = 0;
        $file = fopen($path, 'rb');
        try {
            for ($i = 0; $i < $meta['bytes']; $i += self::PART) {
                $bytes = fread($file, self::PART);
                self::check(strlen($bytes) === min(self::PART, $meta['bytes'] - $i));
                $this->put($this->part($id, $i), $bytes);
                $this->info['offset'] += strlen($bytes);
                $this->report('paused');
            }
            $this->put("ocn-$id.end", $raw);
        } finally {
            fclose($file);
        }
        unlink($path);
        unlink($receipt);
    }

    private function download(array $meta, bool $trial = false): array {
        $this->info['bytes'] = $meta['bytes'];
        $this->info['offset'] = 0;
        self::check(disk_free_space($this->vault) > $meta['bytes'] * 2 + 16777216);
        $tmp = $this->base . '.' . bin2hex(random_bytes(12));
        $file = fopen($tmp, 'xb');
        try {
            for ($i = 0; $i < $meta['bytes']; $i += self::PART) {
                $bytes = $this->store->get($this->part($meta['id'], $i));
                self::check(strlen($bytes) === min(self::PART, $meta['bytes'] - $i)
                    && fwrite($file, $bytes) === strlen($bytes));
                $this->info['offset'] += strlen($bytes);
            }
            self::check(fsync($file) && hash_equals($meta['hash'], hash_file('sha256', $tmp)));
            if ($trial) return $this->engine->inspectArchive($meta['id'], $meta['digest'], $tmp, $this->key, true);
            $this->engine->cloudArchive($meta['id'], $meta['digest'], $tmp, $this->key, true);
            return [];
        } finally {
            fclose($file);
            unlink($tmp);
        }
    }

    private function inventory(): array {
        $this->objects = $this->store->inventory();
        $ids = [];
        foreach ($this->objects as $name => $_) {
            if (preg_match('/^ocn-([a-f0-9]{32})\.end$/D', $name, $match)) {
                $ids[] = $match[1];
            }
        }
        $this->info['count'] = count($ids);
        return $ids;
    }

    public function run(string $action, string $id = '', string $digest = '', bool $tested = false): array {
        $lock = ControlFile::open($this->base . '.lock', 'c', 'error');
        self::check(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $ids = $this->inventory();
            if ($action === 'list') {
                $this->report('ready');
                return $ids;
            }
            self::check((bool)preg_match('/^[0-9a-f]{32}$/D', $id) && (bool)preg_match('/^[0-9a-f]{64}$/D', $digest));
            if ($action === 'upload' || $action === 'resume') {
                $this->upload($id, $digest, $action === 'resume');
                // The marker was read back and the staging files are gone. A failed
                // listing here would queue an upload that can no longer be resumed.
                if (!in_array($id, $ids, true)) $this->info['count']++;
                $this->report('verified');
            } else {
                $marker = "ocn-$id.end";
                $meta = $this->open($this->store->get($marker), $id, $digest);
                if ($action === 'probe') {
                    $result = $this->download($meta, true);
                    $this->report('verified');
                    return $result;
                }
                if ($action === 'download') {
                    $this->download($meta);
                    $this->report('downloaded');
                } else {
                    self::check($action === 'delete' && $tested);
                    $queuePath = $this->base . '.queue.json';
                    if (file_exists($queuePath) || is_link($queuePath)) {
                        $handle = ControlFile::open($queuePath,'rb');
                        try {
                            $queue = json_decode(stream_get_contents($handle),true,64,JSON_THROW_ON_ERROR);
                            self::check(is_array($queue) && ($queue['probe']['pinned'] ?? '') !== $id);
                        } finally { fclose($handle); }
                    }
                    // Keep the authenticated marker until all parts have been removed so a retry can finish.
                    for ($offset = 0; $offset < $meta['bytes']; $offset += self::PART) {
                        $name = $this->part($id, $offset);
                        if (isset($this->objects[$name])) {
                            $this->store->delete($name);
                        }
                    }
                    $this->store->delete($marker);
                    $this->info['count']--;
                    $this->info['bytes'] = $this->info['offset'] = 0;
                    $this->report('deleted');
                }
            }
            return $this->info;
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $this->report(in_array($code, ['revoked','quota','paused'], true) ? $code : 'error');
            throw $e;
        } finally {
            fclose($lock);
        }
    }
}
