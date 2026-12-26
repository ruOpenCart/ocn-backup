<?php
declare(strict_types=1);

namespace OcnBackup;

/** Only fixed labels may reach the global OpenCart notification feed. */
final class BackupAlert {
    private const SERVICES = ['google'=>'Google Drive', 'dropbox'=>'Dropbox', 'yandex'=>'Яндекс Диск',
        's3'=>'S3', 'minio'=>'MinIO', 'webdav'=>'WebDAV', 'sftp'=>'SFTP'];
    private const ACTIONS = [
        'create'=>['Создание копии', 'Backup creation'],
        'schedule'=>['Копия по расписанию', 'Scheduled backup'],
        'upload'=>['Выгрузка', 'Upload'],
        'download'=>['Импорт или проверка', 'Import or verification'],
        'rotate'=>['Очистка старых копий', 'Retention'],
        'probe'=>['Пробное восстановление', 'Trial restore'],
        'list'=>['Проверка хранилища', 'Storage check']
    ];
    private const REASONS = [
        'disk'=>['Проверьте свободное место на сервере.', 'Check free space on the server.'],
        'database'=>['Проверьте доступ к базе данных.', 'Check database access.'],
        'verify'=>['Проверка целостности не прошла. Создайте новую копию.', 'Integrity check failed. Create a new backup.'],
        'revoked'=>['Доступ недействителен. Переподключите аккаунт на вкладке «Облако» и повторите операцию.', 'Access is no longer valid. Reconnect the account under Cloud and retry.'],
        'quota'=>['Недостаточно места в облаке. Проверьте квоту и повторите отправку.', 'Cloud storage is full. Check the quota and retry.'],
        'paused'=>['Связь прервана. Проверьте сеть и повторите операцию.', 'Connection interrupted. Check the network and retry.'],
        'key'=>['Проверьте доступ обработчика к ключу шифрования.', 'Check worker access to the encryption key.'],
        'error'=>['Проверьте настройки и журнал OCN Backup.', 'Check OCN Backup settings and activity log.']
    ];

    public static function message(string $action, string $reason, string $provider, bool $ru): array {
        $i = $ru ? 0 : 1;
        $service = self::SERVICES[$provider] ?? '';
        if (!$ru && $provider === 'yandex') $service = 'Yandex Disk';
        if ($action === 'resume') $action = 'upload';
        $label = (self::ACTIONS[$action] ?? self::ACTIONS['list'])[$i];
        $hint = (self::REASONS[$reason] ?? self::REASONS['error'])[$i];
        $failure = $ru ? match ($action) {
            'create' => 'Не удалось создать копию.',
            'schedule' => 'Не удалось выполнить резервное копирование по расписанию.',
            'upload' => 'Не удалось отправить копию.',
            'download' => 'Не удалось получить или проверить копию.',
            'rotate' => 'Не удалось завершить очистку старых копий.',
            'probe' => 'Не удалось выполнить пробное восстановление.',
            default => 'Не удалось проверить хранилище.'
        } : "$label failed.";
        return ['OCN Backup · ' . ($service ?: $label), "$failure $hint"];
    }

    public static function send(\mysqli $db, string $prefix, string $action, string $reason, string $provider = ''): void {
        require_once __DIR__ . '/notify.php';
        Notify::signal($action, $reason, $provider);
        try {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $prefix)) return;
            $lang = $db->query("SELECT value FROM `{$prefix}setting` WHERE store_id=0 AND `key`='config_language_admin' LIMIT 1")->fetch_row()[0] ?? 'en-gb';
            [$title, $body] = self::message($action, $reason, $provider, str_starts_with($lang, 'ru'));
            $table = "`{$prefix}notification`";
            // A repeat after the operator has read the alert is a new incident.
            $sql = "INSERT INTO $table (title,text,status,date_added) SELECT ?,?,0,NOW() FROM DUAL
                WHERE NOT EXISTS (SELECT 1 FROM $table WHERE status=0 AND title=? AND text=?)";
            $stmt = $db->prepare($sql);
            $stmt->bind_param('ssss', $title, $body, $title, $body);
            $stmt->execute();
        } catch (\Throwable) {
            error_log('OCN Backup: notification unavailable');
        }
    }
}
