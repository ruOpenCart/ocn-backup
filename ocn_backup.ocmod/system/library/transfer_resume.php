<?php
declare(strict_types=1);

namespace OcnBackup;

/** Called inside Transfer's vault and target locks. No source DB or SQL writes. */
final class TransferResume {
    private string $checkpoint;
    private array $identities = [];
    private array $sizes = [];
    private int $done = 0;
    private int $last = 0;
    private FileProgress $meter;
    private ImagePack $pack;

    public function __construct(private string $vault, private string $target) {
        $this->checkpoint = "$vault/.restore-" . hash('sha256',$target) . '.json';
        $this->pack = new ImagePack();
    }

    public function pending(): bool {
        return file_exists($this->checkpoint) || is_link($this->checkpoint);
    }

    private static function write(string $path, array $data): void {
        $tmp = $path.'.'.bin2hex(random_bytes(8));
        $stream = fopen($tmp,'xb');
        try {
            $json = json_encode($data,JSON_THROW_ON_ERROR);
            Transfer::check(chmod($tmp,0600) && fwrite($stream,$json) === strlen($json)
                && fsync($stream) && rename($tmp,$path), 'checkpoint');
        } finally {
            fclose($stream);
            if (file_exists($tmp)) unlink($tmp);
        }
    }

    private function report(string $state, bool $force = false): void {
        $now = hrtime(true);
        if (!$force && $now - $this->last < 1000000000) return;
        $this->last = $now;
        $sample = $this->meter->sample($this->done,$state);
        self::write("$this->vault/.restore-progress.json",$sample);
        fwrite(STDERR,json_encode($sample,JSON_THROW_ON_ERROR)."\n");
    }

    private static function identity(string $file): array {
        Transfer::check(Snapshot::regularFile($file) && (fileperms($file) & 0777) === 0600, 'target_file');
        $stat = stat($file);
        return [$stat['dev'],$stat['ino']];
    }

    private function input(string $path, array $entry) {
        $source = "$this->vault/{$entry['source']}/files";
        if (isset($entry['offset'])) {
            $stream = fopen('php://memory','w+b');
            Transfer::check(fwrite($stream,$this->pack->read($source,$entry)) === $entry['bytes'] && rewind($stream),'pack');
            return $stream;
        }
        $file = "$source/" . hash('sha256',$path);
        Transfer::check(Snapshot::regularFile($file), 'file');
        return fopen($file,'rb');
    }

    // Recheck every existing object before appending even one byte.
    private function inspect(array $selected, string $confirm): void {
        if ($this->pending()) {
            Transfer::check(Snapshot::regularFile($this->checkpoint) && filesize($this->checkpoint) <= 262144,'checkpoint');
            $saved = json_decode(file_get_contents($this->checkpoint),true,5,JSON_THROW_ON_ERROR);
            Transfer::check(($saved['confirm'] ?? null) === $confirm && is_array($saved['files'])
                && array_is_list($saved['files']) && count($saved['files']) <= count($selected),'checkpoint');
            $this->identities = $saved['files'];
        } else {
            Transfer::check(count(scandir($this->target)) === 2,'occupied');
        }
        $dirs = [];
        foreach (array_keys($selected) as $i=>$path) {
            if ($i > count($this->identities)) break;
            for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) $dirs[$dir] = true;
        }
        $tree = new \RecursiveDirectoryIterator($this->target,\FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($tree,\RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $path = substr($file->getPathname(),strlen($this->target)+1);
            Transfer::check(!$file->isLink() && ($file->isDir() ? isset($dirs[$path]) : isset($selected[$path])), 'occupied');
        }
        foreach (array_keys($selected) as $i=>$path) {
            $dest = "$this->target/$path";
            if (!isset($this->identities[$i])) {
                Transfer::check(!file_exists($dest) && !is_link($dest),'occupied');
                continue;
            }
            Transfer::check(self::identity($dest) === $this->identities[$i],'target_file');
            $entry = $selected[$path];
            $size = filesize($dest);
            $hash = $entry['sha256'];
            if ($size !== $entry['bytes']) {
                Transfer::check($size < $entry['bytes'] && $i === count($this->identities)-1,'partial');
                $in = $this->input($path,$entry);
                try {
                    $context = hash_init('sha256');
                    Transfer::check(hash_update_stream($context,$in,$size) === $size,'partial');
                    $hash = hash_final($context);
                } finally {
                    fclose($in);
                }
            }
            Transfer::check(hash_equals($hash,hash_file('sha256',$dest)),'integrity');
            $this->sizes[$i] = $size;
            $this->done += $size;
        }
    }

    public function run(array $selected, string $confirm, bool $apply): int {
        $this->inspect($selected,$confirm);
        $initial = $this->done;
        $total = array_sum(array_column($selected,'bytes'));
        Transfer::check(disk_free_space($this->target) > $total - $initial + 16777216,'disk');
        if (!$apply) return $initial;
        $this->meter = new FileProgress($total,$initial);
        try {
            $this->report('copying',true);
            foreach (array_keys($selected) as $i=>$path) {
                $entry = $selected[$path];
                if (($this->sizes[$i] ?? -1) === $entry['bytes']) continue;
                $dest = "$this->target/$path";
                $dir = $this->target;
                foreach (explode('/',dirname($path)) as $part) {
                    $dir .= "/$part";
                    Transfer::check((is_dir($dir) || mkdir($dir,0700)) && realpath($dir) === $dir,'path');
                }
                $in = $this->input($path,$entry);
                try {
                    $resume = isset($this->sizes[$i]);
                    if ($resume) Transfer::check(self::identity($dest) === $this->identities[$i],'target_file');
                    $out = fopen($dest,$resume ? 'ab' : 'xb');
                    try {
                        if (!$resume) {
                            Transfer::check(chmod($dest,0600),'permissions');
                            $this->identities[] = self::identity($dest);
                            self::write($this->checkpoint,['confirm'=>$confirm,'files'=>$this->identities]);
                        }
                        $offset = $this->sizes[$i] ?? 0;
                        $stat = fstat($out);
                        Transfer::check([$stat['dev'],$stat['ino']] === $this->identities[$i]
                            && $stat['size'] === $offset && $stat['nlink'] === 1 && fseek($in,$offset) === 0,'target_file');
                        while ($offset < $entry['bytes']) {
                            $length = min(1048576,$entry['bytes']-$offset);
                            Transfer::check(stream_copy_to_stream($in,$out,$length) === $length,'disk');
                            $this->done += $length;
                            $offset += $length;
                            $this->report('copying',$this->done - $initial === 1048576);
                        }
                        Transfer::check(fsync($out),'disk');
                    } finally {
                        fclose($out);
                    }
                } finally {
                    fclose($in);
                }
                Transfer::check(self::identity($dest) === $this->identities[$i]
                    && hash_equals($entry['sha256'],hash_file('sha256',$dest)),'integrity');
            }
            Transfer::check($this->done === $total && unlink($this->checkpoint),'checkpoint');
            $this->report('verified',true);
            return $initial;
        } catch (\Throwable $failure) {
            $this->report('failed',true);
            throw $failure;
        }
    }
}
