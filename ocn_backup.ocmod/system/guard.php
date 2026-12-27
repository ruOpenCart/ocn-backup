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
        // Invalidate any optimistic scan *after* joining the shared writer pool.
        // The final exclusive lease must therefore observe this admission.
        $path = $dir . '/.scan-active';
        clearstatcache(true, $path);
        if (is_file($path) && !is_link($path) && !@unlink($path)) {
            clearstatcache(true, $path);
            if (file_exists($path)) throw new \RuntimeException('guard');
        }
        fclose($gate);
    }

    public static function active(string $vault): bool {
        return is_resource(self::$lease) && self::$directory === $vault && getenv('OCN_WRITERS_GUARDED') === '1';
    }

    // Opt in only after deploying this guard on every writer. An active
    // request or a single admission during the scan forces the full barrier.
    public static function pin(callable $verify, callable $pin): mixed {
        $ticket = null;
        $path = self::$directory . '/.scan-active';
        if (!self::$paused && PHP_OS_FAMILY === 'Linux' && getenv('OCN_BACKUP_QUIET_CHECK') === '1') {
            $gate = self::handle('admission');
            try {
                if (flock($gate, LOCK_SH | LOCK_NB)) {
                    try {
                        if (flock(self::$lease, LOCK_EX | LOCK_NB)) {
                            $ticket = fopen($path, 'xb');
                            if (!$ticket) throw new \RuntimeException('guard');
                        }
                    } finally {
                        if (!flock(self::$lease, LOCK_SH)) throw new \RuntimeException('guard');
                    }
                }
            } finally {
                fclose($gate);
            }
        }
        try {
            if ($ticket) $verify(false);
            return self::pause(static function () use ($ticket, $verify, $pin) {
                if (!$ticket || fstat($ticket)['nlink'] !== 1) $verify(true);
                return $pin();
            });
        } finally {
            if ($ticket) {
                if (fstat($ticket)['nlink'] === 1) @unlink($path);
                fclose($ticket);
            }
        }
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
