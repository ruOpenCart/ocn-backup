<?php
declare(strict_types=1);
namespace OcnBackup;

/** No SQL is executed, and only table names, counts and change kinds leave the reader. */
final class SnapshotCatalog {
    private static function check(bool $ok): void {
        if (!$ok) throw new \RuntimeException('snapshot');
    }

    public static function inspect(string $dir, array $meta, string $prefix): array {
        self::check($meta['prefix'] === $prefix && is_array($meta['tables']) && $meta['tables'] !== []);
        Snapshot::verifyExtras($dir, $meta);
        $sql = ControlFile::open("$dir/data.sql", 'rb');
        $all = hash_init('sha256');
        $result = [];
        try {
            foreach ($meta['tables'] as $name => $table) {
                self::check(is_string($name) && str_starts_with($name, $prefix)
                    && preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name) === 1
                    && is_int($table['rows']) && $table['rows'] >= 0
                    && is_int($table['ddl_bytes']) && $table['ddl_bytes'] > 0);
                $structure = $meta['structure'] ?? true;
                $data = ($meta['data'] ?? true) && !in_array($name, $meta['skipRows'] ?? [], true);
                $header = hash_init('sha256');
                $rows = hash_init('sha256');
                // Stream both large CREATE statements and long BLOB rows.
                $left = $table['ddl_bytes'];
                while ($left > 0) {
                    $part = fread($sql, min($left, 65536));
                    self::check($part !== false && $part !== '');
                    if ($left === $table['ddl_bytes']) {
                        self::check(str_starts_with($part, $structure ? "CREATE TABLE `$name` " : "-- Data for $name\n"));
                    }
                    hash_update($header, $part);
                    hash_update($all, $part);
                    $left -= strlen($part);
                }
                for ($i=0; $i<$table['rows']; $i++) {
                    $start = true;
                    do {
                        $part = fgets($sql, 65537);
                        self::check($data && $part !== false && (!$start || str_starts_with($part, "INSERT INTO `$name` VALUES (")));
                        hash_update($rows, $part);
                        hash_update($all, $part);
                        $start = false;
                    } while (!str_ends_with($part, "\n"));
                }
                $result[$name] = [
                    'ddl' => $structure ? hash_final($header) : null,
                    'data' => $data ? hash_final($rows) : null,
                    'count' => $data ? $table['rows'] : null,
                    'ordered' => isset($table['rows_sha256'])
                ];
            }
            self::check(ftell($sql) === $meta['bytes'] && fgetc($sql) === false
                && hash_equals($meta['sql_sha256'], hash_final($all)));
            return $result;
        } finally {
            fclose($sql);
        }
    }

    public static function compare(array $before, array $after, bool $fullBefore, bool $fullAfter): array {
        $tables = array_keys($before + $after);
        sort($tables, SORT_STRING);
        $changes = [];
        foreach ($tables as $name) {
            $a = $before[$name] ?? null;
            $b = $after[$name] ?? null;
            $kinds = [];
            if (!$a) {
                $kinds[] = $fullBefore ? 'added' : 'unknown';
            } elseif (!$b) {
                $kinds[] = $fullAfter ? 'removed' : 'unknown';
            } else {
                if ($a['ddl'] === null || $b['ddl'] === null) $kinds[] = 'no_schema';
                elseif ($a['ddl'] !== $b['ddl']) $kinds[] = 'schema';
                if ($a['data'] === null || $b['data'] === null) $kinds[] = 'no_data';
                elseif ($a['data'] !== $b['data']) {
                    $kinds[] = ($a['ordered'] && $b['ordered']) || $a['count'] !== $b['count']
                        || $a['count'] < 2 ? 'data' : 'unordered';
                }
            }
            if ($kinds) $changes[] = ['name'=>$name, 'before'=>$a['count'] ?? null, 'after'=>$b['count'] ?? null, 'kinds'=>$kinds];
        }
        return ['total'=>count($tables), 'changes'=>$changes, 'partial'=>!$fullBefore || !$fullAfter];
    }

    // Keep one closing balance per UTC day. Intermediate writes and deletions
    // during a retention run are replaced by that day's final measurement.
    public static function report(array $samples, int $now, int $bytes, int $free, int $total): array {
        $daily = [];
        foreach ($samples as $point) {
            if (!is_array($point) || !is_int($point['at'] ?? null) || !is_int($point['bytes'] ?? null)
                || $point['bytes'] < 0 || $point['at'] > $now || $point['at'] < $now - 30*86400) continue;
            $daily[gmdate('Y-m-d', $point['at'])] = $point;
        }
        $daily[gmdate('Y-m-d', $now)] = ['at'=>$now, 'bytes'=>$bytes];
        ksort($daily);
        $first = reset($daily);
        $span = $now - $first['at'];
        $rate = $span >= 86400 ? ($bytes - $first['bytes']) * (86400 / $span) : null;
        $days = $rate > 0 ? ceil($free / $rate) : null;
        return compact('bytes','free','total','span','rate','days') + ['samples'=>array_values($daily)];
    }
}
