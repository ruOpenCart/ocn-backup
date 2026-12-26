<?php
declare(strict_types=1);

use OcnBackup\Recovery;

$vault = getenv('OCN_BACKUP_DIR');
if (PHP_SAPI !== 'cli' || $vault !== '/var/www/vault' || getenv('OCN_CURRENT') !== '/srv/current'
    || !is_file("$vault/.rescue.json") || getenv('OCN_DB_HOST') !== 'db') exit(2);
define('OCN_RESCUE_LOCAL', true);
require '/opt/backup/system/guard.php';
require '/opt/backup/system/library/recovery.php';
umask(0077);
foreach (['.console.lock', '.rescue.lock', '.rescue.json'] as $name) {
    $open = static fn() => $name === '.console.lock' ? Recovery::consoleLock($vault) : new Recovery();
    $open();
    $path = "$vault/$name";
    $copy = "$path.test";
    if (file_exists($copy) || !rename($path, $copy)) exit(3);
    try {
        foreach (['symlink', 'hardlink', 'fifo', 'directory'] as $type) {
            $ok = match ($type) {
                'symlink' => symlink($copy, $path),
                'hardlink' => link($copy, $path),
                'fifo' => posix_mkfifo($path, 0600),
                'directory' => mkdir($path,0700)
            };
            if (!$ok) exit(4);
            try {
                $open();
                throw new LogicException("Accepted $name $type");
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(), ['control','invalid'], true)) throw $error;
            } finally {
                $type === 'directory' ? rmdir($path) : unlink($path);
            }
        }
    } finally {
        rename($copy, $path);
    }
    $open();
    echo "PASS $name refuses symlink, hardlink, FIFO and directory\n";
}
