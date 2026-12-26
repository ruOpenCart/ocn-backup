<?php
declare(strict_types=1);
namespace OcnBackup;

// The enclosing directory must be private. Never truncate a lock, open a FIFO,
// follow a link or accept a different inode after checking the path.
final class ControlFile {
    public static function open(string $path, string $mode, string $error = 'control') {
        clearstatcache(true, $path);
        if (!in_array($mode, ['c', 'rb'], true) || is_link($path)
            || realpath(dirname($path)) !== dirname($path)
            || (file_exists($path) && (!is_file($path) || stat($path)['nlink'] !== 1))) {
            throw new \RuntimeException($error);
        }
        $stream = fopen($path, $mode);
        if (!$stream) throw new \RuntimeException($error);
        $opened = fstat($stream);
        clearstatcache(true, $path);
        $current = lstat($path);
        if (!$opened || !$current || ($current['mode'] & 0170000) !== 0100000
            || $current['nlink'] !== 1 || $current['dev'] !== $opened['dev']
            || $current['ino'] !== $opened['ino']) {
            fclose($stream);
            throw new \RuntimeException($error);
        }
        return $stream;
    }
}
