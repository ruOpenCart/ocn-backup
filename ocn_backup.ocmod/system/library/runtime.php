<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use RuntimeException;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

require_once __DIR__ . '/kit/package.php';
require_once __DIR__ . '/engine.php';

final class Runtime {
    public static function open(string $root, string $host, int $port, string $user, string $password, string $schema, string $prefix): Engine {
        $version = Package::current()->version();
        $vault = getenv('OCN_BACKUP_DIR');
        $web = $root !== '' ? realpath($root) : false;
        if (!$version || !$web || !$vault || DIRECTORY_SEPARATOR !== '/' || !is_dir($web)
            || !is_dir($vault) || realpath($vault) !== $vault || (fileperms($vault) & 0077)
            || str_starts_with($vault . '/', rtrim($web, '/') . '/') || is_link($vault . '/.lock')
            || !$host || !$user || !$schema || !preg_match('/^[A-Za-z0-9_]+$/D', $prefix)) {
            throw new RuntimeException('Invalid configuration');
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $db = new mysqli($host, $user, $password, $schema, $port);
        $db->set_charset('utf8mb4');
        $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $storage = defined('DIR_STORAGE') ? DIR_STORAGE : (getenv('OCN_STORAGE') ?: $web . '/system/storage');
        $admin = defined('DIR_CATALOG') && defined('DIR_APPLICATION') ? DIR_APPLICATION : (getenv('OCN_ADMIN') ?: $web . '/admin');
        return new Engine($db, $vault, $version, $prefix, [$web, rtrim($storage, '/'), rtrim($admin, '/')]);
    }
}
