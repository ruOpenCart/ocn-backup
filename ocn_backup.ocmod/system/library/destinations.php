<?php
declare(strict_types=1);

namespace OcnBackup;

use Closure;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/vault.php';

// The admin process never opens a profile, reads credentials, or performs IO
// against a remote service. Only CLI can publish a list of approved targets.
require_once __DIR__.'/server_tasks.php';
final class Destinations {
    use ServerTasks;
    private const FILE = '/.destinations.json';

    private static function check(bool $ok, string $code = 'config'): void {
        if (!$ok) throw new RuntimeException($code);
    }

    private static function base(): string {
        $dir = (string)getenv('OCN_BACKUP_DIR');
        self::check($dir !== '' && is_dir($dir) && realpath($dir) === $dir && !(fileperms($dir) & 0077));
        return $dir;
    }

    private static function read(string $dir): array {
        $file = $dir . self::FILE;
        clearstatcache(true, $file);
        if (!is_link($file) && !file_exists($file)) {
            return ['profiles'=>[], 'selected'=>[], 'queue'=>[], 'rate'=>0, 'last'=>[], 'checks'=>[], 'worker'=>0];
        }
        Vault::privateFile($file);
        $fp = ControlFile::open($file, 'rb');
        try {
            $s = json_decode(stream_get_contents($fp), true, 10, JSON_THROW_ON_ERROR);
            self::check(is_array($s['profiles']) && is_array($s['queue']) && is_array($s['selected'])
                && !array_diff(array_keys($s['selected']), VaultStore::PROVIDERS));
            return $s;
        } finally {
            fclose($fp);
        }
    }

    // Hold a short lock only during read-modify-write. No network calls here.
    private static function change(string $dir, Closure $operation): array {
        $lock = ControlFile::open("$dir/.destinations.lock", 'c');
        try {
            self::check(flock($lock, LOCK_EX), 'busy');
            $s = self::read($dir);
            $operation($s);
            $json = json_encode($s, JSON_THROW_ON_ERROR);
            $tmp = $dir . self::FILE . '.' . bin2hex(random_bytes(12));
            $fp = fopen($tmp, 'xb');
            try {
                self::check(chmod($tmp, 0600) && fwrite($fp, $json) === strlen($json) && fsync($fp)
                    && rename($tmp, $dir . self::FILE), 'disk');
            } finally {
                fclose($fp);
                if (is_file($tmp)) unlink($tmp);
            }
            return $s;
        } finally {
            fclose($lock);
        }
    }

    private static function exclusive(string $dir, Closure $work): array {
        $lock = ControlFile::open("$dir/.dispatch.lock", 'c');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB), 'busy');
            return $work();
        } finally {
            fclose($lock);
        }
    }

    public static function selected(string $dir): bool {
        return !empty(self::read($dir)['selected']);
    }

    public static function pending(string $dir, string $id): bool {
        $s=self::read($dir);
        return !empty($s['queue'][$id]) || (($s['task']['kind']??'')==='push' && $s['task']['id']===$id);
    }

    public static function enqueue(string $dir, array $job): void {
        if (!isset($job['automatic']) || !empty($job['parent']) || !self::selected($dir)) return;
        self::check(in_array($job['profile'], ['full','database'], true)
            && in_array($job['consistency'], ['frozen','innodb-data-only'], true)
            && !empty($job['structure']) && !empty($job['data']));
        self::change($dir, static function (array &$s) use ($job) {
            foreach ($s['selected'] as $name=>$target) {
                if (($s['last'][$name]['id'] ?? '') === $job['id'] && $s['last'][$name]['state'] === 'transferred') continue;
                $s['queue'][$job['id']][$name] ??= ['digest'=>$job['sha256'], 'target'=>$target, 'next'=>0];
            }
        });
    }

    private static function view(array $s): array {
        $rows = [];
        foreach (VaultStore::PROVIDERS as $name) {
            $p = $s['profiles'][$name] ?? [];
            $last = $s['last'][$name] ?? [];
            $target = $p['target'] ?? '';
            $changed = isset($s['selected'][$name]) && $s['selected'][$name] !== $target;
            $rows[$name] = [
                'ready'=>$target !== '', 'enabled'=>isset($s['selected'][$name]),
                'profile'=>$changed ? 'changed' : ($p['reason'] ?? ($target ? 'ready' : 'offline')),
                'sftp'=>$last['sftp'] ?? null,
                's3'=>$last['s3'] ?? null,
                'object_lock'=>$last['object_lock'] ?? null,
                'pending'=>count(array_column($s['queue'], $name)),
                'check'=>isset($s['checks'][$name]),
                'state'=>$last['state'] ?? 'none', 'at'=>$last['at'] ?? 0, 'reason'=>$last['reason'] ?? '',
                'probe'=>$p['probe'] ?? 'pending', 'probe_at'=>$p['probe_at'] ?? 0
            ];
        }
        return ['server'=>self::serverView($s),'rows'=>$rows, 'rate'=>$s['rate'], 'worker'=>$s['worker']];
    }

    private static function discard(string $dir, string $id): void {
        self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
        $file = "$dir/.dispatch-$id.enc";
        if (file_exists($file) || is_link($file)) {
            Vault::privateFile($file);
            self::check(unlink($file), 'disk');
        }
    }

    public static function api(Engine $engine, array $post): array {
        $dir = self::base();
        $op = $post['op'] ?? 'status';
        if (in_array($op,['policy','audit','push','pull'],true)) return self::configure($dir,$post);
        if ($op === 'status') return self::view(self::read($dir));
        self::check(in_array($op, ['save','check'], true) && ($post['tested'] ?? '') === '1', 'confirmation');
        return self::exclusive($dir, static function () use ($dir, $op, $post) {
            $purge = [];
            $s = self::change($dir, static function (array &$s) use ($post,$op,&$purge) {
                if ($op === 'check') {
                    $name = $post['provider'] ?? '';
                    self::check(in_array($name, VaultStore::PROVIDERS, true) && !empty($s['profiles'][$name]['target']));
                    $s['checks'][$name] = $s['profiles'][$name]['target'];
                    return;
                }
                $rate = filter_var($post['rate'] ?? '', FILTER_VALIDATE_INT);
                self::check($rate === 0 || ($rate >= 16 && $rate <= 1048576));
                self::check(is_string($post['providers'] ?? null));
                $selected = [];
                foreach ($post['providers'] === '' ? [] : explode(',', $post['providers']) as $name) {
                    self::check(in_array($name, VaultStore::PROVIDERS, true) && !empty($s['profiles'][$name]['target']));
                    $selected[$name] = $s['profiles'][$name]['target'];
                }
                foreach ($s['queue'] as $id=>$items) {
                    foreach ($items as $name=>$item) {
                        if (($selected[$name] ?? '') !== $item['target']) {
                            self::check(($post['cancel'] ?? '') === '1', 'confirmation');
                            unset($s['queue'][$id][$name]);
                        }
                    }
                    if (!$s['queue'][$id]) {
                        unset($s['queue'][$id]);
                        $purge[] = $id;
                    }
                }
                $s['rate'] = $rate;
                $s['selected'] = $selected;
            });
            foreach ($purge as $id) self::discard($dir, $id);
            return self::view($s);
        });
    }

    // Process at most one point per provider, persist each result immediately.
    // Crashes before commit are idempotent: upload checks every existing part.
    public static function worker(string $action, ?Engine $engine = null, ?Closure $factory = null): array {
        self::check(PHP_SAPI === 'cli' && in_array($action, ['profiles','dispatch'], true));
        $dir = self::base();
        return self::exclusive($dir, static function () use ($dir,$action,$engine,$factory) {
            $errors = 0;
            $vaults = $profiles = [];
            foreach (VaultStore::PROVIDERS as $name) {
                try {
                    $vault = new Vault($engine, $factory ? $factory($name) : null, true);
                    $target = $vault->profile($name);
                    $status = $vault->run('status',$name);
                    $profiles[$name] = ['target'=>$target, 'probe'=>$status['state'], 'probe_at'=>$status['at'] ?? 0];
                    $vaults[$name] = $vault;
                } catch (Throwable $error) {
                    $profiles[$name] = ['reason'=>Vault::reason($error)];
                }
            }
            $s = self::change($dir, static function (array &$s) use ($profiles,$action) {
                foreach ($profiles as $name=>$p) {
                    if (($p['target'] ?? '') !== ($s['profiles'][$name]['target'] ?? '')) unset($s['last'][$name]);
                }
                $s['profiles'] = $profiles;
                if ($action === 'dispatch') $s['worker'] = time();
            });
            if ($action === 'dispatch') {
                foreach (VaultStore::PROVIDERS as $name) {
                    $check = isset($s['checks'][$name]);
                    $id = '';
                    if (!$check) {
                        foreach ($s['queue'] as $point=>$items) {
                            if (isset($items[$name]) && $items[$name]['next'] <= time()) {
                                $id = $point;
                                break;
                            }
                        }
                        if (!$id) continue;
                    }
                    try {
                        $target = $check ? $s['checks'][$name] : $s['queue'][$id][$name]['target'];
                        self::check(!empty($target) && $target === ($profiles[$name]['target'] ?? null));
                        $vault = $vaults[$name];
                        if ($check) {
                            $vault->run('check', $name, '', '', false, $target, $s['rate']);
                        } else {
                            self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
                            $digest = $s['queue'][$id][$name]['digest'];
                            if (!file_exists("$dir/.dispatch-$id.enc")) $vault->run('seal', '', $id, $digest, true);
                            $upload = $vault->run('upload', $name, $id, $digest, true, $target, $s['rate']);
                        }
                        $result = ['state'=>$check ? 'connected' : 'transferred'];
                        if (!$check && isset($upload['sftp'])) $result['sftp'] = $upload['sftp'];
                        if (!$check && isset($upload['s3'])) $result['s3'] = $upload['s3'];
                        if (!$check && isset($upload['object_lock'])) $result['object_lock'] = $upload['object_lock'];
                    } catch (Throwable $error) {
                        $result = ['state'=>'failed', 'reason'=>Vault::reason($error)];
                        $errors++;
                    }
                    $s = self::change($dir, static function (array &$s) use ($name,$id,$check,$result) {
                        $s['last'][$name] = $result + ['id'=>$id, 'at'=>time()];
                        if ($check) unset($s['checks'][$name]);
                        elseif ($result['state'] === 'failed') $s['queue'][$id][$name]['next'] = time()+300;
                        else {
                            unset($s['queue'][$id][$name]);
                            if (!$s['queue'][$id]) unset($s['queue'][$id]);
                        }
                    });
                    if ($id && !isset($s['queue'][$id])) self::discard($dir, $id);
                }
            }
            return self::view($s) + ['errors'=>$errors];
        });
    }
}
