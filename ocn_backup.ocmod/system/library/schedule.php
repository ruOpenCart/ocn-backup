<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/runtime.php';

final class Schedule {
    private string $path;

    public function __construct(private Engine $engine, private ?\Closure $notify = null) {
        $this->path = getenv('OCN_BACKUP_DIR') . '/.schedule';
    }

    private function read(): array {
        $file = $this->path . '.json';
        if (is_link($file) || (file_exists($file) && !Snapshot::regularFile($file))) {
            throw new RuntimeException('schedule');
        }
        $data = is_file($file) ? json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR) : [
            'enabled' => false, 'time' => '03:00', 'profile' => 'database', 'daily' => 7, 'weekly' => 4,
            'next' => null, 'last' => null, 'kept' => 0, 'removed' => 0, 'alerts' => []
        ];
        return $data + ['probe_days'=>0, 'probe'=>null];
    }

    private function save(array $data): void {
        $raw = json_encode($data, JSON_THROW_ON_ERROR);
        $tmp = $this->path . '.' . bin2hex(random_bytes(8));
        $file = fopen($tmp, 'xb');
        try {
            if (!$file || fwrite($file, $raw) !== strlen($raw) || !fsync($file)
                || !rename($tmp, $this->path . '.json')) {
                throw new RuntimeException('schedule');
            }
        } finally {
            if ($file) {
                fclose($file);
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
    }

    private function locked(callable $work, bool $skip = false): array {
        $path = $this->path . '.lock';
        if (is_link($path) || (file_exists($path) && !Snapshot::regularFile($path)) || !($file = fopen($path, 'c'))) {
            throw new RuntimeException('schedule');
        }
        try {
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                if ($skip) {
                    return $this->read();
                }
                throw new RuntimeException('busy');
            }
            $data = $this->read();
            $work($data);
            $this->save($data);
            return $data;
        } finally {
            fclose($file);
        }
    }

    public function configure(array $input, ?int $now = null, bool $canRestore = true): array {
        $now ??= time();
        return $this->locked(function (array &$data) use ($input, $now, $canRestore) {
            // Keep the existing rehearsal policy under the same lock as the edit.
            if (!$canRestore && (array_key_exists('probe_days', $input) || ($data['probe_days']
                && (($input['profile'] ?? '') !== $data['profile'] || ($input['enabled'] ?? '') !== ($data['enabled'] ? '1' : '0'))))) {
                throw new RuntimeException('permission');
            }
            $daily = filter_var($input['daily'] ?? '', FILTER_VALIDATE_INT);
            $weekly = filter_var($input['weekly'] ?? '', FILTER_VALIDATE_INT);
            $interval = filter_var($input['probe_days'] ?? $data['probe_days'], FILTER_VALIDATE_INT);
            $time = $input['time'] ?? '';
            $profile = $input['profile'] ?? '';
            $enabled = ($input['enabled'] ?? '') === '1';
            if (!in_array($input['enabled'] ?? '', ['0','1'], true)
                || ($enabled && ($input['tested'] ?? '') !== '1')
                || !in_array($interval, [0,1,7,30], true)
                || !in_array($profile, ['database','full'], true)
                || !is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
                || !$daily || $daily < 1 || $daily > 31 || $weekly === false || $weekly < 0 || $weekly > 12) {
                throw new RuntimeException('schedule');
            }
            if ($enabled && $profile === 'full' && (!class_exists(Writers::class, false)
                || !Writers::active(getenv('OCN_BACKUP_DIR')))) {
                throw new RuntimeException('guard');
            }
            if (!$enabled || !$data['enabled'] || $time !== $data['time'] || $profile !== $data['profile']) {
                $due = strtotime(gmdate('Y-m-d', $now) . ' ' . $time . ' UTC');
                $data['next'] = $enabled ? $due + ($due <= $now ? 86400 : 0) : null;
                unset($data['busy'], $data['running']);
            }
            if ($profile !== $data['profile']) {
                $data['last'] = null;
                $data['removed'] = 0;
                $data['probe'] = null;
            }
            $data['probe_days'] = $interval;
            $data['kept'] = count($this->engine->automatic($profile));
            $data = compact('enabled', 'time', 'profile', 'daily', 'weekly') + $data;
        });
    }

    public function acknowledge(): array {
        return $this->locked(static function (array &$data) {
            $data['alerts'] = [];
        });
    }

    public function status(?int $now = null): array {
        $now ??= time();
        $data = $this->read();
        if ($data['enabled'] && $now >= $data['next'] + 300 && !isset($data['busy'])) {
            array_unshift($data['alerts'], ['code' => 'late', 'at' => $data['next'],
                'count' => 1 + intdiv($now - $data['next'], 86400)]);
        }
        return $data;
    }

    private function alert(array &$data, string $code, int $at, int $count = 1): void {
        array_unshift($data['alerts'], compact('code', 'at', 'count'));
        $data['alerts'] = array_slice($data['alerts'], 0, 30);
        require_once __DIR__ . '/notify.php';
        Notify::signal($code === 'probe' ? 'probe' : 'schedule', $code);
        if ($this->notify) {
            try {
                ($this->notify)($code, $count);
            } catch (Throwable) {
                error_log('OCN Backup: notification unavailable');
            }
        }
    }

    // One outstanding slot. Never label today's data as a copy of a missed day.
    public function tick(?int $now = null): array {
        $now ??= time();
        $state = $this->read();
        if (!$state['enabled'] || $state['next'] > $now) {
            return $state;
        }
        return $this->locked(function (array &$data) use ($now) {
            if (!$data['enabled'] || $data['next'] > $now) {
                return;
            }
            $profile = $data['profile'];
            $stamp = $data['running'] ?? $now;
            try {
                $job = $this->engine->scheduled($profile, function (string $id) use (&$data, $stamp) {
                    $data['running'] = $stamp;
                    $this->save($data);
                }, $stamp);
                if ($job['state'] !== 'done') {
                    throw new RuntimeException('failed');
                }
            } catch (Throwable $e) {
                if ($e->getMessage() === 'busy') {
                    if (!isset($data['busy'])) {
                        $data['busy'] = true;
                        $this->alert($data, 'busy', $now);
                    }
                    return;
                }
                $job = null;
                $this->alert($data, 'failed', $now);
            }
            $missed = intdiv($now - $data['next'], 86400);
            if ($missed) {
                $this->alert($data, 'missed', $now, $missed);
            } elseif ($now - $data['next'] >= 300) {
                $this->alert($data, 'late', $now);
            }
            $data['next'] += ($missed + 1) * 86400;
            unset($data['running'], $data['busy']);
            $data['removed'] = 0;
            if ($job) {
                $data['last'] = $stamp;
                $data['kept'] = count($this->engine->automatic($profile));
                $previous = $data['probe'];
                if ($data['probe_days'] && (($previous['state'] ?? '') !== 'passed'
                    || $now >= $previous['at'] + $data['probe_days'] * 86400)) {
                    $data['probe'] = ['state'=>'running', 'at'=>$now, 'id'=>$job['id']];
                    $this->save($data);
                    try {
                        $details = $this->engine->rehearse($job);
                        $data['probe'] = ['state'=>'passed','at'=>$now] + $details;
                        $data['pinned'][$profile] = $job['id'];
                        $this->save($data);
                    } catch (Throwable) {
                        $data['probe']['state'] = 'failed';
                        $this->alert($data, 'probe', $now);
                        return;
                    }
                }
                try {
                    $points = $this->engine->automatic($profile);
                    $data['kept'] = count($points);
                    $result = $this->engine->rotate($points, $data['daily'], $data['weekly']);
                    $data['kept'] = count($result['kept']);
                    $data['removed'] = count($result['removed']);
                } catch (Throwable) {
                    $this->alert($data, 'rotation', $now);
                }
            }
        }, true);
    }
}
