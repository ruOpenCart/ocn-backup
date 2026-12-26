<?php
declare(strict_types=1);

// Configure this file as auto_prepend_file on every PHP entry point, including workers.
namespace OcnBackup;

final class Writers {
    private static $lease;
    private static string $directory;
    private static bool $paused = false;

    private static function handle(string $name) {
        $path = self::$directory . '/.' . $name;
        if (is_link($path) || (file_exists($path) && (!is_file($path) || stat($path)['nlink'] !== 1))
            || !($stream = fopen($path, 'c'))) {
            throw new \RuntimeException('guard');
        }
        return $stream;
    }

    public static function enter(): void {
        $dir = getenv('OCN_BACKUP_DIR');
        if (!$dir || realpath($dir) !== $dir || !is_dir($dir) || (fileperms($dir) & 0077)) {
            throw new \RuntimeException('guard');
        }
        self::$directory = $dir;
        $gate = self::handle('admission');
        if (!flock($gate, LOCK_SH | LOCK_NB) || (file_exists($dir . '/.maintenance')
            && !(defined('OCN_RESCUE_LOCAL') && in_array(PHP_SAPI, ['cli', 'cli-server'], true)))) {
            if (PHP_SAPI !== 'cli') {
                http_response_code(503);
                header('Retry-After: 30');
            }
            exit(75);
        }
        self::$lease = self::handle('writers');
        if (!flock(self::$lease, LOCK_SH)) {
            throw new \RuntimeException('guard');
        }
        fclose($gate);
    }

    public static function active(string $vault): bool {
        return is_resource(self::$lease) && self::$directory === $vault && getenv('OCN_WRITERS_GUARDED') === '1';
    }

    public static function pause(callable $work): mixed {
        // A recovery checkpoint reuses the exclusive lease held by the switch.
        if (self::$paused) {
            return $work();
        }
        $gate = self::handle('admission');
        if (!flock($gate, LOCK_EX)) {
            throw new \RuntimeException('guard');
        }
        try {
            $deadline = hrtime(true) + 15000000000;
            while (!flock(self::$lease, LOCK_EX | LOCK_NB)) {
                if (hrtime(true) >= $deadline) {
                    throw new \RuntimeException('busy');
                }
                usleep(50000);
            }
            self::$paused = true;
            return $work();
        } finally {
            self::$paused = false;
            if (!flock(self::$lease, LOCK_SH)) {
                throw new \RuntimeException('guard');
            }
            fclose($gate);
        }
    }
}

Writers::enter();
