<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_RESTORE_DATABASE')!=='probe'||!getenv('ACCEPT_CASE'))exit(2);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->set_charset('utf8mb4');
if ($argv[1]==='maintenance') {
    require_once '/var/www/html/extension/ocn_backup/system/library/engine.php';
    $engine = new \OcnBackup\Engine($db,getenv('OCN_BACKUP_DIR'),'1.5.0','oc_');
    $limited = new mysqli('db',getenv('OCN_ENTITY_USER'),getenv('OCN_ENTITY_PASSWORD'),'opencart');
    $limitedEngine = new \OcnBackup\Engine($limited,getenv('OCN_BACKUP_DIR'),'1.5.0','oc_');
    $denied = static function ($engine,$expected) {
        try { $engine->assertEntityTriggers(['oc_product']); }
        catch (RuntimeException $e) { if ($e->getMessage()===$expected) return; throw $e; }
        throw new RuntimeException('Missing trigger guard');
    };
    $engine->assertEntityTriggers(['oc_product']);
    $denied($limitedEngine,'metadata');
    $db->query('CREATE TRIGGER ocn_test_safety BEFORE INSERT ON oc_product FOR EACH ROW SET NEW.status=NEW.status');
    try { $denied($engine,'trigger'); }
    finally { $db->query('DROP TRIGGER ocn_test_safety'); }
    echo "PASS limited metadata and trigger denied\n";
    $db->begin_transaction();
    // The parent exists on both sides. Only the trial database has the child and the order.
    foreach (['opencart','probe'] as $base) {
        $db->query("INSERT INTO $base.oc_category SET category_id=92001,parent_id=0,status=1");
        $db->query("INSERT INTO $base.oc_category_path (category_id,path_id,`level`) VALUES (92001,92001,0)");
        $db->query("INSERT INTO $base.oc_category_description SET category_id=92001,language_id=1,name='Fixture'");
    }
    $db->query("INSERT INTO probe.oc_category SET category_id=92002,parent_id=92001,status=1");
    $db->query("INSERT INTO probe.oc_category_path (category_id,path_id,`level`) VALUES (92002,92001,0),(92002,92002,1)");
    $db->query("INSERT INTO probe.oc_category_description (category_id,language_id,name)
        SELECT 92002,language_id,IF(code='ru-ru','Чехлы','Cases') FROM probe.oc_language WHERE code IN ('en-gb','ru-ru')");
    $db->query("INSERT INTO probe.oc_category_to_store SET category_id=92002,store_id=0");
    $db->query("INSERT INTO probe.oc_seo_url SET seo_url_id=92002,store_id=0,language_id=1,
        `key`='path',`value`='92001_92002',keyword='fixture-cases'");
    $db->query("INSERT INTO probe.oc_order SET order_id=93001,invoice_no=150,invoice_prefix='RC-',transaction_id='fixture-150',
        language_id=1,language_code='en-gb',order_status_id=1,currency_id=1,currency_code='USD',currency_value=1,
        total=25,store_name='Fixture',date_added=NOW(),date_modified=NOW()");
    $db->query("INSERT INTO probe.oc_order_product (order_product_id,order_id,product_id,name,model,quantity,price,total)
        VALUES (93101,93001,28,'Phone','RC28',2,10,20),(93102,93001,42,'Device','RC42',1,5,5)");
    $db->query("INSERT INTO probe.oc_order_option (order_option_id,order_id,order_product_id,product_option_id,product_option_value_id,name,`value`,`type`)
        SELECT 93201,93001,93102,product_option_id,product_option_value_id,'Size','Small','select'
        FROM probe.oc_product_option_value WHERE product_id=42 ORDER BY product_option_value_id LIMIT 1");
    if ($db->affected_rows!==1) throw new RuntimeException('Missing demo option');
    $db->query("INSERT INTO probe.oc_order_total SET order_total_id=93301,order_id=93001,code='total',title='Total',`value`=25");
    $db->query("INSERT INTO probe.oc_order_history SET order_history_id=93401,order_id=93001,order_status_id=1,
        notify=0,comment='Fixture',date_added=NOW()");
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'");
    $db->query("INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_maintenance',value='1',serialized=0");
    $db->commit();
    exit;
}
if ($argv[1]!=='check') exit(2);
$tables=0;
foreach ($db->query("SHOW TABLES")->fetch_all() as [$name]){
    if (!preg_match('/^oc_(product(?:_[a-z_]+)?|seo_url|category(?:_description|_path|_filter|_to_layout|_to_store)?|order(?:_product|_option|_history|_subscription|_total)?)$/D',$name))continue;
    $read=function ($base) use ($name,$db) {
        $rows=$db->query("SELECT * FROM $base.$name")->fetch_all();
        sort($rows);
        return $rows;
    };
    if ($read('probe')!==$read('opencart'))throw new RuntimeException($name);
    ++$tables;
}
if ($tables<29)throw new RuntimeException('tables');
echo "PASS restored product 28, category 92002, order 93001, $tables identical tables\n";
