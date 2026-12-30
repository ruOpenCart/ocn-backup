<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/runtime.php';

require_once __DIR__ . '/schedule_rules.php';

final class Schedule {
    use ScheduleRules;
    private const RULE_FIELDS = ['profile','period','day','time','enabled'];
    private const MAIN_FIELDS = ['profile','time','daily','weekly','probe_days','chain_span'];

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
        // Preserve the last successful rehearsal across a later failure or a worker crash.
        // Also carry forward successful results written by older versions.
        foreach ([$data['probe'] ?? null, ...array_values($data['probes'] ?? [])] as $trial) {
            if (($trial['state'] ?? '') !== 'passed') continue;
            $profile = $trial['profile'] ?? $data['profile'];
            if (in_array($profile, ['full','database'], true)
                && ($trial['at'] ?? 0) > ($data['last_passed'][$profile]['at'] ?? 0)) {
                $data['last_passed'][$profile] = $trial;
            }
        }
        return $data + ['chain_span'=>1,'probe_days'=>0, 'probe'=>null, 'rules'=>[], 'heartbeat'=>null,
            'report'=>false, 'report_at'=>null, 'report_count'=>0, 'stats'=>[]];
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
            $before = $data;
            $work($data);
            if ($data !== $before) $this->save($data);
            return $data;
        } finally {
            fclose($file);
        }
    }

    public function configure(array $input, ?int $now = null, bool $canRestore = true): array {
        $now ??= time();
        return $this->locked(function (array &$data) use ($input, $now, $canRestore) {
            // Keep the existing rehearsal policy under the same lock as the edit.
            if (!$canRestore && (array_key_exists('probe_days', $input) || array_key_exists('chain_span',$input) || (($data['chain_span']>1 || $data['probe_days'] || $data['rules'] || $data['report'])
                && (($input['profile'] ?? '') !== $data['profile'] || ($input['enabled'] ?? '') !== ($data['enabled'] ? '1' : '0'))))) {
                throw new RuntimeException('permission');
            }
            $daily = filter_var($input['daily'] ?? '', FILTER_VALIDATE_INT);
            $weekly = filter_var($input['weekly'] ?? '', FILTER_VALIDATE_INT);
            $span=filter_var($input['chain_span']??$data['chain_span'],FILTER_VALIDATE_INT);
            if (!in_array($span,[1,3,7,14],true)) throw new RuntimeException('schedule');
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
            self::checkGuard($enabled, $profile, $data['rules']);
            if ($enabled !== $data['enabled']) {
                $data['heartbeat'] = null;
                foreach ($data['rules'] as &$row) {
                    $row['next'] = $enabled && $row['enabled'] ? self::dueAfter($row, $now) : null;
                    unset($row['busy'], $row['running']);
                }
                unset($row);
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
            $data['chain_span']=$span;
            $data['probe_days'] = $interval;
            $data['kept'] = count($this->engine->automatic($profile));
            $data = compact('enabled', 'time', 'profile', 'daily', 'weekly') + $data;
        });
    }

    public function budget(array $input): array {
        $mode = $input['mode'] ?? '';
        $override = $this->engine->storageLimit();
        if ($mode === 'read') return ['limits'=>$this->read()['limits'] ?? [], 'override'=>$override];
        $profile = $input['profile'] ?? '';
        $raw = $input['limit_mib'] ?? '';
        $saved = $mode === 'save';
        if (!in_array($mode, ['preview','save'], true) || !in_array($profile, ['database','full'], true)
            || !is_string($raw) || !preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $raw)
            || ($saved && ($override || ($input['tested'] ?? '') !== '1' || ($input['ocn_risk_ack'] ?? '') !== '1'
                || !is_string($input['token'] ?? null)))) throw new RuntimeException('schedule');

        $bytes = (int)$raw * 1048576;
        // The callback receives a copy so locked() won't write it again after releasing the vault lock.
        $this->locked(function (array $data) use ($input, $saved, $profile, $bytes, &$result) {
            if (isset($data['running']) || array_column($data['rules'], 'running')) throw new RuntimeException('busy');
            $result = $this->engine->inspectRotation($profile, $data['daily'], $data['weekly'], $bytes,
                function (array $plan, string $revision) use ($input, $saved, $data, $profile, $bytes) {
                    $token = hash('sha256', json_encode([$revision, $profile, $bytes, self::info($data)['revision'],
                        $data['limits'] ?? [], $data['limit_revision'] ?? null], JSON_THROW_ON_ERROR));
                    if ($saved) {
                        if (!hash_equals($token, $input['token'])) throw new RuntimeException('busy');
                        $data['limits'][$profile] = $bytes;
                        $data['limit_revision'] = bin2hex(random_bytes(16));
                        $this->save($data);
                    }
                    return $plan + compact('token', 'saved');
                });
        });
        return $result;
    }

    public function acknowledge(): array {
        return $this->locked(static function (array &$data) {
            $data['alerts'] = [];
        });
    }

    public function status(?int $now = null): array {
        $now ??= time();
        $data = $this->read();
        $data['nearest'] = self::nearest($data);
        $data['cron_state'] = match (true) {
            !$data['enabled'] => 'off',
            $now >= $data['nearest'] + 300 => 'late',
            $data['heartbeat'] === null => 'waiting',
            $data['heartbeat'] + 300 <= $now => 'late',
            default => 'ok'
        };
        if ($data['enabled'] && $now >= $data['nearest'] + 300 && !isset($data['busy'])) {
            array_unshift($data['alerts'], ['code' => 'late', 'at' => $data['nearest'],
                'count' => $data['nearest'] === $data['next'] ? 1 + intdiv($now - $data['next'], 86400) : 1]);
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

    // The oldest due slot runs first. One captured point at most per tick.
    public function tick(?int $now = null): array {
        $now ??= time();
        $state = $this->read();
        if (!$state['enabled']) return $state;
        return $this->locked(function (array &$data) use ($now) {
            if (!$data['enabled']) return;
            // We own the non-blocking schedule lock. A saved running probe lost its worker.
            if (($data['probe']['state'] ?? '') === 'running') {
                $data['probe']['state'] = 'failed';
                $data['probe']['reason'] = 'interrupted';
                $data['probes'][$data['probe']['profile']] = $data['probe'];
                $last = array_key_last($data['stats']);
                if ($last !== null) $data['stats'][$last]['state'] = 'probe_failed';
                $this->alert($data, 'probe', $now);
                $this->save($data);
            }
            if (!$data['heartbeat'] || $data['heartbeat'] + 60 <= $now || $now < $data['heartbeat']) {
                $data['heartbeat'] = $now;
            }
            $this->weeklyReport($data, $now);
            $due = self::nearest($data);
            if ($due > $now) return;
            if ($data['next'] === $due) {
                $slot =& $data;
            } else {
                foreach ($data['rules'] as $i=>$row) {
                    if ($row['next'] === $due && $row['enabled']) {
                        $slot =& $data['rules'][$i];
                        break;
                    }
                }
            }
            $profile = $slot['profile'];
            $stamp = $slot['running'] ?? $now;
            $startedAt = hrtime(true);
            try {
                $job = $this->engine->scheduled($profile, function (string $id) use (&$data, &$slot, $stamp) {
                    $slot['running'] = $stamp;
                    $this->save($data);
                }, $stamp, $profile==='full'?$data['chain_span']:1);
                if ($job['state'] !== 'done') throw new RuntimeException('failed');
            } catch (Throwable $e) {
                if ($e->getMessage() === 'busy') {
                    if (!isset($slot['busy'])) {
                        $slot['busy'] = true;
                        $this->alert($data, 'busy', $now);
                    }
                    return;
                }
                $job = null;
                $this->alert($data, 'failed', $now);
            }

            $elapsed = intdiv(hrtime(true) - $startedAt, 1000000);
            $data['stats'][] = ['profile'=>$profile, 'at'=>$stamp, 'state'=>$job ? 'done' : 'failed',
                'bytes'=>$job ? $this->pointBytes($job) : null, 'backup_ms'=>$elapsed, 'restore_ms'=>null];
            $data['stats'] = array_slice($data['stats'], -128);
            $index = array_key_last($data['stats']);
            $missed = match ($slot['period'] ?? 'day') {
                'day' => intdiv($now - $due, 86400),
                'week' => intdiv($now - $due, 604800),
                'month' => max(0, ((int)gmdate('Y',$now) - (int)gmdate('Y',$due)) * 12
                    + (int)gmdate('n',$now) - (int)gmdate('n',$due)
                    - (gmdate('Y-m', self::dueAfter($slot,$now)) === gmdate('Y-m',$now) ? 1 : 0))
            };
            if ($missed) $this->alert($data, 'missed', $now, $missed);
            elseif ($now - $due >= 300) $this->alert($data, 'late', $now);
            $slot['next'] = isset($slot['period']) ? self::dueAfter($slot, $now) : $due + ($missed + 1) * 86400;
            unset($slot['running'], $slot['busy']);
            $slot['removed'] = 0;
            unset($slot['storage']);
            if ($job) {
                $slot['last'] = $stamp;
                $slot['kept'] = count($this->engine->automatic($profile));
                $previous = ($data['probe']['profile'] ?? $data['profile']) === $profile
                    ? $data['probe'] : ($data['probes'][$profile] ?? null);
                if ($data['probe_days'] && (($previous['state'] ?? '') !== 'passed'
                    || ($profile === 'full' && !in_array(getenv('OCN_PROBE_STOREFRONT'),[false,'','0'],true)
                        && ($previous['storefront'] ?? '') !== 'passed')
                    || $now >= $previous['at'] + $data['probe_days'] * 86400)) {
                    $data['probe'] = ['state'=>'running', 'at'=>$now,'id'=>$job['id'],'profile'=>$profile];
                    $data['probes'][$profile] = $data['probe'];
                    $this->save($data);
                    $trialAt = hrtime(true);
                    $report = [];
                    try {
                        $details = $this->engine->rehearse($job,$report);
                        $data['probe'] = ['state'=>'passed','at'=>$now,'profile'=>$profile] + $details;
                        $data['pinned'][$profile] = $job['id'];
                    } catch (Throwable $error) {
                        $report['reason'] = match ($error->getMessage()) {
                            'disk','busy','timeout','cleanup' => $error->getMessage(),
                            'clone_catalog'=>'catalog', 'clone_admin'=>'admin', 'clone_search'=>'search',
                            'drill_user','drill_grants'=>'account',
                            'clone_schema','clone_edition','seed_used','seed_documents'=>'seed',
                            default => $error instanceof \mysqli_sql_exception && in_array($error->getCode(),[1044,1045,1142,1143],true)
                                ? 'account' : ($report['reason'] ?? 'integrity')
                        };
                        $data['probe']['state'] = 'failed';
                        $data['stats'][$index]['state'] = 'probe_failed';
                        $this->alert($data, 'probe', $now);
                    } finally {
                        $data['probe'] += $report;
                        $data['probe']['duration_ms'] = intdiv(hrtime(true) - $trialAt, 1000000);
                        $data['stats'][$index]['restore_ms'] = $data['probe']['duration_ms'];
                        $data['probes'][$profile] = $data['probe'];
                        if ($data['probe']['state'] === 'passed') $data['last_passed'][$profile] = $data['probe'];
                        $this->save($data);
                    }
                    if ($data['probe']['state'] !== 'passed') return;
                }
                try {
                    $points = $this->engine->automatic($profile);
                    $slot['kept'] = count($points);
                    $result = $this->engine->rotate($points, $data['daily'], $data['weekly'], $data['limits'][$profile] ?? 0);
                    $slot['kept'] = count($result['kept']);
                    $slot['removed'] = count($result['removed']);
                    if (isset($result['storage'])) {
                        $slot['storage'] = $result['storage'];
                        if (!$slot['storage']['met']) $this->alert($data, 'rotation', $now);
                    }
                } catch (Throwable) {
                    $this->alert($data, 'rotation', $now);
                }
            }
        }, true);
    }
}
