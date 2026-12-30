<?php
declare(strict_types=1);

namespace OcnBackup;

// The traversal visits web before storage and sorts the names within each directory.
trait FileIndex {
    // Only valid for this capture in this process. Never trust a saved tree hash.
    private ?array $pendingTree = null;
    // Cache exact path classification only. Never cache lstat, size or content.
    private array $selectedPaths = [];

    private static function addLeaf(\HashContext $tree, string $name, array $entry): void {
        hash_update($tree, implode("\0", [$name, $entry['group'], $entry['bytes'], $entry['sha256']]) . "\0");
    }
    private static function comparePaths(string $a, string $b): int {
        return strcmp(str_replace('/', "\0", substr($a, 0, 4) === 'web/' ? '0'.$a : '1'.$a),
            str_replace('/', "\0", substr($b, 0, 4) === 'web/' ? '0'.$b : '1'.$b));
    }

    private static function merge(\Iterator $old, \Generator $new): \Generator {
        while ($old->valid() || $new->valid()) {
            $order = !$old->valid() ? 1 : (!$new->valid() ? -1 : self::comparePaths($old->key(), $new->key()));
            yield ($order <= 0 ? $old->key() : $new->key()) => [
                $order <= 0 ? $old->current() : null, $order >= 0 ? $new->current() : null
            ];
            if ($order <= 0) $old->next();
            if ($order >= 0) $new->next();
        }
    }

    public static function delta(string $a, array $before, string $b, array $after): array {
        $stats = ['added'=>0,'removed'=>0,'changed'=>0,'same'=>0];
        $old = self::entries($a,$before);
        $new = self::entries($b,$after);
        foreach (self::merge($old,$new) as [$x,$y]) {
            $key = !$x ? 'added' : (!$y ? 'removed' : ($x['sha256'] === $y['sha256'] ? 'same' : 'changed'));
            ++$stats[$key];
        }
        return $stats;
    }

    // A null value is a selected file removed since the parent snapshot.
    public static function entries(string $dir, array $files, bool $includeRemoved = false): \Generator {
        if (!isset($files['index'])) {
            yield from $files['entries'];
            return;
        }
        self::check(!isset($files['entries']) && $files['index']['format'] === 1);
        $path = $dir . DIRECTORY_SEPARATOR . 'files.ndjson';
        self::check(self::digest($path) === $files['index']['sha256'] && filesize($path) === $files['index']['bytes']);
        $input = fopen($path, 'rb');
        $last = null;
        $hash = hash_init('sha256');
        try {
            while (($line = fgets($input, 65537)) !== false) {
                self::check(str_ends_with($line, "\n"));
                hash_update($hash, $line);
                $row = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                self::check(is_array($row) && array_is_list($row) && count($row) === 2 && is_string($row[0]));
                [$name, $entry] = $row;
                self::validate($name);
                self::check($last === null || self::comparePaths($last, $name) < 0);
                $last = $name;
                if ($entry !== null) {
                    self::check(is_array($entry) && is_int($entry['bytes']) && $entry['bytes'] >= 0);
                    self::id($entry['source']);
                }
                if ($includeRemoved || $entry !== null) yield $name => $entry;
            }
            self::check(feof($input) && hash_final($hash) === $files['index']['sha256']);
        } finally {
            fclose($input);
        }
    }

    private function live(array $groups, bool $packing = false): \Generator {
        foreach (['web' => $this->root, 'storage' => $this->storage] as $base => $directory) {
            foreach ($this->walk($directory, $base, $groups) as $name => [$file, $group]) {
                $size = filesize($file);
                $data = null;
                if ($packing && $group === 'images' && $size > 0 && $size <= ImagePack::LIMIT) {
                    self::check(self::canonical($file) && is_file($file) && stat($file)['nlink'] === 1);
                    $data = file_get_contents($file,false,null,0,$size+1);
                    self::check(is_string($data) && strlen($data) === $size);
                }
                yield $name => [$file, ['group'=>$group,'bytes'=>$size,'sha256'=>$data === null ? self::digest($file) : hash('sha256',$data)], $data];
            }
        }
    }

    public function differences(string $id, array $files, bool $staged = false): \Generator {
        $old = self::entries(dirname($this->directory($id, $staged)), $files);
        foreach (self::merge($old, $this->live($files['groups'])) as $name => [$entry,$actual]) {
            if (!$entry || !$actual || array_diff_assoc($actual[1],$entry)) yield $name;
        }
    }

    public function inventory(array $groups): \Generator {
        foreach ($this->live(array_fill_keys($groups, true)) as $name => [, $entry]) {
            yield $name => $entry['sha256'];
        }
    }

    public function capture(string $id, array $groups, string $parent = '', ?callable $progress = null): array {
        $this->pendingTree = null;
        $this->selectedPaths = [];
        $pathBudget = 3145728;
        $tree = hash_init('sha256');
        $directory = $this->directory($id, true);
        self::check(self::canonical(dirname($directory)) && !is_link($directory));
        $stale = [];
        if (is_dir($directory)) {
            self::check(self::canonical($directory));
            foreach (new \FilesystemIterator($directory) as $object) {
                self::check(preg_match('/^[a-f0-9]{64}$/D',$object->getFilename()) === 1 &&
                    !$object->isLink() && $object->isFile() && stat($object->getPathname())['nlink'] === 1);
                $stale[$object->getFilename()] = true;
            }
        } else {
            self::check(mkdir($directory,0700));
        }
        $pack = new ImagePack();
        $reused = 0;
        self::check(!array_diff($groups, self::GROUPS));
        $groups = array_fill_keys($groups, ['count'=>0,'bytes'=>0]);
        $old = new \EmptyIterator();
        $parentHash = '';
        if ($parent !== '') {
            self::check((bool)$groups);
            [$old, $parentHash] = $this->parent($parent, null, [$id=>true]);
        }
        $path = dirname($directory) . DIRECTORY_SEPARATOR . 'files.ndjson';
        $out = fopen($path, 'xb');
        $count = $bytes = $stored = $deleted = 0;
        $lastReport = 0;
        $hash = hash_init('sha256');
        try {
            self::check(chmod($path,0600));
            foreach (self::merge($old, $this->live($groups,true)) as $name => [$previous, $actual]) {
                if (!$actual) {
                    if (!isset($groups[$previous['group']])) continue;
                    $entry = null;
                    $deleted++;
                } else {
                    [$file, $entry, $data] = $actual;
                    $group = $entry['group'];
                    if (PHP_OS_FAMILY === 'Linux' && $pathBudget > 0
                        && ($pathBudget -= strlen($name) + 128) >= 0) {
                        $this->selectedPaths[$name] = $group;
                    }
                    $count++;
                    $bytes += $entry['bytes'];
                    $groups[$group]['count']++;
                    $groups[$group]['bytes'] += $entry['bytes'];
                    if ($previous !== null && !array_diff_assoc($entry, $previous)) {
                        $entry = $previous;
                    } else {
                        if ($data !== null) {
                            $entry['offset'] = $pack->append($directory,$data,$reused);
                            unset($stale[ImagePack::name()]);
                        } else {
                            $key = hash('sha256',$name);
                            $report = null;
                            if ($progress && $entry['bytes'] > 1048576) {
                                $report = static function (array $sample) use ($progress, $count, $reused, &$lastReport) {
                                    $now = hrtime(true);
                                    if ($now - $lastReport >= 1000000000) {
                                        $lastReport = $now;
                                        $progress($count - 1, $reused, $sample);
                                    }
                                };
                            }
                            $reused += self::copy($file,$directory . DIRECTORY_SEPARATOR . $key,$entry,isset($stale[$key]),$report);
                            unset($stale[$key]);
                        }
                        $stored += $entry['bytes'];
                        $entry['source'] = $id;
                    }
                    self::addLeaf($tree, $name, $entry);
                }
                $line = json_encode([$name,$entry], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
                self::check(strlen($line) <= 65536 && fwrite($out,$line) === strlen($line));
                hash_update($hash,$line);
                if ($progress && $actual && $count % 512 === 0) $progress($count,$reused);
            }
            $pack->finish();
            foreach ($stale as $key => $_) self::check(unlink($directory . DIRECTORY_SEPARATOR . $key));
            if ($progress) $progress($count,$reused);
            self::check(fsync($out));
        } finally {
            fclose($out);
        }
        $files = compact('count','bytes','groups','parent','deleted') + [
            'index'=>['format'=>1,'bytes'=>filesize($path),'sha256'=>hash_final($hash)],
            'incremental'=>'groups', 'parent_sha256'=>$parentHash, 'stored_bytes'=>$stored
        ];
        $this->pendingTree = [$id, $files, hash_final($tree)];
        return $files;
    }

    public function unchanged(string $id, array $files, bool $staged = true, bool $frozen = true): void {
        if ($staged && $this->pendingTree && $id === $this->pendingTree[0] && $files === $this->pendingTree[1]) {
            $path = dirname($this->directory($id, true)) . DIRECTORY_SEPARATOR . 'files.ndjson';
            self::check(self::digest($path) === $files['index']['sha256'] && filesize($path) === $files['index']['bytes']);
            $tree = hash_init('sha256');
            foreach (['web'=>$this->root, 'storage'=>$this->storage] as $base=>$directory) {
                foreach ($this->walk($directory, $base, $files['groups'], $frozen) as $name=>$item) {
                    [$file, $group] = $item;
                    $size = $item[2] ?? filesize($file);
                    $digest = hash_file('sha256', $file);
                    self::check(is_int($size) && is_string($digest));
                    self::addLeaf($tree, $name, ['group'=>$group,'bytes'=>$size,'sha256'=>$digest]);
                }
            }
            self::check(hash_final($tree) === $this->pendingTree[2]);
            return;
        }
        foreach ($this->differences($id, $files, $staged) as $change) self::check(false);
    }
}
