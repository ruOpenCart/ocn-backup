<?php
declare(strict_types=1);

namespace OcnBackup;

require_once __DIR__.'/control_file.php';

// Per private shop vault. This summary is never an authorisation or a recovery receipt.
final class RestoreHistory {
    private const FILE = '/.restore-history.json';
    private const TYPES = ['product','category','order','customer','manufacturer','information','setting','file','trial','scheduled','switch','rollback'];
    private const STATES = ['unknown','applied','undone','unchanged','blocked','failed','passed'];
    private const LIMIT = 100;
    private const TTL = 90 * 86400;

    private static function clean(mixed $row, int $now): ?array {
        if (!is_array($row) || !is_int($row['at'] ?? null) || $row['at'] < $now-self::TTL || $row['at'] > $now
            || !is_string($row['point'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$row['point'])
            || !in_array($row['type'] ?? null,self::TYPES,true) || !in_array($row['state'] ?? null,self::STATES,true)
            || !is_bool($row['reverse'] ?? null)) return null;
        $until = $row['until'] ?? null;
        if (!is_int($until) || $row['state'] !== 'applied' || $row['reverse'] || $until <= $row['at']
            || $until > $row['at']+300) $until = null;
        return ['point'=>$row['point'],'type'=>$row['type'],'reverse'=>$row['reverse'],
            'at'=>$row['at'],'state'=>$row['state'],'until'=>$until];
    }

    private static function read(string $path, int $now): array {
        if (!is_link($path) && !file_exists($path)) return [];
        $stream = ControlFile::open($path,'rb');
        try {
            $data = stream_get_contents($stream,65537);
            if (strlen($data)>65536) throw new \RuntimeException('size');
            $rows = json_decode($data,true,8,JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows)) throw new \RuntimeException('history');
            $safe = [];
            foreach ($rows as $row) {
                if ($record = self::clean($row,$now)) $safe[] = $record;
                if (count($safe) === self::LIMIT) break;
            }
            return $safe;
        } finally {
            fclose($stream);
        }
    }

    public static function record(string $vault, string $point, string $type, string $state,
        bool $reverse = false, ?int $until = null, bool $resolve = false): void {
        // History I/O must never cause a second COMMIT, undo or release switch.
        try {
            $path = $vault.self::FILE;
            $lock = ControlFile::open($path.'.lock','c');
            try {
                if (!flock($lock,LOCK_EX)) throw new \RuntimeException('lock');
                $at = time();
                $rows = self::read($path,$at);
                if ($resolve) {
                    foreach ($rows as $i=>$row) {
                        if ($row['point']!==$point || $row['type']!==$type || $row['reverse']!==$reverse) continue;
                        if ($row['state']!=='unknown') return;
                        if ($until === null) $at = $row['at'];
                        $index = $i;
                        break;
                    }
                    if (!isset($index)) return;
                }
                $entry = self::clean(compact('point','type','at','state','reverse','until'),time());
                if (!$entry) throw new \RuntimeException('entry');
                if ($resolve) $rows[$index]=$entry;
                else array_unshift($rows,$entry);
                $json = json_encode(array_slice($rows,0,self::LIMIT),JSON_THROW_ON_ERROR);
                $tmp = $path.'.'.bin2hex(random_bytes(8));
                $out = fopen($tmp,'xb');
                try {
                    if (!chmod($tmp,0600) || fwrite($out,$json)!==strlen($json) || !fsync($out)) {
                        throw new \RuntimeException('disk');
                    }
                } finally {
                    fclose($out);
                }
                if (!rename($tmp,$path)) throw new \RuntimeException('rename');
            } finally {
                fclose($lock);
                if (isset($tmp) && is_file($tmp)) unlink($tmp);
            }
        } catch (\Throwable) {
            error_log('OCN Backup: restore history unavailable');
        }
    }

    public static function report(string $vault, ?string $activePoint, ?int $activeUntil): array {
        $now = time();
        $rows = self::read($vault.self::FILE,$now);
        $reversed = [];
        foreach ($rows as &$row) {
            $point = $row['point'];
            if ($row['state']==='undone') $reversed[$point]=true;
            $row['window'] = match (true) {
                $row['state']!=='applied' => 'none',
                isset($reversed[$point]) => 'reversed',
                !$row['until'] => 'none',
                $row['until'] <= $now => 'expired',
                $activePoint === $point && $activeUntil === $row['until'] => 'open',
                default => 'closed'
            };
            $row['point'] = substr($point,0,12);
        }
        unset($row);
        return ['now'=>$now,'rows'=>$rows];
    }
}
