<?php
declare(strict_types=1);
namespace OcnBackup;

use Throwable;
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/notify.php';

final class HistoryAuto {
    private static bool $active = false;

    public static function record(string $operation, string $stage, string $code): void {
        if (getenv('OCN_HISTORY_AUTO') !== '1' || self::$active) return;
        self::$active = true;
        $previous = umask(0077);
        set_error_handler(static function (): never { throw new \RuntimeException('history'); });
        try {
            $history = new History(dirname(DIR_APPLICATION), rtrim(DIR_APPLICATION, '/'), (string)getenv('OCN_BACKUP_DIR'));
            $history->capture(getenv('OCN_HISTORY_AUTO_GIT') === '1', compact('operation','stage','code'));
        } catch (Throwable) {
            error_log('OCN Backup: automatic code snapshot failed');
            Notify::signal('history', 'error');
        } finally {
            restore_error_handler();
            umask($previous);
            self::$active = false;
        }
    }
}
