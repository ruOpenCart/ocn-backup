<?php
declare(strict_types=1);

use OcnBackup\Snapshot;

require_once __DIR__ . '/../ocn_backup.ocmod/system/library/snapshot.php';

// Called by test.php only on its disposable private network.
(static function (): void {
    check(Snapshot::compatible('1.0.0-alpha.8', '1.0.0-beta.1'), 'Previous release');
    check(!Snapshot::compatible('1.0.0-beta.1', '1.0.0-alpha.8'), 'No backward reader');
    check(!Snapshot::compatible('1.0.0-beta.2', '1.0.0-beta.1'), 'Unknown future format');
    check(Snapshot::compatible('1.0.0-beta.1','1.0.0-beta.2'), 'Beta upgrade');
    check(!Snapshot::compatible('1.0.0-beta.3','1.0.0-beta.2'), 'Future beta refused');
    $db = new mysqli('db', 'root', '');
    $db->set_charset('utf8mb4');
    foreach (['fk_source', 'fk_target', 'fk_structure'] as $schema) {
        $db->query("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    }
    $db->select_db('fk_source');
    $other = new mysqli('db', 'root', '', 'fk_source');
    $other->query('SET SESSION lock_wait_timeout = 1');
    $db->query('CREATE TABLE oc_parent (id INT PRIMARY KEY) ENGINE=InnoDB');
    $db->query('CREATE TABLE oc_child (id INT PRIMARY KEY, parent_id INT, label VARCHAR(100), payload BLOB,
        FOREIGN KEY(parent_id) REFERENCES oc_parent(id)) ENGINE=InnoDB');
    $db->query('INSERT INTO oc_parent VALUES (1)');
    $db->query("INSERT INTO oc_child VALUES (1, 1, '=1+2', X'00ff')");
    $vault = '/tmp/sql-tests';
    check(mkdir($vault, 0700), 'SQL test vault');
    $snapshot = new Snapshot($db, $vault, 'test');
    $job = [
        'prefix' => 'oc_', 'engines' => ['oc_child' => 'InnoDB', 'oc_parent' => 'InnoDB'],
        'total' => 2, 'profile' => 'database', 'consistency' => 'innodb-data-only'
    ];
    $dump = static function (array $options, ?callable $progress = null) use ($snapshot, $vault, $job): array {
        $id = bin2hex(random_bytes(16));
        $hash = $snapshot->stage(['id' => $id] + $options + $job, $progress ?? static function () {});
        $dir = "$vault/$id";
        check(rename("$vault/.$id", $dir), 'Cannot publish test SQL');
        $raw = file_get_contents("$dir/manifest.json");
        check(hash('sha256', $raw) === $hash, 'Manifest digest');
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        Snapshot::verifyExtras($dir, $meta);
        check(hash_file('sha256', "$dir/data.sql") === $meta['sql_sha256'], 'SQL digest');
        return [$dir, $id, $hash, $meta];
    };
    $ddlBlocked = false;
    [$dir, $id, $hash, $meta] = $dump(['gzip' => true, 'analysis' => 'json'],
        static function (int $done) use ($other, &$ddlBlocked) {
            if ($done !== 1) {
                return;
            }
            $other->query("UPDATE oc_child SET label = '=changed' WHERE id = 1");
            try {
                $other->query('ALTER TABLE oc_child ADD COLUMN lost INT');
            } catch (mysqli_sql_exception $error) {
                $ddlBlocked = $error->getCode() === 1205;
            }
        });
    check($ddlBlocked, 'DDL was not blocked');
    check(array_keys($meta['tables']) === ['oc_parent', 'oc_child'], 'Wrong FK order');
    check(gzdecode(file_get_contents("$dir/data.sql.gz")) === file_get_contents("$dir/data.sql"), 'Gzip mismatch');
    $rows = json_decode(file_get_contents("$dir/analysis.json"), true, 512, JSON_THROW_ON_ERROR);
    check($rows[1]['fields']['payload']['value'] === base64_encode("\0\xff"), 'JSON binary');
    $db->select_db('fk_target');
    $snapshot->restore($id, $hash);
    check($db->query('SELECT label, HEX(payload) FROM oc_child')->fetch_row() === ['=1+2', '00FF'], 'Concurrent write leaked');
    check($other->query('SELECT label FROM oc_child')->fetch_row()[0] === '=changed', 'Concurrent writer failed');
    try {
        $db->query('INSERT INTO oc_child (id,parent_id) VALUES (2,99)');
        throw new RuntimeException('Missing FK enforcement');
    } catch (mysqli_sql_exception $error) {
        check($error->getCode() === 1452, 'Unexpected FK exception');
    }
    $db->select_db('fk_source');
    try {
        $dump(['profile' => 'custom', 'total' => 1, 'engines' => ['oc_child' => 'InnoDB']]);
        throw new LogicException('Missing FK parent accepted');
    } catch (RuntimeException) {
    }
    [$csv, $dataId, $dataHash] = $dump(['structure' => false, 'analysis' => 'csv']);
    check(str_contains(file_get_contents("$csv/analysis.csv"), "'=changed"), 'CSV formula escape');
    check(!str_contains(file_get_contents("$csv/data.sql"), 'CREATE TABLE'), 'Unexpected DDL');
    $db->select_db('fk_structure');
    try {
        $snapshot->restore($dataId, $dataHash);
        throw new LogicException('Rows-only restoration into an empty schema was accepted');
    } catch (RuntimeException) {
        check($db->query('SHOW TABLES')->num_rows === 0, 'Rows-only restore wrote to target');
    }
    $db->select_db('fk_source');
    file_put_contents("$csv/analysis.csv", '!', FILE_APPEND);
    clearstatcache();
    try {
        Snapshot::verifyExtras($csv, json_decode(file_get_contents("$csv/manifest.json"), true));
        throw new LogicException('Corrupt CSV accepted');
    } catch (RuntimeException) {
    }
    [, $structureId, $structureHash] = $dump(['data' => false]);
    $db->select_db('fk_structure');
    $snapshot->restore($structureId, $structureHash);
    check((int)$db->query('SELECT COUNT(*) FROM oc_parent')->fetch_row()[0] === 0, 'Structure contains data');
    $db->select_db('fk_source');
    $db->query('LOCK TABLES oc_parent READ, oc_child READ');
    try {
        [, , , $locked] = $dump(['locked' => true, 'skipRows' => ['oc_child']]);
        check($locked['tables']['oc_child']['rows'] === 0, 'Skip failed');
    } finally {
        $db->query('UNLOCK TABLES');
    }
    $db->query('CREATE TABLE bulk_rows (id INT AUTO_INCREMENT PRIMARY KEY, data BLOB) ENGINE=InnoDB');
    $db->query("INSERT INTO bulk_rows (data) VALUES (REPEAT('x', 4096))");
    for ($i = 0; $i < 11; $i++) {
        $db->query('INSERT INTO bulk_rows (data) SELECT data FROM bulk_rows');
    }
    [$large, $bulkId, $bulkHash, $bulkMeta] = $dump([
        'prefix' => 'bulk_', 'engines' => ['bulk_rows' => 'InnoDB'], 'total' => 1, 'gzip' => true
    ]);
    check(count($bulkMeta['blocks']) >= 3, 'Expected multiple blocks');
    check(isset($bulkMeta['tables']['bulk_rows']['rows_sha256']), 'Missing row digest');
    $db->query('CREATE DATABASE bulk_target');
    $db->select_db('bulk_target');
    $snapshot->restore($bulkId, $bulkHash);
    $signature = 'SELECT COUNT(*), SUM(CRC32(CONCAT(id, data))) FROM ';
    check($db->query($signature . 'bulk_rows')->fetch_row() === $db->query($signature . 'fk_source.bulk_rows')->fetch_row(),
        'Bulk data mismatch');
    echo "PASS: concurrent DML, blocked DDL, FK order/enforcement, CSV/JSON, gzip, separate structure/data, READ locks, ",
        $bulkMeta['bytes'], " SQL bytes, PHP peak ", memory_get_peak_usage(true), "\n";
})();
