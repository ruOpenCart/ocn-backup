<?php
declare(strict_types=1);

namespace Opencart\Catalog\Controller\Extension\OcnBackup\Cron;

use OcnBackup\Runtime;
use OcnBackup\Schedule;

final class Backup extends \Opencart\System\Engine\Controller {
    public function index(int $id = 0, string $code = ''): void {
        // Never allow a storefront request to pause writers or trigger retention.
        if (PHP_SAPI !== 'cli' || !$id || $code !== 'ocn_backup') {
            return;
        }
        require_once DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
        $mask = umask(0077);
        set_error_handler(static function (): never {
            throw new \RuntimeException('I/O');
        });
        try {
            $root = dirname(DIR_APPLICATION);
            // The stock CLI entry point, unlike index.php, does not define VERSION.
            if (!defined('VERSION')) {
                if (!preg_match("~define\\('VERSION',\\s*'([0-9.]+)'\\)~", file_get_contents($root . '/index.php', false, null, 0, 512), $match)) {
                    throw new \RuntimeException('version');
                }
                define('VERSION', $match[1]);
            }
            $engine = Runtime::open($root, DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
            $schedule = new Schedule($engine, function (string $code, int $count) use ($engine): void {
                if ($code === 'failed') $engine->notifyFailure('schedule', 'error');
                else $this->notify($code, $count);
            });
            $schedule->tick();
        } catch (\Throwable) {
            if (isset($engine)) $engine->notifyFailure('schedule', 'error');
            else {
                try {
                    $this->notify('failed', 1);
                } catch (\Throwable) {
                    error_log('OCN Backup: notification unavailable');
                }
            }
            error_log('OCN Backup: cron unavailable');
        } finally {
            restore_error_handler();
            umask($mask);
        }
    }

    private function notify(string $code, int $count): void {
        $ru = str_starts_with((string)$this->config->get('config_language_admin'), 'ru');
        $messages = $ru ? [
            'missed' => "Пропущено запусков — $count. Проверьте cron.",
            'late' => 'Задержка запуска более пяти минут.',
            'busy' => 'Идёт другая задача. Cron повторит попытку.',
            'failed' => 'Не удалось создать резервную копию.',
            'probe' => 'Пробное восстановление не прошло. Ротация приостановлена. Проверьте временную БД и каталог.',
            'rotation' => 'Ротация остановлена. Проверьте целостность копий.'
        ] : [
            'missed' => "Missed runs — $count. Check cron.",
            'late' => 'Backup delayed by at least five minutes.',
            'busy' => 'Another task is running. Cron will retry.',
            'failed' => 'Backup failed.',
            'probe' => 'Trial restore failed. Retention paused. Check the temporary database and directory.',
            'rotation' => 'Retention stopped. Check backup integrity.'
        ];
        $text = $this->db->escape($messages[$code]);
        $table = DB_PREFIX . 'notification';
        $this->db->query("INSERT INTO `$table` (title,text,status,date_added) SELECT 'OCN Backup','$text',0,NOW() FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM `$table` WHERE status=0 AND title='OCN Backup' AND text='$text')");
    }
}
