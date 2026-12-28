<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_RESTORE_DATABASE')!=='probe'||!getenv('ACCEPT_CASE'))exit(2);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
if ($argv[1]==='maintenance') {
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'");
    $db->query("INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_maintenance',value='1',serialized=0");
    exit;
}
$tables=0;
foreach ($db->query("SHOW TABLES")->fetch_all() as [$name]){
    if (!preg_match('/^oc_(product(?:_[a-z_]+)?|seo_url)$/D',$name))continue;
    $read=function ($base) use ($name,$db) {
        $rows=$db->query("SELECT * FROM $base.$name")->fetch_all();
        sort($rows);
        return $rows;
    };
    if ($read('probe')!==$read('opencart'))throw new RuntimeException($name);
    ++$tables;
}
if ($tables<17)throw new RuntimeException('tables');
echo "PASS restored product 28, $tables identical tables\n";
