<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;

/** Offline only. The caller holds the source vault and scratch directory locks. */
final class TransferDrill {
    public static function run(TransferSource $source, TransferSource $seed, string $target, string $url): array {
        return self::execute($source,$seed,$target,$url,true);
    }

    // Called under the vault lock after the scheduled restore and its cleanup.
    public static function storefront(TransferSource $source, TransferSource $seed, string $target): void {
        self::execute($source,$seed,$target,'http://127.0.0.1:49172/',false);
    }

    private static function execute(TransferSource $source, TransferSource $seed, string $target, string $url, bool $restore): array {
        $variant = TransferClone::validate($source, $seed);
        $prefix = $source->meta['prefix'];
        $origin = (string)getenv('OCN_DB_DATABASE');
        $user = (string)getenv('OCN_TRANSFER_USER');
        $password = (string)getenv('OCN_TRANSFER_PASSWORD');
        Transfer::check($origin !== '' && !str_starts_with(strtolower($origin), 'ocndrill')
            && $user !== '' && strtolower($user) !== 'root' && $password !== ''
            && $user !== getenv('OCN_DB_USER'), 'drill_user');
        Transfer::check(count(scandir($target)) === 2 && TransferSandbox::validUrl($url), 'drill_target');
        Transfer::check(disk_free_space($target) > max($source->meta['files']['bytes'], $seed->meta['files']['bytes']) + 16777216
            && disk_free_space((string)getenv('OCN_BACKUP_DIR')) > $seed->meta['bytes'] + 16777216, 'disk');
        $db = new mysqli('localhost', $user, $password);
        $db->set_charset('utf8mb4');
        Transfer::check($db->server_info === $source->meta['server'], 'db_version');
        $granted = [];
        foreach ($db->query('SHOW GRANTS') as $row) {
            $grant = array_values($row)[0];
            if (str_starts_with($grant,'GRANT USAGE ON *.* TO ')) continue;
            Transfer::check(preg_match('/^GRANT ([A-Z, ]+) ON \x60ocndrill%\x60\.\* TO /', $grant, $matches) === 1
                && !str_contains($grant, 'WITH GRANT OPTION'), 'drill_grants');
            $granted = [...$granted,...explode(', ', $matches[1])];
        }
        $required = ['SELECT','CREATE','INSERT','UPDATE','DELETE','DROP'];
        Transfer::check(!array_diff($required, $granted) && !array_diff($granted, [...$required,'INDEX','REFERENCES']), 'drill_grants');
        $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        // Validate a real restore, without running any code from the untrusted shop.
        if ($restore) self::scratch($db, $target, static function (string $root) use ($db, $source) {
            $source->restoreAll($db, $root);
            Transfer::check($db->query('SHOW TABLES')->num_rows === count($source->ranges), 'drill_restore');
        });

        // The second environment uses only code from the separately trusted seed.
        $products = self::scratch($db, $target, static function (string $root, string $database)
                use ($source, $seed, $variant, $db, $user, $password, $prefix, $url) {
            $counts = TransferClone::populate($db, $source, $seed, $root, $variant);
            Rehearsal::configure($root, compact('user','password','prefix','database','url') + ['host'=>'localhost','port'=>3306]);
            TransferSandbox::smoke($root, $url, $variant, $counts['product'] > 0);
            return $counts['product'];
        });
        return ['state'=>'passed','id'=>$source->id,'variant'=>$variant,'restore'=>true,
            'tables'=>count($source->ranges),'files'=>$source->meta['files']['count'],
            'catalog'=>true,'admin_form'=>true,'synthetic_products'=>$products,
            'product_search'=>$products ? 'passed' : 'empty_catalog','cleanup'=>true,'switched'=>false];
    }

    private static function scratch(mysqli $db, string $target, callable $work): mixed {
        $name = 'ocndrill'.bin2hex(random_bytes(16));
        $root = "$target/$name";
        Transfer::check(mkdir($root,0700), 'directory');
        try {
            Transfer::check($db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4") === true, 'database');
            try {
                Transfer::check($db->select_db($name), 'database');
                return $work($root, $name);
            } finally {
                try {
                    $db->rollback();
                } finally {
                    Transfer::check($db->query("DROP DATABASE `$name`") === true, 'cleanup');
                }
            }
        } finally {
            self::remove($root);
        }
    }

    private static function remove(string $root): void {
        clearstatcache(true);
        Transfer::check(is_dir($root) && realpath($root) === $root, 'cleanup');
        foreach (new \FilesystemIterator($root) as $entry) {
            if (!$entry->isLink() && $entry->isDir()) self::remove($entry->getPathname());
            else Transfer::check(unlink($entry->getPathname()), 'cleanup');
        }
        Transfer::check(rmdir($root), 'cleanup');
    }
}
