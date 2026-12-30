<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;
use Throwable;

/** Extra UTC slots share the primary enable switch and retention policy. */
trait ScheduleRules {

    private static function select(array $input, array $fields): array {
        return array_intersect_key($input, array_flip($fields));
    }

    private static function exact(array $input, array $fields): void {
        if (count($input) !== count($fields) || array_diff(array_keys($input), $fields)) throw new RuntimeException('settings');
    }

    private static function profile(array $row): void {
        if (!in_array($row['profile'], ['full','database'], true) || !is_string($row['time'])
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $row['time'])) throw new RuntimeException('settings');
    }

    private static function decodeSettings(string $json): array {
        if (strlen($json) > 16384) throw new RuntimeException('settings');
        $input = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        self::exact($input, ['format','main','rules']);
        if ($input['format'] !== 'ocn.schedule.1' || !is_array($input['rules']) || !array_is_list($input['rules'])
            || count($input['rules']) > 12) throw new RuntimeException('settings');
        if (is_array($input['main'])) $input['main']+=['chain_span'=>1];
        $main = $input['main'];
        self::exact($main, self::MAIN_FIELDS);
        self::profile($main);
        if (!in_array($main['chain_span'],[1,3,7,14],true) || !is_int($main['daily']) || $main['daily'] < 1 || $main['daily'] > 31
            || !is_int($main['weekly']) || $main['weekly'] < 0 || $main['weekly'] > 12
            || !in_array($main['probe_days'], [0,1,7,30], true)) throw new RuntimeException('settings');
        $unique = [];
        foreach ($input['rules'] as $row) {
            self::exact($row, self::RULE_FIELDS);
            self::profile($row);
            $max = match ($row['period']) {
                'day'=>1, 'week'=>7, 'month'=>31, default=>throw new RuntimeException('settings')
            };
            if (!is_bool($row['enabled']) || !is_int($row['day']) || $row['day'] < 1 || $row['day'] > $max) {
                throw new RuntimeException('settings');
            }
            $key = self::identity($row);
            if (isset($unique[$key])) throw new RuntimeException('duplicate');
            $unique[$key] = true;
        }
        return $input;
    }

    private static function identity(array $row): string {
        return implode('/', [$row['profile'], $row['period'], $row['day'], $row['time']]);
    }

    private static function dueAfter(array $rule, int $now): int {
        $at = strtotime(gmdate('Y-m-d', $now).' '.$rule['time'].' UTC');
        switch ($rule['period']) {
            case 'day': return $at > $now ? $at : $at + 86400;
            case 'week':
                $at += 86400 * (($rule['day'] + 7 - (int)gmdate('N', $now)) % 7);
                return $at > $now ? $at : $at + 604800;
            case 'month':
                // Always calculate from day one. A short month must not shift the next month.
                $start = strtotime(gmdate('Y-m-01', $now).' '.$rule['time'].' UTC');
                for ($i=0; $i<2; $i++) {
                    $at = $start + 86400 * (min($rule['day'], (int)gmdate('t', $start)) - 1);
                    if ($at > $now) return $at;
                    $start = strtotime('first day of next month '. $rule['time'].' UTC', $start);
                }
        }
        throw new RuntimeException('settings');
    }

    private static function exportSettings(array $data): array {
        return ['format'=>'ocn.schedule.1','main'=>self::select($data, self::MAIN_FIELDS),
            'rules'=>array_map(static fn($r)=>self::select($r, self::RULE_FIELDS), $data['rules'])];
    }

    private static function info(array $data): array {
        $settings = self::exportSettings($data);
        $report = $data['report'];
        $revision = hash('sha256', json_encode([$settings,$report,$data['enabled']], JSON_THROW_ON_ERROR));
        return compact('settings','report','revision') + ['next'=>array_column($data['rules'], 'next'),
            'enabled'=>$data['enabled'], 'report_at'=>$data['report_at'], 'report_count'=>$data['report_count']];
    }

    public function rules(array $input, ?int $now = null): array {
        $now ??= time();
        $op = $input['op'] ?? '';
        if ($op === 'read') return self::info($this->read());
        if (!in_array($op, ['preview','save','import'], true)) throw new RuntimeException('settings');
        $json = html_entity_decode($input['payload'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $settings = self::decodeSettings($json);
        $digest = hash('sha256', $json);
        if ($op === 'preview') return compact('settings','digest');
        if (($input['tested'] ?? '') !== '1' || ($input['ocn_risk_ack'] ?? '') !== '1'
            || ($op === 'import' && !hash_equals($digest, $input['digest'] ?? ''))) throw new RuntimeException('permission');
        $result = $this->locked(function (array &$data) use ($op, $input, $settings, $now) {
            if (!hash_equals(self::info($data)['revision'], $input['revision'] ?? '') || isset($data['running'])
                || array_column($data['rules'], 'running')) throw new RuntimeException('busy');
            $previous = [];
            foreach ($data['rules'] as $r) $previous[self::identity($r)] = $r;
            $rows = [];
            foreach ($settings['rules'] as $row) {
                $old = $previous[self::identity($row)] ?? null;
                $next = $data['enabled'] && $row['enabled'] ? ($old['next'] ?? self::dueAfter($row, $now)) : null;
                $rows[] = $row + ['next'=>$next, 'last'=>$old['last'] ?? null];
            }
            if ($op === 'save') {
                if (!in_array($input['report'] ?? '', ['0','1'], true)) throw new RuntimeException('settings');
                $data['report'] = $input['report'] === '1';
                if ($data['report'] && !$data['report_at']) $data['report_at'] = $now;
            } else {
                // Import leaves the local master switch and external delivery preference untouched.
                $main = $settings['main'];
                if ($main['profile'] !== $data['profile'] || $main['time'] !== $data['time']) {
                    $data['next'] = $data['enabled'] ? self::dueAfter($main + ['period'=>'day'], $now) : null;
                    unset($data['busy']);
                }
                if ($main['profile'] !== $data['profile']) {
                    $data['last'] = $data['probe'] = null;
                    $data['removed'] = 0;
                    $data['kept'] = count($this->engine->automatic($main['profile']));
                }
                $data = $main + $data;
            }
            $data['rules'] = $rows;
            self::checkGuard($data['enabled'], $data['profile'], $rows);
        });
        return self::info($result);
    }

    private static function checkGuard(bool $enabled, string $profile, array $rules): void {
        $full = $profile === 'full';
        foreach ($rules as $row) if ($row['enabled'] && $row['profile'] === 'full') $full = true;
        if ($enabled && $full && (!class_exists(Writers::class, false) || !Writers::active(getenv('OCN_BACKUP_DIR')))) {
            throw new RuntimeException('guard');
        }
    }

    private static function nearest(array $data): ?int {
        if (!$data['enabled']) return null;
        $next = $data['next'];
        foreach ($data['rules'] as $row) if ($row['enabled'] && $row['next'] !== null) $next = min($next, $row['next']);
        return $next;
    }

    private function weeklyReport(array &$data, int $now): void {
        if (!$data['report'] || !$data['report_at'] || $now < $data['report_at'] + 604800) return;
        $ok = $bad = $probes = $bytes = 0;
        foreach ($data['stats'] as $item) {
            if ($item['at'] < $now - 604800 || $item['at'] > $now) continue;
            if ($item['state'] === 'done') $ok++;
            else $bad++;
            if ($item['state'] === 'done' && $item['restore_ms'] !== null) $probes++;
            $bytes += $item['bytes'] ?? 0;
        }
        require_once __DIR__.'/notify.php';
        try {
            $data['report_count'] = (new Notify())->report($now, $ok, $bad, $probes, $bytes);
        } catch (Throwable) {
            $data['report_count'] = 0;
            error_log('OCN Backup: weekly report unavailable');
        }
        $data['report_at'] = $now;
    }

    private function pointBytes(array $job): ?int {
        try {
            $path = dirname($this->path).'/'.$job['id'].'/manifest.json';
            if (!Snapshot::regularFile($path)) return null;
            $m = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            return $m['bytes'] + ($m['files']['stored_bytes'] ?? 0) + ($m['files']['index']['bytes'] ?? 0);
        } catch (Throwable) {
            return null;
        }
    }
}
