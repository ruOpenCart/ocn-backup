<?php
declare(strict_types=1);
namespace OcnBackup;

final class EntityImages {
    public array $files = [];
    public array $blockers = [];
    private array $created = [];

    public function __construct(private string $source, private string $web) {
    }

    public function add(string $path): void {
        if (isset($this->files[$path])) return;
        if (!preg_match('~^catalog/(?:[\pL\pN_-][\pL\pN _-]*/)*[\pL\pN_-][\pL\pN _-]*\.(png|jpg|jpeg|gif|webp|avif)$~iuD', $path, $match)
            || !$this->source || realpath($this->source) !== $this->source
            || str_starts_with($this->source . '/', $this->web . '/')) {
            $this->blockers[] = 'image_path';
            return;
        }
        $from = "$this->source/$path";
        $to = "$this->web/image/$path";
        $file = ['path' => 'image/' . $path, 'action' => 'blocked'];
        $this->files[$path] = $file;
        if (!$this->regular($from) || filesize($from) > 67108864 || !is_readable($from)) {
            $this->blockers[] = 'image_source';
            return;
        }
        $extension = strtolower($match[1]);
        $mime = $extension === 'jpg' ? 'jpeg' : $extension;
        $info = @getimagesize($from);
        if (!$info || $info['mime'] !== 'image/' . $mime || $info[0] * $info[1] > 100000000) {
            $this->blockers[] = 'image_format';
            return;
        }
        $file['sha256'] = hash_file('sha256', $from);
        $file['bytes'] = filesize($from);
        if (!$file['sha256'] || realpath(dirname($to)) !== dirname($to) || !is_dir(dirname($to)) || is_link($to)) {
            $this->blockers[] = 'image_destination';
        } elseif (file_exists($to)) {
            if (!$this->regular($to) || filesize($to) !== $file['bytes'] || hash_file('sha256', $to) !== $file['sha256']) {
                $this->blockers[] = 'image_conflict';
            } else {
                $file['action'] = 'reuse';
            }
        } elseif (!is_writable(dirname($to))) {
            $this->blockers[] = 'image_permission';
        } else {
            $file['action'] = 'create';
        }
        $this->files[$path] = $file;
    }

    private function regular(string $path): bool {
        clearstatcache(true);
        return realpath($path) === $path && is_file($path) && stat($path)['nlink'] === 1;
    }

    public function publish(): void {
        foreach ($this->files as $path => $file) {
            $to = "$this->web/image/$path";
            if ($file['action'] === 'create') {
                $in = ControlFile::open("$this->source/$path", 'rb');
                try {
                    clearstatcache(true);
                    if (realpath(dirname($to)) !== dirname($to)) throw new \RuntimeException('directory');
                    $out = fopen($to, 'xb');
                    if (!$out) throw new \RuntimeException('create');
                    try {
                        $this->created[$to] = fstat($out);
                        if (stream_copy_to_stream($in, $out, $file['bytes'] + 1) !== $file['bytes']
                            || !fflush($out) || !fsync($out)) throw new \RuntimeException('copy');
                    } finally {
                        fclose($out);
                    }
                } finally {
                    fclose($in);
                }
            }
            if (!$this->regular($to) || hash_file('sha256', $to) !== $file['sha256']) throw new \RuntimeException('changed');
            if ($file['action'] === 'create' && !chmod($to, 0644)) throw new \RuntimeException('mode');
        }
    }

    public function cleanup(): void {
        foreach ($this->created as $path => $stat) {
            if ($this->regular($path) && $stat && fileinode($path) === $stat['ino'] && stat($path)['dev'] === $stat['dev']) {
                unlink($path);
            }
        }
    }
}
