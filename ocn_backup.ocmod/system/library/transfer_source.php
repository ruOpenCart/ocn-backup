<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

/** Only use after acquiring the engine vault lock. Hashes come from an independent receipt. */
final class TransferSource {
    public array $meta;
    public array $ranges = [];
    private string $directory;

    public function __construct(private string $vault, private Files $files, string $prefix,
        public string $id, public string $digest, bool $full) {
        Transfer::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id), 'id');
        $this->directory = $dir = "$vault/$id";
        Transfer::check(Snapshot::regularFile("$dir/manifest.json") && Snapshot::regularFile("$dir/data.sql"), 'path');
        $raw = file_get_contents("$dir/manifest.json");
        Transfer::check(hash_equals(hash('sha256', $raw), $digest), 'trust');
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        Transfer::check($meta['id'] === $id && $meta['format'] === 1 && $meta['prefix'] === $prefix
            && Snapshot::compatible($meta['package'], Package::current()->version()), 'compatibility');
        Transfer::check(filesize("$dir/data.sql") === $meta['bytes'], 'integrity');
        Snapshot::verifyExtras($dir, $meta);
        if ($meta['files']) $files->verify($id, $meta['files'], false);
        $this->meta = $meta;
        if ($full) {
            Transfer::check($meta['opencart'] === '4.1.0.4' && $meta['profile'] === 'full'
                && $meta['consistency'] === 'frozen' && $meta['structure'] && $meta['data']
                && !array_diff(['core','configs','documents','images','extensions','themes','languages'], array_keys($meta['files']['groups']))
                && !array_diff($meta['skipRows'], [$prefix.'session']), 'full');
            foreach (['user','product','order','store','setting','customer','order_product'] as $table) {
                Transfer::check(isset($meta['tables'][$prefix.$table]), 'full');
            }
            Transfer::check(!$meta['tables'][$prefix.'store']['rows'], 'multistore');
            $required = array_flip(['web/config.php','web/admin/config.php','web/index.php','web/admin/index.php','storage/vendor/autoload.php']);
            foreach ($this->entries() as $path => $_) unset($required[$path]);
            Transfer::check(!$required, 'layout');
        }
        $this->index($prefix);
    }

    public function entries(): \Generator {
        if ($this->meta['files']) yield from Files::entries($this->directory, $this->meta['files']);
    }

    private function index(string $prefix): void {
        $sql = fopen("$this->directory/data.sql", 'rb');
        $whole = hash_init('sha256');
        try {
            foreach ($this->meta['tables'] as $table => $info) {
                Transfer::check(str_starts_with($table, $prefix) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $table), 'table');
                $start = ftell($sql);
                $ddl = stream_get_contents($sql, $info['ddl_bytes']);
                hash_update($whole, $ddl);
                $part = hash_init('sha256');
                hash_update($part, $ddl);
                $quoted = chr(96).$table.chr(96);
                if ($this->meta['structure']) Transfer::check(str_starts_with($ddl, "CREATE TABLE $quoted "), 'schema');
                preg_match_all('/\bREFERENCES\s+\x60([A-Za-z0-9_]+)\x60\s*\(/i', $ddl, $matches);
                $depends = array_values(array_unique($matches[1]));
                Transfer::check(!array_diff($depends, array_keys($this->ranges)), 'foreign_key');
                $schema = hash('sha256', preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $ddl));
                $rows = ftell($sql);
                for ($i = 0; $i < $info['rows']; $i++) {
                    $line = fgets($sql);
                    Transfer::check(is_string($line) && str_starts_with($line, "INSERT INTO $quoted VALUES (")
                        && str_ends_with($line, ");\n"), 'row');
                    hash_update($part, $line);
                    hash_update($whole, $line);
                }
                $bytes = ftell($sql) - $start;
                $sha256 = hash_final($part);
                $this->ranges[$table] = compact('start','rows','bytes','depends','schema','sha256') + ['ddl_sha256'=>hash('sha256',$ddl)];
            }
            Transfer::check(ftell($sql) === $this->meta['bytes']
                && hash_equals($this->meta['sql_sha256'], hash_final($whole)), 'integrity');
        } finally {
            fclose($sql);
        }
    }

    public function values(string $table): \Generator {
        $sql = fopen("$this->directory/data.sql", 'rb');
        try {
            $range = $this->ranges[$table];
            Transfer::check(fseek($sql, $range['start']) === 0, 'seek');
            $part = hash_init('sha256');
            hash_update($part, stream_get_contents($sql, $range['rows'] - $range['start']));
            for ($i = 0; $i < $this->meta['tables'][$table]['rows']; $i++) {
                $line = fgets($sql);
                hash_update($part, $line);
                // Snapshot::dump encodes text and binary as hex. A comma always separates fields.
                yield explode(',', substr($line, strpos($line, ' VALUES (') + 9, -3));
            }
            Transfer::check(hash_equals($range['sha256'], hash_final($part)), 'integrity');
        } finally {
            fclose($sql);
        }
    }

    public function extractFiles(iterable $selected, string $target): void {
        $pack = new ImagePack();
        foreach ($selected as $path => $entry) {
            $parts = explode('/', $path);
            $name = array_pop($parts);
            $dir = $target;
            foreach ($parts as $part) {
                $dir .= "/$part";
                Transfer::check((is_dir($dir) || mkdir($dir, 0700)) && realpath($dir) === $dir, 'path');
            }
            $source = "$this->vault/{$entry['source']}/files";
            $dest = "$dir/$name";
            $out = fopen($dest, 'xb');
            try {
                if (isset($entry['offset'])) {
                    $size = fwrite($out, $pack->read($source, $entry));
                } else {
                    $file = "$source/" . hash('sha256', $path);
                    Transfer::check(Snapshot::regularFile($file), 'file');
                    $input = fopen($file, 'rb');
                    try {
                        $size = stream_copy_to_stream($input, $out);
                    } finally {
                        fclose($input);
                    }
                }
                Transfer::check($size === $entry['bytes'] && chmod($dest, 0600) && fsync($out), 'disk');
            } finally {
                fclose($out);
            }
            Transfer::check(hash_equals($entry['sha256'], hash_file('sha256', $dest)), 'integrity');
        }
    }

    public function restoreAll(mysqli $db, string $target): void {
        (new Snapshot($db, $this->vault, Package::current()->version()))->restore($this->id, $this->digest);
        $this->files->restore($this->id, $this->meta['files'], $target);
    }

    // Project complete table segments, preserving original order and row digests. Never split SQL on semicolons.
    public function extractTables(mysqli $db, array $tables, ?array $rows = null): void {
        $tmp = "$this->vault/.transfer-" . bin2hex(random_bytes(16));
        $dir = "$tmp/$this->id";
        Transfer::check(mkdir($tmp, 0700), 'disk');
        try {
            Transfer::check(mkdir($dir, 0700), 'disk');
            $meta = $this->meta;
            $meta['files'] = $meta['extras'] = $meta['blocks'] = [];
            $meta['tables'] = array_intersect_key($meta['tables'], array_flip($tables));
            $input = fopen("$this->directory/data.sql", 'rb');
            $out = fopen("$dir/data.sql", 'x+b');
            try {
                foreach ($meta['tables'] as $table => $_) {
                    $range = $this->ranges[$table];
                    if ($rows !== null && !in_array(substr($table, strlen($meta['prefix'])), $rows, true)) {
                        $range['bytes'] = $_['ddl_bytes'];
                        $range['sha256'] = $range['ddl_sha256'];
                        $meta['tables'][$table] = ['ddl_bytes'=>$_['ddl_bytes'], 'rows'=>0];
                    }
                    $start = ftell($out);
                    $part = hash_init('sha256');
                    Transfer::check(fseek($input, $range['start']) === 0
                        && stream_copy_to_stream($input, $out, $range['bytes']) === $range['bytes']
                        && fseek($out, $start) === 0 && hash_update_stream($part, $out, $range['bytes']) === $range['bytes']
                        && hash_equals($range['sha256'], hash_final($part)) && fseek($out, 0, SEEK_END) === 0, 'integrity');
                }
                Transfer::check(fsync($out), 'disk');
            } finally {
                fclose($input);
                fclose($out);
            }
            $meta['sql_sha256'] = hash_file('sha256', "$dir/data.sql");
            $meta['bytes'] = filesize("$dir/data.sql");
            $raw = json_encode($meta, JSON_THROW_ON_ERROR);
            Transfer::check(file_put_contents("$dir/manifest.json", $raw, LOCK_EX) === strlen($raw), 'disk');
            (new Snapshot($db, $tmp, Package::current()->version()))->restore($this->id, hash('sha256', $raw));
        } finally {
            foreach (['manifest.json','data.sql'] as $name) if (is_file("$dir/$name")) unlink("$dir/$name");
            if (is_dir($dir)) rmdir($dir);
            rmdir($tmp);
        }
    }
}
