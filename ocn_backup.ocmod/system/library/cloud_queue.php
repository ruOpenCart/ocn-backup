<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/cloud.php';

/**
 * Per-account queue in the private backup vault. HTTP only writes intents and reads
 * atomic snapshots. Keys, network clients and destructive provider calls stay in CLI.
 */
final class CloudQueue {
    private string $vault;
    private string $mode;

    public function __construct(private Engine $engine) {
        $this->vault = (string)getenv('OCN_BACKUP_DIR');
        $this->mode = (string)getenv('OCN_CLOUD_MODE');
        self::check($this->vault !== '' && realpath($this->vault) === $this->vault
            && is_dir($this->vault) && !(fileperms($this->vault) & 0077));
    }

    private static function check(bool $ok, string $error = 'cloud'): void {
        if (!$ok) throw new RuntimeException($error);
    }

    private function base(string $provider): string {
        self::check(in_array($provider, Cloud::PROVIDERS, true));
        self::check(in_array($this->mode, ['live','mock'], true), 'offline');
        return "$this->vault/.cloud-$this->mode-$provider";
    }

    private function lock(string $provider, callable $work): mixed {
        $file = ControlFile::open($this->base($provider) . '.queue.lock', 'c');
        try {
            self::check(flock($file, LOCK_EX | LOCK_NB), 'busy');
            return $work($this->read($provider));
        } finally {
            fclose($file);
        }
    }

    private static function initial(): array {
        return [
            'generation'=>'', 'connected'=>false, 'heartbeat'=>0, 'enabled'=>false, 'keep'=>0,
            'points'=>[], 'seen'=>[], 'partial'=>[], 'tasks'=>[], 'job'=>null, 'log'=>[]
        ];
    }

    private function read(string $provider): array {
        if (!in_array($this->mode, ['live','mock'], true)) return self::initial();
        $file = $this->base($provider) . '.queue.json';
        clearstatcache(true, $file);
        self::check(!is_link($file));
        if (!file_exists($file)) return self::initial();
        self::check(is_file($file) && stat($file)['nlink'] === 1);
        $data = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        self::check(is_array($data) && !array_diff_key(self::initial(), $data));
        return $data;
    }

    private function save(string $provider, array $data): void {
        $path = $this->base($provider) . '.queue.json';
        $tmp = $path . '.' . bin2hex(random_bytes(12));
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $out = fopen($tmp, 'xb');
        self::check((bool)$out);
        try {
            self::check(chmod($tmp, 0600) && fwrite($out, $json) === strlen($json)
                && fsync($out) && rename($tmp, $path), 'disk');
        } finally {
            fclose($out);
            if (is_file($tmp)) unlink($tmp);
        }
    }

    private static function record(array &$data, string $action, string $state, string $id = '', string $error = ''): void {
        $entry = compact('action','state','id','error') + ['at'=>time()];
        if (!in_array($action, ['configure','rotate'], true)) $data['job'] = $entry;
        array_unshift($data['log'], $entry);
        $data['log'] = array_slice($data['log'], 0, 60);
    }

    private function local(): array {
        return array_column($this->engine->status()['copies'], null, 'id');
    }

    private static function point(array $copy, bool $automatic = false): array {
        return [
            'id'=>$copy['id'], 'sha256'=>$copy['sha256'], 'at'=>(int)strtotime($copy['completed']),
            'profile'=>$copy['profile'], 'bytes'=>$copy['bytes'], 'automatic'=>$automatic
        ];
    }

    private function ready(string $provider, array $data): bool {
        if ($data['heartbeat'] > time() - 300) return true;
        if (($data['job']['state'] ?? '') !== 'running') return false;
        // Large transfers may outlive several polling intervals. A dead worker drops its lock.
        $lock = ControlFile::open($this->base($provider) . '.queue.lock', 'rb');
        try {
            return !flock($lock, LOCK_SH | LOCK_NB, $blocked) && $blocked;
        } finally {
            fclose($lock);
        }
    }

    public function status(): array {
        $providers = $log = [];
        $local = $this->local();
        foreach (Cloud::PROVIDERS as $p) {
            $data = $this->read($p);
            $points = [];
            foreach ($data['points'] as $id=>$point) {
                $point['local'] = isset($local[$id]);
                $point['trusted'] = $point['sha256'] !== '';
                $points[] = $point;
            }
            usort($points, static fn($a,$b) => $b['at'] <=> $a['at']);
            $job = $data['job'];
            if ($job) $job['pending'] = count($data['tasks']);
            $providers[$p] = compact('points','job') + [
                'probe'=>$data['probe'] ?? null,
                'connected'=>$data['connected'], 'heartbeat'=>$data['heartbeat'],
                'reauthorize'=>!empty($data['reauthorize']),
                'ready'=>$this->ready($p, $data),
                'enabled'=>$data['enabled'], 'keep'=>$data['keep']
            ];
            foreach ($data['log'] as $entry) $log[] = ['provider'=>$p] + $entry;
        }
        usort($log, static fn($a,$b) => $b['at'] <=> $a['at']);
        return ['providers'=>$providers, 'log'=>array_slice($log, 0, 60)];
    }

    public function pending(string $id): bool {
        foreach (Cloud::PROVIDERS as $provider) {
            foreach ($this->read($provider)['tasks'] as $task) {
                if ($task['id'] === $id) return true;
            }
        }
        return false;
    }

    /** The old connection must remain usable if exchange fails. */
    public function reset(string $provider, callable $change): mixed {
        return $this->lock($provider, function () use ($provider,$change) {
            $base = $this->base($provider);
            $transfer = ControlFile::open("$base.lock", 'c');
            try {
                self::check(flock($transfer, LOCK_EX | LOCK_NB), 'busy');
                $result = $change();
                $this->save($provider, self::initial());
                if (is_file("$base.json") && !is_link("$base.json")) unlink("$base.json");
                return $result;
            } finally {
                fclose($transfer);
            }
        });
    }

    public function configure(string $provider, bool $enabled, int $keep, bool $confirmed = false): array {
        self::check($keep >= 0 && $keep <= 100 && (!$keep || ($enabled && $confirmed)), 'confirmation');
        $this->lock($provider, function (array $data) use ($provider,$enabled,$keep) {
            self::check(!$enabled || $data['connected'], 'offline');
            if ($enabled && !$data['enabled']) {
                // Opt in only to future scheduled snapshots. Never sweep old local data.
                $data['seen'] = array_fill_keys(array_keys($this->local()), true);
            }
            if (!$enabled) {
                $data['tasks'] = array_values(array_filter($data['tasks'], static fn($t) => !$t['automatic']));
                if (!$data['tasks'] && ($data['job']['state'] ?? '') === 'queued') $data['job'] = null;
            }
            $data['enabled'] = $enabled;
            $data['keep'] = $keep;
            self::record($data, 'configure', 'done');
            $this->save($provider, $data);
        });
        return $this->status();
    }

    private static function task(string $action, string $id, string $digest, bool $automatic): array {
        return compact('action','id','digest','automatic') + ['attempt'=>0,'due'=>0];
    }

    public function enqueue(string $provider, string $action, string $id = '', string $digest = ''): array {
        self::check(in_array($action, ['list','upload','resume','download'], true));
        $this->lock($provider, function (array $data) use ($provider,$action,$id,$digest) {
            self::check($data['connected'] && $data['generation'] !== '', 'offline');
            self::check(count($data['tasks']) < 20 && !in_array($id, array_column($data['tasks'], 'id'), true), 'busy');
            if ($action === 'list') {
                self::check($id === '' && $digest === '');
            } else {
                self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
                $copy = $this->local()[$id] ?? null;
                $remote = $data['points'][$id] ?? null;
                if ($action === 'download') {
                    self::check($remote !== null);
                    $trusted = $remote['sha256'] ?: ($copy['sha256'] ?? '');
                    if ($digest === '') $digest = $trusted;
                    self::check(!$trusted || hash_equals($trusted, $digest));
                } else {
                    self::check(!$remote && (!$copy || empty($copy['parent'])));
                    $receipt = $action === 'resume' ? ($data['partial'][$id] ?? null) : null;
                    $trusted = $receipt['sha256'] ?? $copy['sha256'] ?? '';
                    if ($digest === '') $digest = $trusted;
                    self::check(hash_equals($trusted, $digest));
                    // Explicit manual uploads (including retry) are never rotation candidates.
                    $data['seen'][$id] = true;
                }
                self::check((bool)preg_match('/^[a-f0-9]{64}$/D', $digest));
            }
            $data['tasks'][] = self::task($action,$id,$digest,false);
            self::record($data, $action, 'queued', $id);
            $this->save($provider, $data);
        });
        return $this->status();
    }

    private function schedule(array &$data, array $local): void {
        if (!$data['enabled']) return;
        $data['seen'] = array_intersect_key($data['seen'], $local);
        foreach (array_reverse($local, true) as $id=>$copy) {
            if (count($data['tasks']) >= 20) break;
            if (isset($data['seen'][$id]) || isset($data['points'][$id]) || !$copy['automatic']
                || !empty($copy['parent']) || !in_array($copy['profile'], ['database','full'], true)
                || in_array($id, array_column($data['tasks'], 'id'), true)) continue;
            $data['seen'][$id] = true;
            $data['tasks'][] = self::task('upload', $id, $copy['sha256'], true);
            self::record($data, 'upload', 'queued', $id);
        }
    }

    private static function scan(array &$data, array $ids, array $local): void {
        // Remote filenames alone never confer trust or eligibility for retention.
        $points = [];
        foreach ($ids as $id) {
            $point = $data['points'][$id] ?? null;
            if (empty($point['sha256']) && isset($local[$id])) $point = self::point($local[$id]);
            $points[$id] = $point ?? [
                'id'=>$id, 'sha256'=>'', 'at'=>0, 'profile'=>'', 'bytes'=>0, 'automatic'=>false
            ];
        }
        $data['points'] = $points;
    }

    private static function probeDays(string $provider): int {
        $value = getenv('OCN_CLOUD_PROBE_DAYS_' . strtoupper($provider));
        if ($value === false || $value === '' || $value === '0') return 0;
        self::check((bool)preg_match('/^([1-9]|[12][0-9]|30)$/D', $value));
        return (int)$value;
    }

    // Only a successful upload by this queue can supply the digest for
    // unattended import. Never trust a listing or a manual download receipt.
    private function trial(string $provider, array &$data, CloudStore $store, string $key): string {
        $days = self::probeDays($provider);
        if (!$days || ($data['probe']['next'] ?? 0) > time()) return 'idle';
        $eligible = array_filter($data['points'], static fn($item) => !empty($item['uploaded_here'])
            && in_array($item['profile'], ['full','database'], true));
        if (!$eligible) return 'idle';
        uasort($eligible, static fn($a,$b)=>$b['at'] <=> $a['at'] ?: strcmp($a['id'],$b['id']));
        $point = reset($eligible);
        $previous = $data['probe']['pinned'] ?? '';
        $data['probe'] = ['id'=>$point['id'],'at'=>time(),'state'=>'running','pinned'=>$previous,'next'=>time()+900];
        $this->save($provider,$data);
        try {
            $cloud = new Cloud($provider,$this->engine,$store,$key);
            $result = $cloud->run('probe',$point['id'],$point['sha256']);
            self::check(($result['id'] ?? null) === $point['id'] && $result['tables'] > 0);
            $data['probe'] = ['state'=>'passed','at'=>time(),'next'=>time()+86400*$days,
                'pinned'=>$point['id'],'id'=>$point['id'],'tables'=>$result['tables'],'files'=>$result['files']];
            self::record($data, 'probe', 'done', $point['id']);
            return 'done';
        } catch (Throwable $error) {
            $data['probe']['state'] = 'failed';
            $data['probe']['error'] = self::reason($error);
            self::record($data, 'probe', 'error', $point['id'], $data['probe']['error']);
            $this->engine->notifyFailure('probe','verify',$provider);
            return 'error';
        }
    }

    private function rotate(Cloud $cloud, array &$data, string $fresh, string $provider): void {
        $days = self::probeDays($provider);
        $pin = $data['probe']['pinned'] ?? '';
        if ($days && (($data['probe']['state'] ?? '') !== 'passed' || $data['probe']['next'] <= time()
            || !$pin || !isset($data['points'][$pin]))) return;
        $profile = $data['points'][$fresh]['profile'];
        $automatic = array_filter($data['points'], static fn($point) =>
            $point['automatic'] && $point['profile'] === $profile && $point['sha256'] !== '');
        if (count($automatic) <= $data['keep']) return;
        $ids = $cloud->run('list');
        self::check(in_array($fresh, $ids, true));
        if ($days && !in_array($pin, $ids, true)) return;
        $automatic = array_intersect_key($automatic, array_flip($ids));
        // A retry can arrive after a newer point, or share its timestamp. Never count
        // a late upload as the only remaining recent point.
        uasort($automatic, static fn($a,$b) => $b['at'] <=> $a['at']
            ?: (($b['id'] === $fresh) <=> ($a['id'] === $fresh)));
        foreach (array_slice($automatic, $data['keep'], null, true) as $id=>$point) {
            if ($id === $pin || $id === $fresh || in_array($id, array_column($data['tasks'], 'id'), true)) continue;
            // Cloud authenticates the marker, provider and exact local digest before deletion.
            $cloud->run('delete', $id, $point['sha256'], true);
            unset($data['points'][$id]);
            self::record($data, 'rotate', 'done', $id);
        }
    }

    private function download(string $provider, CloudStore $store, string $key, callable $open,
        string $id, string $digest, bool $exists): array {
        $engine = $this->engine;
        $scratch = '';
        if ($exists) {
            // Always read back and verify cloud bytes, even if a local copy already exists.
            $scratch = $this->vault . '/.cloud-check-' . bin2hex(random_bytes(16));
            self::check(mkdir($scratch, 0700), 'disk');
        }
        try {
            if ($scratch) {
                try {
                    putenv("OCN_BACKUP_DIR=$scratch");
                    $engine = $open();
                } finally {
                    putenv("OCN_BACKUP_DIR=$this->vault");
                }
            }
            // Engine imports into an empty .id stage and atomically publishes, never overwriting.
            (new Cloud($provider, $engine, $store, $key))->run('download', $id, $digest);
            $copy = array_column($engine->status()['copies'], null, 'id')[$id] ?? null;
            self::check($copy && hash_equals($copy['sha256'], $digest));
            return $copy;
        } finally {
            if ($scratch) self::clearScratch($scratch);
        }
    }

    private static function clearScratch(string $path): void {
        self::check(realpath($path) === $path && is_dir($path));
        foreach (scandir($path) as $name) {
            if ($name === '.' || $name === '..') continue;
            $file = "$path/$name";
            if (!is_link($file) && is_dir($file)) self::clearScratch($file);
            else self::check(unlink($file));
        }
        self::check(rmdir($path));
    }

    private function perform(string $provider, array &$data, array $local, array $task,
        CloudStore $store, string $key, callable $open): void {
        ['action'=>$action, 'id'=>$id, 'digest'=>$digest] = $task;
        $cloud = new Cloud($provider, $this->engine, $store, $key);
        if ($action === 'list') {
            self::scan($data, $cloud->run('list'), $local);
            return;
        }
        if ($action === 'download') {
            $copy = $this->download($provider, $store, $key, $open, $id, $digest, isset($local[$id]));
            $owned = !empty($data['points'][$id]['uploaded_here'])
                && hash_equals($data['points'][$id]['sha256'],$digest);
            $data['points'][$id] = self::point($copy, $data['points'][$id]['automatic'] ?? false) + ['uploaded_here'=>$owned];
            return;
        }
        self::check(in_array($action, ['upload','resume'], true));
        $stage = $this->base($provider) . "-$id.enc";
        if (file_exists($stage)) {
            // Only a transfer reserved by this queue in the same account can resume.
            $point = $data['partial'][$id] ?? null;
            self::check($point && hash_equals($point['sha256'], $digest));
            $action = 'resume';
        } else {
            $copy = $local[$id] ?? null;
            self::check($copy && empty($copy['parent']) && hash_equals($copy['sha256'], $digest));
            $point = self::point($copy, $task['automatic'] && $copy['automatic']);
            $data['partial'][$id] = $point;
            $this->save($provider, $data);
            $action = 'upload';
        }
        $result = $cloud->run($action, $id, $digest);
        self::check($result['state'] === 'verified');
        if (!$task['automatic']) $point['automatic'] = false;
        unset($data['partial'][$id]);
        $data['points'][$id] = $point + ['uploaded_here'=>true];
        if ($point['automatic'] && $data['enabled'] && $data['keep'] > 0) {
            try {
                $this->rotate($cloud, $data, $id, $provider);
            } catch (Throwable $e) {
                // A rotation failure must not resubmit an already verified upload.
                self::record($data, 'rotate', 'error', $id, self::reason($e));
                $this->engine->notifyFailure('rotate', self::reason($e), $provider);
            }
        }
    }

    private static function reason(Throwable $e): string {
        $reason = $e->getMessage();
        return in_array($reason, ['offline','busy','paused','quota','revoked','disk','oauth','key','path'], true)
            ? $reason : 'error';
    }

    private function suspend(string $provider, array $data): void {
        // This grant cannot recover without a new user consent. Do not keep snapshots
        // pinned indefinitely or feed the same expired grant to the scheduler.
        $data['reauthorize'] = true;
        $data['connected'] = false;
        $data['tasks'] = [];
        $this->save($provider, $data);
    }

    /** One task per tick per provider; the connection factory is invoked under the account lock. */
    public function process(string $provider, callable $connection, callable $open): string {
        self::check(PHP_SAPI === 'cli');
        return $this->lock($provider, function (array $data) use ($provider,$connection,$open) {
            $data['heartbeat'] = time();
            $task = null;
            try {
                $client = $connection($provider);
                if (!$client) {
                    // A revoked or removed grant has no owner for pending work.
                    // Exceptions opening credentials take the retry path instead.
                    if ($data['generation'] !== '') {
                        $interrupted = $data['tasks'] || $data['enabled'];
                        $data = self::initial();
                        $data['heartbeat'] = time();
                        if ($interrupted) throw new RuntimeException('revoked');
                    }
                    $this->save($provider, $data);
                    return 'offline';
                }
                [$generation,$store,$key] = $client;
                self::check($generation === 'legacy' || preg_match('/^[a-f0-9]{32}$/D', $generation) === 1);
                if ($data['generation'] !== '' && $data['generation'] !== $generation) {
                    $data = self::initial();
                    $data['heartbeat'] = time();
                    self::record($data, 'list', 'error', '', 'revoked');
                }
                $data['generation'] = $generation;
                if (isset($client[3]) && $client[3]()) {
                    if (empty($data['reauthorize'])) {
                        self::record($data, 'list', 'error', '', 'revoked');
                        $this->engine->notifyFailure('list', 'revoked', $provider);
                    }
                    $this->suspend($provider, $data);
                    return 'offline';
                }
                $data['connected'] = true;
                unset($data['reauthorize']);
                if ($data['enabled'] || $data['tasks']) {
                    $local = $this->local();
                    $this->schedule($data, $local);
                    foreach ($data['tasks'] as $index=>$candidate) {
                        if ($candidate['due'] <= time()) {
                            $task = $candidate;
                            break;
                        }
                    }
                }
                if (!$task) {
                    $trial = $this->trial($provider, $data, $store, $key);
                    $this->save($provider, $data);
                    return $trial;
                }
                self::record($data, $task['action'], 'running', $task['id']);
                $this->save($provider, $data);
                $this->perform($provider, $data, $local, $task, $store, $key, $open);
                unset($data['tasks'][$index]);
                self::record($data, $task['action'], 'done', $task['id']);
                $state = 'done';
            } catch (Throwable $e) {
                if (!$task && !isset($client)) $data['connected'] = false;
                $reason = self::reason($e);
                $state = 'error';
                if ($task) {
                    unset($data['tasks'][$index]);
                    if (in_array($reason, ['paused','busy'], true) && ++$task['attempt'] < 4) {
                        $task['due'] = time() + 60 * (1 << ($task['attempt'] - 1));
                        $data['tasks'][] = $task;
                        $state = 'queued';
                    }
                }
                $failed = $task ?? $data['tasks'][0] ?? null;
                self::record($data, $failed['action'] ?? 'list', $state, $failed['id'] ?? '', $reason);
                if ($state === 'error') $this->engine->notifyFailure($failed['action'] ?? 'list', $reason, $provider);
                if ($reason === 'revoked' && isset($client[3]) && $client[3]()) {
                    $this->suspend($provider, $data);
                    return 'error';
                }
            }
            $data['tasks'] = array_values($data['tasks']);
            $data['heartbeat'] = time();
            $this->save($provider, $data);
            return $state;
        });
    }
}
