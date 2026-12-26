<?php
declare(strict_types=1);

namespace OcnBackup;

// A single sequential object per snapshot. The authenticated index describes
// the exact length, byte offset and SHA-256 of each original image.
final class ImagePack {
    public const LIMIT = 131072;
    private $stream = null;
    private string $path = '';
    private int $length = 0;
    private int $position = 0;

    public static function name(): string {
        return hash('sha256', '@ocn/images/1');
    }

    private static function ensure(bool $ok): void {
        if (!$ok) throw new \RuntimeException('files');
    }

    private function open(string $directory, bool $write): void {
        $path = $directory . DIRECTORY_SEPARATOR . self::name();
        if ($this->path === $path) return;
        $this->close();
        clearstatcache(true);
        $exists = file_exists($path);
        self::ensure(!is_link($path) && realpath($directory) === $directory);
        if ($exists) self::ensure(realpath($path) === $path && is_file($path) && stat($path)['nlink'] === 1);
        $this->stream = fopen($path, $write ? ($exists ? 'r+b' : 'x+b') : 'rb');
        self::ensure(is_resource($this->stream) && fstat($this->stream)['nlink'] === 1);
        if ($write) self::ensure(chmod($path,0600));
        $this->length = fstat($this->stream)['size'];
        $this->path = $path;
        $this->position = 0;
    }

    public function append(string $directory, string $data, int &$reused): int {
        $this->open($directory,true);
        $offset = $this->position;
        $size = strlen($data);
        self::ensure($size > 0 && $size <= self::LIMIT);
        if ($this->length > $offset) {
            $prefix = min($size, $this->length - $offset);
            if (stream_get_contents($this->stream,$prefix) === substr($data,0,$prefix)) {
                $reused += $prefix;
                $data = substr($data,$prefix);
            } else {
                self::ensure(fseek($this->stream,$offset) === 0);
            }
            if ($data !== '') {
                self::ensure(ftruncate($this->stream,ftell($this->stream)));
                $this->length = 0;
            }
        }
        if ($data !== '') {
            if (($offset >> 22) !== (($offset+$size) >> 22) || !$offset) {
                if (disk_free_space($directory) < 20971520) throw new \RuntimeException('disk');
            }
            self::ensure(fwrite($this->stream,$data) === strlen($data));
        }
        $this->position += $size;
        return $offset;
    }

    public function finish(): void {
        if (!$this->stream) return;
        self::ensure(ftruncate($this->stream,$this->position) && fsync($this->stream));
        $this->close();
    }

    public function read(string $directory, array $entry): string {
        $offset = $entry['offset'];
        $size = $entry['bytes'];
        self::ensure($entry['group']==='images' && is_int($offset) && $offset>=0 && $size>0 && $size<=self::LIMIT);
        $this->open($directory,false);
        self::ensure($offset <= $this->length-$size);
        if ($offset !== $this->position) self::ensure(fseek($this->stream,$offset)===0);
        $data = stream_get_contents($this->stream,$size);
        self::ensure(strlen($data)===$size && hash('sha256',$data)===$entry['sha256']);
        $this->position = $offset+$size;
        return $data;
    }

    public function checkEnd(): void {
        self::ensure($this->position === $this->length);
        $this->close();
    }

    private function close(): void {
        if (is_resource($this->stream)) fclose($this->stream);
        $this->path = '';
    }

    public function __destruct() {
        $this->close();
    }
}
