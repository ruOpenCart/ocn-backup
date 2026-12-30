<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use RuntimeException;

require_once __DIR__ . '/sql_ranges.php';

final class Snapshot {
    private ?SqlRanges $ranges = null;
    public const BLOCK = 8388608;
    private \HashContext $hash;
    private \HashContext $block;
    private array $blocks = [];
    private int $position = 0;

    public function __construct(private mysqli $db, private string $vault, private string $version) {}

    public static function compatible(string $source, string $reader): bool {
        if ($reader === '1.7.0') {
            return $source === $reader || self::compatible($source, '1.7.0-rc.1');
        }
        if ($reader === '1.7.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.7.0-beta.1');
        }
        if ($reader === '1.7.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.7.0-alpha.1');
        }
        if ($reader === '1.7.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.6.0');
        }
        if ($reader === '1.6.0') {
            return $source === $reader || self::compatible($source, '1.6.0-rc.1');
        }
        if ($reader === '1.6.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.6.0-beta.1');
        }
        if ($reader === '1.6.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.6.0-alpha.1');
        }
        if ($reader === '1.6.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.5.0');
        }
        if ($reader === '1.5.0') {
            return $source === $reader || self::compatible($source, '1.5.0-rc.1');
        }
        if ($reader === '1.5.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.5.0-beta.1');
        }
        if ($reader === '1.5.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.5.0-alpha.1');
        }
        if ($reader === '1.5.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.4.1');
        }
        if ($reader === '1.4.1') {
            return $source === $reader || self::compatible($source, '1.4.0');
        }
        if ($reader === '1.4.0') {
            return $source === $reader || self::compatible($source, '1.4.0-rc.1');
        }
        if ($reader === '1.4.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.4.0-beta.1');
        }
        if ($reader === '1.4.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.4.0-alpha.1');
        }
        if ($reader === '1.4.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.3.0');
        }
        if ($reader === '1.3.0') {
            return $source === $reader || self::compatible($source, '1.3.0-rc.1');
        }
        if ($reader === '1.3.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.3.0-beta.1');
        }
        if ($reader === '1.3.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.3.0-alpha.1');
        }
        if ($reader === '1.3.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.2.0');
        }
        if ($reader === '1.2.0') {
            return $source === $reader || self::compatible($source, '1.2.0-rc.1');
        }
        if ($reader === '1.2.0-rc.1') {
            return $source === $reader || self::compatible($source, '1.2.0-beta.1');
        }
        if ($reader === '1.2.0-beta.1') {
            return $source === $reader || self::compatible($source, '1.2.0-alpha.1');
        }
        if ($reader === '1.2.0-alpha.1') {
            return $source === $reader || self::compatible($source, '1.1.0');
        }
        return $source === $reader || in_array($source, match ($reader) {
            '1.0.0-beta.1' => ['1.0.0-alpha.8'],
            '1.0.0-beta.2' => ['1.0.0-alpha.8', '1.0.0-beta.1'],
            '1.0.0-beta.3' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2'],
            '1.0.0-beta.4' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3'],
            '1.1.0' => ['1.1.0-rc.1', '1.1.0-beta.3', '1.1.0-beta.2', '1.1.0-beta.1', '1.0.1-beta.1', '1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.1.0-rc.1' => ['1.1.0-beta.3', '1.1.0-beta.2', '1.1.0-beta.1', '1.0.1-beta.1', '1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.1.0-beta.3' => ['1.1.0-beta.2', '1.1.0-beta.1', '1.0.1-beta.1', '1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.1.0-beta.2' => ['1.1.0-beta.1', '1.0.1-beta.1', '1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.1.0-beta.1' => ['1.0.1-beta.1', '1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.0.1-beta.1' => ['1.0.0', '1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.0.0' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1', '1.0.0-rc.2'],
            '1.0.0-rc.2' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5', '1.0.0-rc.1'],
            '1.0.0-rc.1' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4', '1.0.0-beta.5'],
            '1.0.0-beta.5' => ['1.0.0-alpha.8', '1.0.0-beta.1', '1.0.0-beta.2', '1.0.0-beta.3', '1.0.0-beta.4'],
            default => []
        }, true);
    }

    public static function regularFile(string $path): bool {
        clearstatcache(true, $path);
        return realpath($path) === $path && is_file($path) && stat($path)['nlink'] === 1;
    }

    private function ensure(bool $valid): void {
        if (!$valid) {
            throw new RuntimeException('Snapshot precondition failed');
        }
    }

    private function write($stream, string $sql): void {
        $length = strlen($sql);
        if ($this->position + $length >= self::BLOCK && disk_free_space($this->vault) < $length + self::BLOCK) {
            throw new RuntimeException('disk');
        }
        if ($this->ranges) {
            $this->ranges->append($sql);
        } else {
            $this->ensure(fwrite($stream, $sql) === $length);
        }
        hash_update($this->hash, $sql);
        for ($offset = 0; $offset < $length; $offset += $take) {
            $take = min($length - $offset, self::BLOCK - $this->position);
            hash_update($this->block, substr($sql, $offset, $take));
            $this->position += $take;
            if ($this->position === self::BLOCK) {
                $this->blocks[] = hash_final($this->block);
                $this->block = hash_init('sha256');
                $this->position = 0;
            }
        }
    }

    public function stage(array $job, callable $progress, ?callable $freeze = null, ?callable $barrier = null): string {
        $prefix = $job['prefix'];
        $this->ensure((bool)preg_match('/^[a-zA-Z0-9_]+$/D', $prefix));
        $id = $job['id'];
        $this->ensure((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
        $stage = "$this->vault/.$id";
        $job += ['locked' => false, 'structure' => true, 'data' => true, 'skipRows' => [],
            'analysis' => 'none', 'gzip' => false];
        $this->ensure(($job['structure'] || $job['data']) && in_array($job['analysis'], ['none', 'json', 'csv'], true));
        $this->ensure($job['data'] || $job['analysis'] === 'none');
        $resume = !empty($job['background']) ? ($job['resume_sql'] ?? 0) : 0;
        if ((isset($job['file_manifest']) || $resume > 0) && is_dir($stage)) {
            $this->ensure(realpath($stage) === $stage && !(fileperms($stage) & 0077));
        } else {
            $this->ensure(mkdir($stage, 0700));
        }
        $path = "$stage/data.sql";
        $existing = $resume > 0 && file_exists($path);
        $this->ensure(!$existing || self::regularFile($path));
        $sql = fopen($path, $existing ? 'r+b' : 'x+b');
        $this->ranges = !empty($job['background']) ? new SqlRanges($sql, $resume) : null;
        $analysis = $job['analysis'];
        $export = $analysis === 'none' ? null : fopen("$stage/analysis.$analysis", 'xb');
        $extras = [];
        $this->hash = hash_init('sha256');
        $this->block = hash_init('sha256');
        $this->blocks = [];
        $this->position = 0;
        $db = $this->db;
        $active = false;
        $schema = null;
        $lengths = [];
        $begin = static function () use ($db, &$active) {
            $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $active = true;
        };
        try {
            if ($barrier) {
                $this->ensure(!$job['locked'] && !$freeze && !array_diff($job['engines'], ['InnoDB']));
                // Pin metadata locks and AUTO_INCREMENT before admitting writers.
                $schema = fopen("$stage/.ddl", 'x+b');
                $this->ensure($schema && unlink("$stage/.ddl"));
                $lengths = $barrier(function () use ($begin, $job, $schema, $db) {
                    $begin();
                    $sizes = [];
                    foreach ($this->validatedOrder($job) as $name) {
                        $ddl = $db->query("SHOW CREATE TABLE `$name`")->fetch_row()[1];
                        $sizes[$name] = strlen($ddl);
                        $this->ensure(fwrite($schema, $ddl) === $sizes[$name]);
                    }
                    return $sizes;
                });
                $this->ensure(rewind($schema));
            } elseif (!$job['locked']) {
                $begin();
            }
            $dump = fn() => $this->dump($sql, $job, $progress, $export, $schema, $lengths);
            $tables = $freeze ? $freeze($dump) : $dump();
            if ($active) {
                $this->ensure($db->commit());
                $active = false;
            }
            $this->ranges?->finish();
            $this->ensure(fsync($sql));
            clearstatcache(true, $path);
            if ($export) {
                $this->ensure(fsync($export));
            }
        } catch (\Throwable $error) {
            if ($active) {
                $db->rollback();
            }
            throw $error;
        } finally {
            if (is_resource($schema)) {
                fclose($schema);
            }
            fclose($sql);
            $this->ranges = null;
            if ($export) {
                fclose($export);
            }
        }
        if ($export !== null) {
            $extras["analysis.$analysis"] = $this->describe("$stage/analysis.$analysis");
        }
        $digest = hash_final($this->hash);
        if ($job['gzip']) {
            $this->compress("$stage/data.sql", $digest);
            $extras['data.sql.gz'] = $this->describe("$stage/data.sql.gz");
        }
        if ($this->position) {
            $this->blocks[] = hash_final($this->block);
        }
        $manifest = json_encode([
            'format' => 1, 'id' => $id, 'package' => $this->version, 'server' => $db->server_info,
            'scope' => isset($job['file_manifest']) ? 'database-and-files' : 'partial-database',
            'consistency' => $job['consistency'], 'prefix' => $prefix, 'opencart' => $job['core'] ?? null,
            'structure' => $job['structure'], 'data' => $job['data'], 'skipRows' => $job['skipRows'],
            'extras' => $extras, 'files' => $job['file_manifest'] ?? [],
            'profile' => $job['profile'], 'completed' => gmdate('c'), 'tables' => $tables,
            'bytes' => filesize("$stage/data.sql"), 'sql_sha256' => $digest, 'blocks' => $this->blocks
        ], JSON_THROW_ON_ERROR);
        $out = fopen("$stage/manifest.json", 'xb');
        $this->ensure(is_resource($out));
        try {
            $this->ensure(fwrite($out, $manifest) === strlen($manifest) && fsync($out));
        } finally {
            fclose($out);
        }
        return hash('sha256', $manifest);
    }

    private function describe(string $path): array {
        $hash = hash_file('sha256', $path);
        $this->ensure(is_string($hash));
        return ['bytes' => filesize($path), 'sha256' => $hash];
    }

    public static function verifyExtras(string $dir, array $meta): void {
        foreach ($meta['extras'] ?? [] as $name => $entry) {
            $path = "$dir/$name";
            if (!in_array($name, ['data.sql.gz', 'analysis.csv', 'analysis.json'], true)
                || !self::regularFile($path) || filesize($path) !== $entry['bytes']
                || !hash_equals($entry['sha256'], hash_file('sha256', $path))) {
                throw new RuntimeException('Invalid export');
            }
        }
    }

    private function compress(string $path, string $expected): void {
        $in = fopen($path, 'rb');
        $out = fopen("$path.gz", 'xb');
        $filter = stream_filter_append($out, 'zlib.deflate', STREAM_FILTER_WRITE, ['window' => 31]);
        try {
            $this->ensure($filter !== false);
            // A filtered destination can buffer the entire mmap of a regular source.
            $total = 0;
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                $this->ensure($chunk !== false && ($chunk !== '' || feof($in)));
                $this->ensure(fwrite($out, $chunk) === strlen($chunk));
                $total += strlen($chunk);
            }
            $this->ensure($total === filesize($path) && stream_filter_remove($filter) && fsync($out));
        } finally {
            fclose($out);
            fclose($in);
        }
        $input = gzopen("$path.gz", 'rb');
        $check = hash_init('sha256');
        while (!gzeof($input)) {
            $bytes = gzread($input, 65536);
            $this->ensure($bytes !== false && ($bytes !== '' || gzeof($input)));
            hash_update($check, $bytes);
        }
        gzclose($input);
        $this->ensure(hash_equals($expected, hash_final($check)));
    }

    private function order(array $engines, array $skipRows): array {
        // Hold metadata locks for all selected tables before reading the first row.
        $pending = [];
        foreach ($engines as $name => $engine) {
            $this->ensure((bool)preg_match('/^[a-zA-Z0-9_]+$/D', $name));
            $this->db->query("SELECT 1 FROM `$name` LIMIT 0")->free();
            $pending[$name] = [];
        }
        $keys = $this->db->query('SELECT TABLE_NAME, REFERENCED_TABLE_NAME,
            REFERENCED_TABLE_SCHEMA = TABLE_SCHEMA AS local_ref
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL');
        foreach ($keys as $key) {
            $table = $key['TABLE_NAME'];
            if (isset($pending[$table])) {
                $parent = $key['REFERENCED_TABLE_NAME'];
                $this->ensure((bool)$key['local_ref'] && isset($pending[$parent]));
                $this->ensure(!in_array($parent, $skipRows, true) || in_array($table, $skipRows, true));
                $pending[$table][$parent] = true;
            }
        }
        $ordered = [];
        while ($pending) {
            $before = count($pending);
            foreach ($pending as $name => $parents) {
                if (!array_intersect_key($parents, $pending)) {
                    $ordered[] = $name;
                    unset($pending[$name]);
                }
            }
            $this->ensure(count($pending) < $before);
        }
        return $ordered;
    }

    private function primaryOrder(string $name): string {
        $columns = [];
        foreach ($this->db->query("SHOW INDEX FROM `$name` WHERE Key_name = 'PRIMARY'") as $index) {
            $columns[(int)$index['Seq_in_index']] = '`' . str_replace('`', '``', $index['Column_name']) . '`';
        }
        ksort($columns);
        return $columns ? ' ORDER BY ' . implode(',', $columns) : '';
    }

    private function validatedOrder(array $job): array {
        $db = $this->db;
        $order = $this->order($job['engines'], $job['data'] ? $job['skipRows'] : []);
        foreach ($db->query('SHOW TRIGGERS') as $trigger) {
            $this->ensure(!isset($job['engines'][$trigger['Table']]));
        }
        $seen = [];
        foreach ($db->query('SHOW TABLE STATUS') as $table) {
            $name = $table['Name'];
            if (!isset($job['engines'][$name])) {
                $this->ensure($job['profile'] === 'custom' || !str_starts_with($name, $job['prefix']));
                continue;
            }
            $this->ensure($table['Engine'] === $job['engines'][$name] && preg_match('/^[a-zA-Z0-9_]+$/D', $name));
            $seen[$name] = true;
        }
        $this->ensure(count($seen) === count($order));
        return $order;
    }

    private function dump($sql, array $job, callable $progress, $export, $schema, array $lengths): array {
        $db = $this->db;
        $tables = [];
        $order = $schema ? array_keys($lengths) : $this->validatedOrder($job);
        $packet = (int)$db->query('SELECT @@max_allowed_packet')->fetch_row()[0];
        $first = true;
        if ($export) {
            $header = $job['analysis'] === 'json' ? '[' : "table,row,column,type,value\r\n";
            $this->ensure(fwrite($export, $header) === strlen($header));
        }
        foreach ($order as $name) {
            if ($schema) {
                $ddl = stream_get_contents($schema, $lengths[$name]);
                $this->ensure(is_string($ddl) && strlen($ddl) === $lengths[$name]);
            } else {
                $ddl = $db->query("SHOW CREATE TABLE `$name`")->fetch_row()[1];
            }
            $ddl .= ";\n";
            $this->ensure(!preg_match('/DATA DIRECTORY|INDEX DIRECTORY|TABLESPACE|PARTITION BY/i', $ddl));
            if (!$job['structure']) {
                $ddl = "-- Data for $name\n";
            }
            $this->ensure(strlen($ddl) + 1 < $packet);
            $types = [];
            $columns = [];
            foreach ($db->query("SHOW FULL COLUMNS FROM `$name`") as $column) {
                $this->ensure(!preg_match('/VIRTUAL|STORED|PERSISTENT|INVISIBLE/i', $column['Extra']));
                $columns[] = $column['Field'];
                $types[] = match (true) {
                    (bool)preg_match('/^((tiny|small|medium|big)?int|decimal|year|float|double)\b/i', $column['Type']) => 'number',
                    (bool)preg_match('/^((tiny|medium|long)?blob|varbinary|binary)\b/i', $column['Type']) => 'binary',
                    (bool)preg_match('/^((tiny|medium|long)?text|varchar|char|date|datetime|timestamp|time|enum)\b/i', $column['Type']) => 'text',
                    default => throw new RuntimeException('Unsupported type')
                };
                $this->ensure(!$column['Collation'] || str_starts_with($column['Collation'], 'utf8')
                    || str_starts_with($column['Collation'], 'ascii_'));
            }
            $this->write($sql, $ddl);
            $include = $job['data'] && !in_array($name, $job['skipRows'], true);
            $sort = $this->primaryOrder($name);
            $digest = hash_init('sha256');
            $rows = $include ? $db->query("SELECT * FROM `$name`$sort", MYSQLI_USE_RESULT) : null;
            $count = 0;
            try {
                while (($row = $rows?->fetch_row()) !== null) {
                    $this->ensure(is_array($row) && count($row) === count($types));
                    if ($sort !== '') {
                        hash_update($digest, serialize($row));
                    }
                    if ($export) {
                        $this->exportRow($export, $job['analysis'], $name, $columns, $types, $row, $count + 1, $first);
                        $first = false;
                    }
                    $values = [];
                    foreach ($row as $index => $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } elseif ($types[$index] === 'number') {
                            $this->ensure((bool)preg_match('/^-?[0-9]+(?:\.[0-9]+)?(?:e[+-]?[0-9]+)?$/iD', $value));
                            $values[] = $value;
                        } else {
                            $hex = "X'" . bin2hex($value) . "'";
                            $values[] = $types[$index] === 'binary' ? $hex : "CONVERT($hex USING utf8mb4)";
                        }
                    }
                    $statement = "INSERT INTO `$name` VALUES (" . implode(',', $values) . ");\n";
                    $this->ensure(strlen($statement) + 1 < $packet);
                    $this->write($sql, $statement);
                    $count++;
                    if ($this->ranges?->boundary($count)) {
                        $this->ranges->checkpoint($progress, count($tables), $count);
                    } elseif (!$this->ranges && $count % 4096 === 0) {
                        $progress(count($tables), ftell($sql));
                    }
                }
            } finally {
                $rows?->free();
            }
            $tables[$name] = ['ddl_bytes' => strlen($ddl), 'rows' => $count];
            if ($sort !== '') {
                $tables[$name]['rows_sha256'] = hash_final($digest);
            }
            if ($this->ranges) {
                $this->ranges->checkpoint($progress, count($tables), 0);
            } else {
                $progress(count($tables), ftell($sql));
            }
        }
        if ($job['analysis'] === 'json') {
            $this->ensure(fwrite($export, ']') === 1);
        }
        $this->ensure(count($tables) > 0 && count($tables) === $job['total']);
        return $tables;
    }

    private function exportRow($stream, string $format, string $table, array $columns, array $types, array $row, int $number, bool $first): void {
        $fields = [];
        foreach ($row as $index => $value) {
            $type = $value === null ? 'null' : $types[$index];
            $column = $columns[$index];
            if ($type === 'binary') {
                $value = base64_encode($value);
                $type = 'base64';
            }
            if ($format === 'json') {
                $fields[$column] = compact('type', 'value');
            } else {
                $cells = [$table, (string)$number, $column, $type, $value ?? ''];
                foreach ($cells as &$cell) {
                    if (preg_match('/^(?:[\t\r\n]|\s*[=+@-])/', $cell)) {
                        $cell = "'" . $cell;
                    }
                }
                unset($cell);
                $this->ensure(fputcsv($stream, $cells, ',', '"', '', "\r\n") !== false);
            }
        }
        if ($format === 'json') {
            $entry = ($first ? '' : ',') . json_encode(compact('table', 'number', 'fields'), JSON_THROW_ON_ERROR);
            $this->ensure(fwrite($stream, $entry) === strlen($entry));
        }
    }

    // Only trusted local snapshots. The caller supplies an independently retained manifest digest.
    public function restore(string $id, string $digest): array {
        $this->ensure((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
        $dir = "$this->vault/$id";
        foreach (['manifest.json', 'data.sql'] as $file) {
            $this->ensure(self::regularFile("$dir/$file"));
        }
        $raw = file_get_contents("$dir/manifest.json");
        $this->ensure(hash_equals(hash('sha256', $raw), $digest));
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        unset($raw, $meta['files']);
        $this->ensure($meta['structure'] ?? true);
        self::verifyExtras($dir, $meta);
        $db = $this->db;
        $this->ensure($meta['format'] === 1 && $meta['id'] === $id && self::compatible($meta['package'], $this->version)
            && $meta['server'] === $db->server_info && $db->query('SHOW TABLES')->num_rows === 0);
        $sql = fopen("$dir/data.sql", 'rb');
        $hash = hash_init('sha256');
        $this->ensure(hash_update_stream($hash, $sql) === $meta['bytes']
            && hash_equals($meta['sql_sha256'], hash_final($hash)) && rewind($sql));
        foreach ($meta['tables'] as $name => $table) {
            $ddl = stream_get_contents($sql, $table['ddl_bytes']);
            $this->ensure(str_starts_with($ddl, "CREATE TABLE `$name` "));
            $db->query($ddl);
            $db->begin_transaction();
            for ($i = 0; $i < $table['rows']; $i++) {
                $line = fgets($sql);
                $this->ensure(str_starts_with($line, "INSERT INTO `$name` VALUES ("));
                $db->query($line);
                $this->ensure($db->affected_rows === 1 && !$db->warning_count);
            }
            $this->ensure((int)$db->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] === $table['rows']);
            if (isset($table['rows_sha256'])) {
                $sort = $this->primaryOrder($name);
                $this->ensure($sort !== '');
                $check = hash_init('sha256');
                $rows = $db->query("SELECT * FROM `$name`$sort", MYSQLI_USE_RESULT);
                while (($row = $rows->fetch_row()) !== null) {
                    $this->ensure(is_array($row));
                    hash_update($check, serialize($row));
                }
                $rows->free();
                $this->ensure(hash_equals($table['rows_sha256'], hash_final($check)));
            }
            $db->commit();
        }
        $this->ensure(fgetc($sql) === false && feof($sql));
        return ['restored' => $id, 'tables' => $meta['tables']];
    }
}
