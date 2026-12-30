<?php
declare(strict_types=1);

namespace OcnBackup;

use Throwable;

trait Retention {
    // Constant number of filesystem lookups for final HTTP confirmation. The
    // worker still verifies every file and SQL byte before signing off.
    public function pointStamp(string $id, string $digest): string {
        $this->validateId($id);
        return $this->locked(function () use ($id, $digest) {
            $meta = $this->metadata($id);
            $this->requireTrue(hash_equals($meta['sha256'], $digest) && isset($meta['files']['index']));
            $dir = "$this->vault/$id";
            $this->requireTrue(realpath("$dir/files") === "$dir/files" && is_dir("$dir/files"));
            $paths = ['data.sql'=>$meta['bytes'], 'files.ndjson'=>$meta['files']['index']['bytes']];
            $pack = 'files/' . ImagePack::name();
            if (file_exists("$dir/$pack") || is_link("$dir/$pack")) $paths[$pack] = null;
            $stamp = [];
            foreach ($paths + ['files'=>null] as $name=>$expected) {
                $path = "$dir/$name";
                $this->requireTrue($name === 'files' || Snapshot::regularFile($path));
                $stat = stat($path);
                $this->requireTrue($expected === null || $expected === $stat['size']);
                $stamp[$name] = array_intersect_key($stat,array_flip(['dev','ino','size','mtime','ctime']));
                if ($name !== 'files' && $stat['size'] <= 4194304) {
                    $stamp[$name]['sha256'] = hash_file('sha256',$path);
                }
            }
            return hash('sha256',json_encode($stamp,JSON_THROW_ON_ERROR));
        });
    }

    // Optional local interface for an updater. No access to SQL or paths in the reply.
    public function verifyUpdate(string $id, string $digest): array {
        return $this->action($id, 'verify', function () use ($id, $digest) {
            $meta = $this->verifiedPoint($id, null);
            $this->requireTrue(hash_equals($meta['sha256'], $digest) && $this->compatible($meta)
                && $meta['prefix'] === $this->prefix && $meta['structure'] && $meta['data']
                && in_array($meta['profile'], ['update','full'], true)
                && $meta['consistency'] === 'frozen' && !empty($meta['files']['count'])
                && !empty($meta['tables']));
            return ['id' => $id, 'sha256' => $digest, 'profile' => $meta['profile'],
                'opencart' => $meta['opencart'], 'verified' => true];
        });
    }

    // Only chain scheduled full-store points of this installation. Remote
    // destinations require standalone archives, as do safety and update jobs.
    private function automaticParent(int $span): string {
        require_once __DIR__.'/destinations.php';
        if ($span<2 || Destinations::selected($this->vault)) return '';
        $points=array_reverse($this->automatic('full'),true);
        if (!$points) return '';
        arsort($points,SORT_NUMERIC);
        $candidate=$id=array_key_first($points);
        for ($depth=1;$depth<$span;$depth++) {
            if (!isset($points[$id])) return '';
            $meta=$this->metadata($id);
            if (!$this->compatible($meta) || $meta['consistency']!=='frozen' || empty($meta['files']['groups'])) return '';
            $id=$meta['files']['parent']??'';
            if ($id==='') return $candidate;
        }
        return '';
    }

    public function scheduled(string $profile, callable $started, ?int $timestamp = null, int $span = 1): array {
        $timestamp ??= time();
        $this->requireTrue(in_array($profile, ['database', 'full'], true) && $timestamp >= 0);
        $this->requireTrue(in_array($span,[1,3,7,14],true));
        $job = $this->begin($profile, [], ['chain_span'=>$span], $timestamp);
        try {
            $started($job['id']);
        } catch (Throwable $error) {
            $this->locked(function () use ($job) {
                if ($job['state'] === 'pending' && $this->load('job.json') === $job) {
                    $job['state'] = 'failed';
                    $job['error'] = 'snapshot';
                    $this->checkpoint($job);
                    $this->log($job['id'], 'create', 'error');
                }
            });
            throw $error;
        }
        while (!in_array($job['state'], ['done', 'failed'], true)) {
            $job = $this->step($job['id'], $job['cursor']);
        }
        $this->requireTrue($job['state'] === 'done');
        return $job;
    }

    // Updated under the publication lock, including when a different worker resumes the job.
    private function registerAutomatic(array $job): void {
        $index = $this->load('.automatic.json') ?? [];
        $index[$job['id']] = [
            'profile' => $job['profile'], 'timestamp' => $job['automatic'],
            'sha256' => $job['sha256'], 'prefix' => $job['prefix']
        ];
        $this->save('.automatic.json', $index);
    }

    public function automatic(string $profile): array {
        $this->requireTrue(in_array($profile, ['database', 'full'], true));
        $points = [];
        foreach ($this->load('.automatic.json') ?? [] as $id => $entry) {
            $this->validateId($id);
            if ($entry['profile'] === $profile && $entry['prefix'] === $this->prefix && is_dir("$this->vault/$id")) {
                $points[$id] = $entry['timestamp'];
            }
        }
        return $points;
    }

    private function cloudPending(string $id): bool {
        require_once __DIR__ . '/destinations.php';
        if (Destinations::pending($this->vault, $id)) return true;
        if (!in_array(getenv('OCN_CLOUD_MODE'), ['live', 'mock'], true)) return false;
        require_once __DIR__ . '/cloud_queue.php';
        return (new CloudQueue($this))->pending($id);
    }

    private function removePoint(string $id, array &$index): void {
        $this->requireTrue(!$this->cloudPending($id), 'busy');
        $stage = "$this->vault/.$id";
        $this->requireTrue(!file_exists($stage) && !is_link($stage) && rename("$this->vault/$id", $stage));
        $this->clearStage($id);
        if (isset($index[$id])) {
            unset($index[$id]);
            $this->save('.automatic.json', $index);
        }
    }

    private function verifiedPoint(string $id, ?array $entry, bool $staged = false): array {
        $meta = $this->metadata($id, $staged);
        if ($entry !== null) {
            $this->requireTrue(hash_equals($entry['sha256'], $meta['sha256'])
                && $entry['profile'] === $meta['profile'] && $entry['prefix'] === $meta['prefix']
                && $meta['structure'] && $meta['data'] && count($meta['tables']) > 0
                && in_array($meta['consistency'], ['innodb-data-only', 'frozen'], true));
        }
        $dir = $this->vault . '/' . ($staged ? '.' : '') . $id;
        $this->requireTrue(hash_equals($meta['sql_sha256'], hash_file('sha256', "$dir/data.sql")));
        Snapshot::verifyExtras($dir, $meta);
        $expected = ['.', '..', 'manifest.json', 'data.sql', ...array_keys($meta['extras'] ?? [])];
        if (!empty($meta['files'])) {
            $this->files()->verify($id, $meta['files'], $staged);
            $expected[] = 'files';
            if (isset($meta['files']['index'])) $expected[] = 'files.ndjson';
        }
        $this->requireTrue(!array_diff(scandir($dir), $expected));
        return $meta;
    }

    private function compatible(array $meta): bool {
        return Snapshot::compatible($meta['package'], $this->version) && $meta['server'] === $this->db->server_info;
    }

    private function lastTested(string $profile): ?string {
        $schedule = $this->load('.schedule.json');
        return !empty($schedule['probe_days']) ? ($schedule['pinned'][$profile] ?? null) : null;
    }

    private function protectLast(string $id, array $index): void {
        $entry = $index[$id];
        $this->requireTrue($this->lastTested($entry['profile']) !== $id, 'last');
        foreach ($index as $other => $candidate) {
            $this->validateId($other);
            if ($other !== $id && $candidate['profile'] === $entry['profile']
                && $candidate['prefix'] === $entry['prefix'] && is_dir("$this->vault/$other")
                && $this->compatible($this->verifiedPoint($other, $candidate))) {
                return;
            }
        }
        $this->requireTrue(false, 'last');
    }

    public function storageLimit(): int {
        $raw = (string)getenv('OCN_BACKUP_LIMIT_BYTES');
        if ($raw === '' || $raw === '0') return 0;
        $limit = (int)$raw;
        $this->requireTrue($limit > 0 && (string)$limit === $raw
            && getenv('OCN_BACKUP_LIMIT_CONFIRM') === 'tested-independent-copy-accept-deletion', 'rotation');
        return $limit;
    }

    // The calendar has already selected its deletions. Only unprotected leaves of
    // this profile can free more space. A child in any other set blocks its parent.
    private function trimToLimit(int $limit, array $points, array $protected, array $parents,
                                 array $sizes, array &$removed): array {
        $expired = array_fill_keys($removed, true);
        $bytes = array_sum(array_diff_key($sizes, $expired));
        $this->requireTrue(is_int($bytes) && $bytes >= 0, 'rotation');
        $remaining = $bytes;
        $children = array_count_values(array_diff_key($parents, $expired));
        $candidates = array_diff_key(array_flip(array_keys($points)), $protected, $expired);
        $leaves = new \SplPriorityQueue();
        foreach ($candidates as $id => $priority) {
            // Points are newest first, hence the largest index is oldest.
            if (empty($children[$id])) $leaves->insert($id, $priority);
        }
        $extra = [];
        while ($remaining > $limit && !$leaves->isEmpty()) {
            $id = $leaves->extract();
            $extra[] = $id;
            $remaining -= $sizes[$id];
            $parent = $parents[$id] ?? null;
            if ($parent && --$children[$parent] === 0 && isset($candidates[$parent])) {
                $leaves->insert($parent, $candidates[$parent]);
            }
        }
        // If the target is impossible, do not sacrifice additional restore dates.
        $met = $remaining <= $limit;
        if ($met) {
            $removed = array_merge($removed, $extra);
            $bytes = $remaining;
        }
        return compact('limit', 'bytes', 'met');
    }

    public function rotate(array $points, int $daily, int $weekly, int $budget = 0): array {
        return $this->rotation($points, $daily, $weekly, $budget);
    }

    // Resolve the profile under the vault lock. Hold it through the schedule revision check and save.
    public function inspectRotation(string $profile, int $daily, int $weekly, int $budget, callable $review): array {
        return $this->rotation($profile, $daily, $weekly, $budget, $review);
    }

    private function rotation(array|string $points, int $daily, int $weekly, int $budget, ?callable $review = null): array {
        $this->requireTrue($daily >= 0 && $weekly >= 0 && $budget >= 0);
        return $this->locked(function () use ($points, $daily, $weekly, $budget, $review) {
            if (is_string($points)) $points = $this->automatic($points);
            $limit = $this->storageLimit() ?: $budget;
            $digests = [];
            $job = $this->load('job.json');
            $this->requireTrue(!$job || in_array($job['state'], ['done', 'failed'], true), 'busy');
            $index = $this->load('.automatic.json') ?? [];
            $profile = null;
            foreach ($points as $id => $stamp) {
                $this->validateId($id);
                if (!file_exists("$this->vault/$id") && !is_link("$this->vault/$id")) {
                    unset($points[$id]);
                    continue;
                }
                $this->requireTrue(isset($index[$id]) && is_int($stamp) && $index[$id]['timestamp'] === $stamp
                    && $index[$id]['prefix'] === $this->prefix);
                $profile ??= $index[$id]['profile'];
                $this->requireTrue($index[$id]['profile'] === $profile);
            }
            // Later publications win ties. Keep the union of UTC dates and ISO weeks.
            $points = array_reverse($points, true);
            arsort($points, SORT_NUMERIC);
            $days = $weeks = $calendar = $parents = $sizes = [];
            $keep = $this->holds();
            foreach ($this->recycled() as $item) {
                if ($item['parent']) $keep[$item['parent']] = true;
            }
            if ($profile && ($tested = $this->lastTested($profile))) $keep[$tested] = true;
            foreach ($points as $id => $stamp) {
                $day = gmdate('Y-m-d', $stamp);
                $week = gmdate('o-W', $stamp);
                if (count($days) < $daily && !isset($days[$day])) {
                    $days[$day] = $calendar[$id] = true;
                }
                if (count($weeks) < $weekly && !isset($weeks[$week])) {
                    $weeks[$week] = $calendar[$id] = true;
                }
            }
            // Preflight the whole vault before the first rename, including manual descendants.
            $rescue = $this->load('.rescue.json');
            $keep[$rescue['id'] ?? ''] = $keep[$rescue['checkpointId'] ?? ''] = true;
            $usable = [];
            foreach (scandir($this->vault) as $id) {
                if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
                    continue;
                }
                $meta = $this->verifiedPoint($id, $index[$id] ?? null);
                if ($limit || $review) {
                    if ($review) $digests[$id] = $meta['sha256'];
                    $manifest = filesize("$this->vault/$id/manifest.json");
                    $this->requireTrue($manifest !== false && $manifest > 0);
                    $sizes[$id] = $manifest + $this->size($meta);
                }
                if (isset($points[$id])) {
                    if ($this->cloudPending($id)) $keep[$id] = true;
                    if ($this->compatible($meta)) {
                        $usable[$id] = true;
                    }
                    $stage = "$this->vault/.$id";
                    $this->requireTrue(!file_exists($stage) && !is_link($stage));
                }
                if (!empty($meta['files']['parent'])) {
                    $parents[$id] = $meta['files']['parent'];
                }
            }
            if ($points) {
                $available = array_intersect_key($points, $usable);
                $this->requireTrue((bool)$available, 'last');
                $keep[array_key_first($available)] = true;
            }
            // Count every live child, including manual points and other profiles.
            // Release a parent only after all its expired children have been selected.
            $eligible=array_diff_key($points,$keep,$calendar);
            $children=array_count_values($parents);
            $removed=array_keys(array_diff_key($eligible,$children));
            for ($i=0;$i<count($removed);++$i) {
                $parent=$parents[$removed[$i]]??null;
                if ($parent && --$children[$parent]===0 && isset($eligible[$parent])) $removed[]=$parent;
            }
            $result = [];
            if ($limit) {
                $this->requireTrue(!array_diff_key($points, $sizes));
                $result['storage'] = $this->trimToLimit($limit, $points, $keep, $parents, $sizes, $removed);
            }
            $kept = array_keys(array_diff_key($points, array_flip($removed)));
            if ($review) {
                $total = array_sum($sizes);
                $bytes = array_sum(array_diff_key($sizes, array_flip($removed)));
                $met = !$limit || $bytes <= $limit;
                $revision = hash('sha256', json_encode([$digests, $points, $keep, $removed, $limit], JSON_THROW_ON_ERROR));
                $candidates = [];
                foreach ($removed as $id) {
                    $candidates[] = ['id'=>$id, 'at'=>$points[$id], 'bytes'=>$sizes[$id]];
                }
                return $review(compact('total', 'bytes', 'met', 'limit', 'removed', 'candidates'), $revision);
            }
            foreach ($removed as $id) {
                $this->removePoint($id, $index);
                $this->log($id, 'delete');
            }
            if ($removed) $this->recordUsage();
            return compact('removed', 'kept') + $result;
        });
    }
}
