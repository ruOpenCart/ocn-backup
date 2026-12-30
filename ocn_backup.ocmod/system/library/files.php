<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

require_once __DIR__ . '/file_index.php';
require_once __DIR__ . '/image_pack.php';
require_once __DIR__.'/inspect150.php';
require_once __DIR__.'/file_progress.php';

final class Files {
    use FileIndex;
    use Inspect150;

    public static function restoreProgress(string $vault): array {
        return FileProgress::read($vault);
    }
    private const GROUPS = ['core', 'extensions', 'themes', 'languages', 'configs', 'documents', 'images', 'logs'];

    public function __construct(
        private string $root,
        private string $storage,
        private string $admin,
        private string $vault
    ) {
        foreach ([$root, $storage, $admin, $vault] as $path) {
            self::check(is_dir($path) && self::canonical($path) && strlen($path) > 1);
        }
        self::check(dirname($admin) === $root && !self::inside($vault, $root)
            && !self::inside($root, $storage) && !self::inside($storage, $vault));
    }

    private static function inside(string $path, string $base): bool {
        return str_starts_with($path . DIRECTORY_SEPARATOR, $base . DIRECTORY_SEPARATOR);
    }

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('files');
        }
    }

    private static function canonical(string $path): bool {
        clearstatcache(true);
        return realpath($path) === $path && !is_link($path);
    }

    private static function validate(string $path): void {
        self::check((bool)preg_match('~^(web|storage)/~D', $path)
            && !preg_match('/[\x00-\x1f\x7f:\\\\]/', $path) && preg_match('//u', $path));
        foreach (explode('/', $path) as $part) {
            self::check($part !== '' && !preg_match('/[. ]$/D', $part));
        }
    }

    private static function id(string $id): void {
        self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
    }

    private function group(string $path): ?string {
        $admin = preg_quote(basename($this->admin), '~');
        return match (true) {
            preg_match('~/(?:\.git|node_modules)(?:/|$)~i', $path) === 1 => null,
            str_starts_with($path, 'web/image/cache/'), str_starts_with($path, 'web/system/storage/') => null,
            preg_match('~^storage/(download|upload)(/|$)~', $path) === 1 => 'documents',
            str_starts_with($path, 'storage/logs/') => 'logs',
            str_starts_with($path, 'storage/vendor/') => 'core',
            str_starts_with($path, 'storage/') => null,
            str_starts_with($path, 'web/image/') => 'images',
            preg_match('~/(?:config\.php|php\.ini|\.env(?:\..*)?|\.user\.ini|\.htaccess)$~i', $path) === 1 => 'configs',
            preg_match('~^web/(extension/[^/]+/)?(catalog|' . $admin . '|admin)/language/~', $path) === 1 => 'languages',
            preg_match('~^web/(catalog/view/|extension/[^/]*theme[^/]*/|extension/[^/]+/(admin|catalog)/controller/theme/)~i', $path) === 1 => 'themes',
            str_starts_with($path, 'web/extension/') => 'extensions',
            preg_match('~^web/(system/|catalog/|' . $admin . '/|index\.php$|cron\.php$|config-dist\.php$|robots\.txt$|error\.html$|\.htaccess\.txt$)~', $path) === 1 => 'core',
            default => null,
        };
    }

    private function walk(string $directory, string $base, array $groups, bool $frozen = false): \Generator {
        self::check(self::canonical($directory));
        $names = scandir($directory);
        self::check(is_array($names));
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $directory . DIRECTORY_SEPARATOR . $name;
            $path = "$base/$name";
            // An exact match was already validated, selected and classified in
            // this capture. Parent directories are always checked on traversal.
            if ($frozen && isset($this->selectedPaths[$path])) {
                clearstatcache(false, $file);
                $info = lstat($file);
                self::check($info !== false && ($info['mode'] & 0170000) === 0100000 && $info['nlink'] === 1);
                yield $path => [$file, $this->selectedPaths[$path], $info['size']];
                continue;
            }
            self::validate($path);
            if ($file === $this->vault || $file === $this->storage
                || in_array(strtolower($name), ['.git', 'node_modules'], true)
                || $path === 'web/image/cache' || $path === 'web/system/storage'
                || ($base === 'storage' && !in_array($name, ['vendor', 'upload', 'download', 'logs'], true))
                || ($base === 'web' && $name === 'install')) {
                continue;
            }
            // All writers are excluded while frozen. A single lstat covers type,
            // links and size. Never infer the content hash from times or inode.
            if ($frozen && PHP_OS_FAMILY === 'Linux') {
                clearstatcache(false, $file);
                $info = lstat($file);
                self::check($info !== false);
                $kind = $info['mode'] & 0170000;
                self::check($kind !== 0120000);
                if ($kind === 0040000) {
                    yield from $this->walk($file, $path, $groups, true);
                } elseif (($group = $this->group($path)) !== null && isset($groups[$group])) {
                    self::check($kind === 0100000 && $info['nlink'] === 1);
                    yield $path => [$file, $group, $info['size']];
                }
                continue;
            }
            if ($frozen) clearstatcache(false, $file);
            self::check(!is_link($file));
            if (is_dir($file)) {
                yield from $this->walk($file, $path, $groups, $frozen);
            } elseif (($group = $this->group($path)) !== null && isset($groups[$group])) {
                // Under the writer barrier the parent is already canonical and
                // this component is a direct non-link child. Keep Windows checks.
                self::check((($frozen && DIRECTORY_SEPARATOR === '/') || self::canonical($file))
                    && is_file($file) && stat($file)['nlink'] === 1);
                yield $path => [$file, $group];
            }
        }
    }

    public function preview(array $selected): array {
        self::check(!array_diff($selected, self::GROUPS));
        $groups = array_fill_keys($selected, ['count' => 0, 'bytes' => 0]);
        $count = $bytes = 0;
        foreach (['web' => $this->root, 'storage' => $this->storage] as $base => $directory) {
            foreach ($this->walk($directory, $base, $groups) as [$file, $group]) {
                $size = filesize($file);
                self::check(is_int($size));
                $groups[$group]['count']++;
                $groups[$group]['bytes'] += $size;
                $count++;
                $bytes += $size;
            }
        }
        return compact('groups', 'count', 'bytes');
    }
    private static function digest(string $file): string {
        self::check(self::canonical($file) && is_file($file) && stat($file)['nlink'] === 1);
        $digest = hash_file('sha256', $file);
        self::check(is_string($digest));
        return $digest;
    }

    private static function requireSpace(string $directory, int $remaining): void {
        // A mount can temporarily fail statvfs. Never proceed on an unknown capacity.
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            if ($attempt) {
                usleep(50000 * $attempt);
                self::check(self::canonical($directory) && is_dir($directory));
            }
            set_error_handler(static fn(): bool => true, E_WARNING);
            try {
                $available = disk_free_space($directory);
            } finally {
                restore_error_handler();
            }
            if ($available === false) continue;
            if ($available < $remaining + 16777216) throw new RuntimeException('disk');
            return;
        }
        throw new RuntimeException('files');
    }

    private static function copy(string $file, string $dest, array $entry, bool $resume = false, ?callable $report = null): int {
        self::check(self::canonical($file) && self::canonical(dirname($dest)));
        $in = fopen($file,'rb');
        $skip = 0;
        try {
            if ($resume) {
                $size = filesize($dest);
                $digest = self::digest($dest);
                if ($size === $entry['bytes'] && $digest === $entry['sha256']) {
                    $skip = $size;
                } elseif ($size > 0 && $size < $entry['bytes']) {
                    $hash = hash_init('sha256');
                    self::check(hash_update_stream($hash,$in,$size) === $size);
                    if (hash_final($hash) === $digest) $skip = $size;
                }
                if (!$skip) self::check(unlink($dest));
                self::check(fseek($in,$skip) === 0);
            }
            $remaining = $entry['bytes'] - $skip;
            $meter = $report ? new FileProgress($entry['bytes'],$skip) : null;
            self::requireSpace(dirname($dest), $remaining);
            $out = fopen($dest,$skip ? 'ab' : 'xb');
            try {
                self::check(fstat($out)['nlink'] === 1 && chmod($dest,0600));
                while ($remaining > 0) {
                    if ($remaining % 67108864 < 1048576) {
                        self::requireSpace(dirname($dest), $remaining);
                    }
                    $chunk = min(1048576,$remaining);
                    self::check(stream_copy_to_stream($in,$out,$chunk) === $chunk);
                    $remaining -= $chunk;
                    if ($meter) $report($meter->sample($entry['bytes'] - $remaining));
                }
                self::check(fsync($out));
            } finally {
                fclose($out);
            }
        } finally {
            fclose($in);
        }
        self::check(self::digest($dest) === $entry['sha256']);
        return $skip;
    }

    private function parent(string $id, ?string $expected, array $seen): array {
        self::id($id);
        self::check(!isset($seen[$id]) && count($seen) < 128);
        $file = $this->vault . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'manifest.json';
        self::check(self::canonical($file) && is_file($file) && stat($file)['nlink'] === 1);
        $raw = file_get_contents($file);
        $hash = hash('sha256', $raw);
        self::check($expected === null || hash_equals($hash, $expected));
        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        unset($raw);
        self::check($manifest['id'] === $id && !empty($manifest['files']['groups']));
        $this->verifyChain($id, $manifest['files'], false, $seen);
        return [self::entries(dirname($file), $manifest['files']), $hash];
    }

    private function directory(string $id, bool $staged): string {
        self::id($id);
        return $this->vault . DIRECTORY_SEPARATOR . ($staged ? '.' : '') . $id . DIRECTORY_SEPARATOR . 'files';
    }

    public function verify(string $id, array $files, bool $staged): void {
        $this->verifyChain($id, $files, $staged, []);
    }

    private string $checking = '';

    public function checking(): string {
        return $this->checking;
    }

    private function verifyChain(string $id, array $files, bool $staged, array $seen): void {
        $this->checking = $id;
        $directory = $this->directory($id, $staged);
        self::check(self::canonical($directory) && is_dir($directory));
        $previous = new \EmptyIterator();
        $all = ($files['incremental'] ?? '') === 'groups';
        if ($files['parent'] !== '') {
            self::check(($all || isset($files['groups']['images'])) && is_string($files['parent_sha256']));
            [$previous] = $this->parent($files['parent'], $files['parent_sha256'], $seen + [$id => true]);
        }
        $this->checking = $id;
        $groups = array_fill_keys(array_keys($files['groups']), ['count' => 0, 'bytes' => 0]);
        self::check(!array_diff(array_keys($groups), self::GROUPS));
        $bytes = $stored = $objects = $count = $deleted = 0;
        $pack = new ImagePack();
        $next = 0;
        $rows = self::entries(dirname($directory), $files, true);
        foreach (self::merge($previous, $rows) as $path => [$old, $entry]) {
            self::validate($path);
            if (!$entry) {
                self::check($old !== null);
                if ($all ? isset($groups[$old['group']]) : $old['group'] === 'images') {
                    if (isset($files['index'])) {
                        self::check($rows->key() === $path);
                    } else {
                        self::check(($files['deleted'][$deleted] ?? null) === $path);
                    }
                    $deleted++;
                } else {
                    self::check($rows->key() !== $path);
                }
                continue;
            }
            $count++;
            $group = $this->group($path);
            self::check($group !== null && isset($groups[$group]) && $group === $entry['group']);
            if ($entry['source'] !== $id) {
                self::check(($all || $group === 'images') && $old === $entry);
            } elseif (array_key_exists('offset',$entry)) {
                self::check($entry['offset'] === $next);
                $pack->read($directory,$entry);
                if (!$next) $objects++;
                $next += $entry['bytes'];
                $stored += $entry['bytes'];
            } else {
                $file = $directory . DIRECTORY_SEPARATOR . hash('sha256', $path);
                self::check(self::digest($file) === $entry['sha256'] && filesize($file) === $entry['bytes']);
                $stored += $entry['bytes'];
                $objects++;
            }
            $groups[$group]['count']++;
            $groups[$group]['bytes'] += $entry['bytes'];
            $bytes += $entry['bytes'];
        }
        $pack->checkEnd();
        self::check($deleted === (isset($files['index']) ? $files['deleted'] : count($files['deleted'])));
        self::check(iterator_count(new \FilesystemIterator($directory)) === $objects && $stored === $files['stored_bytes']
            && $groups === $files['groups'] && $bytes === $files['bytes'] && $count === $files['count']);
    }
    public function restore(string $id, array $files, string $target): void {
        self::check(self::canonical($target) && is_dir($target) && count(scandir($target)) === 2);
        foreach ([$this->root, $this->vault, $this->storage] as $base) {
            self::check(!self::inside($target, $base));
        }
        $this->verify($id, $files, false);
        if (isset($files['groups']['core'])) {
            foreach (['web', 'web/image', 'web/image/cache', 'storage', 'storage/backup', 'storage/cache',
                'storage/download', 'storage/logs', 'storage/marketplace', 'storage/session', 'storage/upload'] as $folder) {
                self::check(mkdir("$target/$folder", 0700));
            }
        }
        $pack = new ImagePack();
        foreach (self::entries(dirname($this->directory($id, false)), $files) as $path => $entry) {
            $directory = $target;
            $parts = explode('/', $path);
            $name = array_pop($parts);
            foreach ($parts as $part) {
                $directory .= DIRECTORY_SEPARATOR . $part;
                self::check((is_dir($directory) || mkdir($directory, 0700)) && self::canonical($directory));
            }
            $source = $this->directory($entry['source'],false);
            $dest = $directory . DIRECTORY_SEPARATOR . $name;
            if (isset($entry['offset'])) {
                $data = $pack->read($source,$entry);
                $out = fopen($dest,'xb');
                try {
                    self::check(chmod($dest,0600) && fwrite($out,$data) === strlen($data) && fsync($out));
                } finally {
                    fclose($out);
                }
                self::check(self::digest($dest) === $entry['sha256']);
            } else {
                self::copy($source . DIRECTORY_SEPARATOR . hash('sha256',$path),$dest,$entry);
            }
        }
    }

    public function remove(string $id): void {
        $directory = $this->directory($id, true);
        self::check(!is_link($directory));
        if (!is_dir($directory)) {
            return;
        }
        self::check(self::canonical($directory));
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::CURRENT_AS_PATHNAME | \FilesystemIterator::KEY_AS_FILENAME | \FilesystemIterator::SKIP_DOTS) as $name => $object) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $directory . DIRECTORY_SEPARATOR . $name;
            self::check(preg_match('/^[a-f0-9]{64}$/D', $name) && self::canonical($file) && is_file($file) && unlink($file));
        }
        self::check(rmdir($directory));
    }
}
