<?php
declare(strict_types=1);
// Temporary shop.yaml fixture only. Never change the live or rehearsal database.
if (PHP_SAPI!=='cli' || getenv('OCN_ENTITY_TEST')!=='disposable' || !is_file('/core.tar')
    || getenv('OCN_RESTORE_DATABASE')!=='probe' || getenv('OCN_BACKUP_DIR')!=='/var/www/vault'
    || getenv('OCN_RESTORE_DIR')!=='/var/www/rehearsal') exit(2);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
require '/var/www/html/extension/ocn_backup/system/library/entity.php';
$db = new mysqli('db','root',getenv('TEST_PASSWORD'),'probe');
$db->query('CREATE DATABASE entity_demo');
$id = (int)$db->query("SELECT product_id FROM oc_product WHERE image LIKE 'catalog/%.jpg' ORDER BY product_id LIMIT 1")->fetch_row()[0];
if (!$id) throw new RuntimeException('No sample product');
$tables = [];
foreach ($db->query('SHOW TABLES')->fetch_all() as [$t]) {
    if (!preg_match('/^oc_[a-z0-9_]+$/D',$t)) throw new RuntimeException('table');
    $db->query("CREATE TABLE entity_demo.$t LIKE probe.$t");
    $where = '';
    if (str_starts_with($t,'oc_product') && $db->query("SHOW COLUMNS FROM $t LIKE 'product_id'")->num_rows) {
        $where = " WHERE product_id<>$id";
        if ($t==='oc_product_related') $where.=" AND related_id<>$id";
    } elseif ($t==='oc_seo_url') $where=" WHERE NOT (" . chr(96) . "key" . chr(96) . "='product_id' AND value='$id')";
    if ($where) $tables[]=$t;
    $db->query("INSERT INTO entity_demo.$t SELECT * FROM probe.$t$where");
}
putenv('OCN_DB_HOST=db');
putenv('OCN_DB_USER=root');
putenv('OCN_DB_PASSWORD='.getenv('TEST_PASSWORD'));
putenv('OCN_WEBROOT=/var/www/html');
putenv('OCN_ENTITY_IMAGES=/var/www/rehearsal/web/image');
$args=['probe','entity_demo','oc_','product',$id];
$plan=\OcnBackup\Entity::run(...$args);
if ($plan['state']!=='ready') throw new RuntimeException(implode(',',$plan['blockers']));
$result=\OcnBackup\Entity::run(...array_merge($args,[$plan['digest'],'TESTED_BACKED_UP_OFFLINE']));
if ($result['state']!=='applied') throw new RuntimeException('apply');
foreach (array_keys($result['tables']) as $table) {
    $read=function ($schema) use ($db,$table) {
        $rows=$db->query("SELECT * FROM $schema.$table")->fetch_all();
        sort($rows);
        return $rows;
    };
    if ($read('probe')!==$read('entity_demo')) throw new RuntimeException($table);
}
echo 'PASS demo product ', $id, ', ',count($result['tables'])," tables identical after restoration\n";
