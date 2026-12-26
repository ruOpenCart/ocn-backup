<?php
declare(strict_types=1);

use OcnBackup\Snapshot;

require '/app/ocn_backup.ocmod/system/library/snapshot.php';
mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
if (PHP_SAPI !== 'cli' || getenv('LOADSQL_FIXTURE') !== 'disposable') {
    exit(1);
}
umask(0077);
$db = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
$db->set_charset('utf8mb4');
require_once '/app/ocn_backup.ocmod/system/library/control_file.php';
require_once '/app/ocn_backup.ocmod/system/library/catalog.php';
$db->query("SET SESSION sql_mode=''");
$db->query('CREATE TABLE seq (n INT PRIMARY KEY)');
$db->query('CREATE TABLE digits (d INT PRIMARY KEY)');
$db->query('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
$db->query('INSERT INTO seq SELECT a.d+10*b.d+100*c.d+1000*d.d+10000*e.d+1 FROM digits a,digits b,digits c,digits d,digits e');
$db->query("INSERT INTO oc_product (product_id,model,quantity,price,status,date_added,date_modified)
    SELECT 100000+n,CONCAT('MODEL-',n),n%100,n/100,1,NOW(),NOW() FROM seq");
$db->query("INSERT INTO oc_product_description (product_id,language_id,name,description)
    SELECT 100000+n,1,CONCAT('Товар №',n),REPEAT(CONCAT('Описание 📦 ',SHA2(n,256)),8) FROM seq");
$db->query("INSERT INTO oc_order (order_id,store_name,firstname,lastname,total,currency_code,currency_value,date_added,date_modified)
    SELECT 100000+n,'Test','Fixture','Order',n/100,'USD',1,NOW(),NOW() FROM seq WHERE n<=50000");
$db->query("INSERT INTO oc_order_product (order_id,product_id,name,model,quantity,price,total)
    SELECT 100000+CEIL(n/2),100000+n,CONCAT('Товар №',n),CONCAT('MODEL-',n),1,n/100,n/100 FROM seq");
$db->query('CREATE TABLE oc_attachment (id INT PRIMARY KEY, payload BLOB NULL) ENGINE=InnoDB');
$db->query('INSERT INTO oc_attachment SELECT n, IF(n%10=0,NULL,REPEAT(UNHEX(SHA2(n,256)),128)) FROM seq WHERE n<=10000');
$db->query('DROP TABLE seq, digits');
$db->query("SET SESSION sql_mode='STRICT_TRANS_TABLES'");
$engines = [];
foreach ($db->query('SHOW TABLE STATUS') as $table) {
    $engines[$table['Name']] = $table['Engine'];
}
$vault = '/tmp/loadsql';
mkdir($vault, 0700);
$version = json_decode(file_get_contents('/app/ocn_backup.ocmod/install.json'), true)['version'];
$snapshot = new Snapshot($db, $vault, $version);
$minutes = (int)getenv('LOADSQL_MINUTES');
$began = hrtime(true);
$iteration = 0;
$previous = null;
do {
    ++$iteration;
    if (disk_free_space('/tmp') < 2147483648) throw new RuntimeException('Insufficient space for test');
    $db->select_db('opencart');
    $target = 'load_target_'.$iteration;
    $db->query("CREATE DATABASE $target CHARACTER SET utf8mb4");
    $id = bin2hex(random_bytes(16));
    $writer = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
    $changed = false;
    echo "Seeded $version PHP ",PHP_VERSION," SQL ",$db->server_info,PHP_EOL;
    $start = hrtime(true);
    $hash = $snapshot->stage([
        'id'=>$id, 'engines'=>$engines, 'prefix'=>'oc_', 'profile'=>'database', 'total'=>count($engines),
        'consistency'=>'innodb-data-only', 'gzip'=>true
    ], static function () use ($writer, &$changed, $iteration): void {
        if (!$changed) {
            $qty = 998 + $iteration;
            $writer->query("UPDATE oc_product SET quantity=$qty WHERE product_id=100001");
            $changed = $writer->affected_rows === 1;
        }
    });
    $dir = "$vault/$id";
    if (!rename("$vault/.$id", $dir) || !$changed) {
        throw new RuntimeException('Publish or concurrent update failed');
    }
    $elapsed = (hrtime(true)-$start)/1e9;
    $meta = json_decode(file_get_contents("$dir/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    if ($meta['bytes'] <= 128 * 1024 * 1024 || array_sum(array_column($meta['tables'], 'rows')) < 360000) {
        throw new RuntimeException('Load fixture below threshold');
    }
    printf("backup %.2f s, %d tables, %d rows, %d bytes SQL, %d bytes gzip, PHP peak %d bytes\n",
        $elapsed,count($engines),array_sum(array_column($meta['tables'],'rows')),$meta['bytes'],
        filesize("$dir/data.sql.gz"),memory_get_peak_usage(true));
    $catalog = \OcnBackup\SnapshotCatalog::inspect($dir, $meta, 'oc_');
    if ($previous !== null) {
        $report = \OcnBackup\SnapshotCatalog::compare($previous,$catalog,true,true);
        $changes = array_column($report['changes'],'kinds','name');
        if (($changes['oc_product'] ?? []) !== ['data'] || count($changes) !== 1) throw new RuntimeException('Unexpected comparison');
    }
    $previous = $catalog;
    $db->select_db($target);
    $start = hrtime(true);
    $snapshot->restore($id, $hash);
    $elapsed = (hrtime(true)-$start)/1e9;
    $sql = 'SELECT quantity FROM oc_product WHERE product_id=100001';
    if ((int)$db->query($sql)->fetch_row()[0] !== ($iteration === 1 ? 1 : 997+$iteration) || (int)$writer->query($sql)->fetch_row()[0] !== 998+$iteration ||
        (int)$db->query('SELECT COUNT(*) FROM oc_attachment WHERE payload IS NULL')->fetch_row()[0] !== 1000) {
        throw new RuntimeException('Inconsistent restore');
    }
    foreach (['oc_product','oc_product_description','oc_order','oc_order_product','oc_attachment'] as $name) {
        if (!isset($meta['tables'][$name]['rows_sha256'])) {
            throw new RuntimeException("Missing digest for $name");
        }
    }
    printf("PASS restore %.2f s, PHP peak %d bytes, row hashes and concurrent writer\n",$elapsed,memory_get_peak_usage(true));
    $seconds = (hrtime(true)-$began)/1e9;
    printf("PASS cycle %d, %.1f s, %d catalogs compared\n",$iteration,$seconds,$iteration-1);
    $writer->close();
    // Each target was created by this process in a disposable tmpfs.
    // Release it before the next cycle rather than filling container memory.
    $db->select_db('opencart');
    $db->query("DROP DATABASE $target");
} while ($seconds < 60*$minutes);
