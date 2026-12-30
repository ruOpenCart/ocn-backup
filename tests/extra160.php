<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_RESTORE_DATABASE')!=='probe'||!getenv('ACCEPT_CASE'))exit(2);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->set_charset('utf8mb4');
if ($argv[1]==='setup') {
    $db->query("GRANT UPDATE (value) ON opencart.oc_setting TO 'recover'@'%'");
    $db->query("INSERT INTO probe.oc_customer SET customer_id=91001,customer_group_id=1,store_id=0,language_id=1,
        firstname='Sample',lastname='Example',email='fixture@example.invalid',telephone='100',password='CANARY',
        token='CANARY',code='CANARY',custom_field='CANARY',ip='192.0.2.1',newsletter=1,status=1,safe=1,commenter=1,date_added=NOW()");
    $db->query("INSERT INTO probe.oc_customer_token SET customer_id=91001,code='CANARY',type='test',date_added=NOW()");
    $db->query("INSERT INTO probe.oc_address SET address_id=91001,customer_id=91001,firstname='Example',lastname='Example',
        address_1='Sample street',city='Test',country_id=222,zone_id=0,custom_field='CANARY'");
    $db->query("INSERT INTO probe.oc_customer SET customer_id=91002,customer_group_id=1,language_id=1,email='duplicate@example.invalid',date_added=NOW()");
    $db->query("INSERT INTO oc_customer SET customer_id=91003,customer_group_id=1,language_id=1,email='duplicate@example.invalid',date_added=NOW()");
    $db->query("INSERT INTO probe.oc_manufacturer SET manufacturer_id=91004,name='Sample',image='catalog/demo/htc_touch_hd_1.jpg'");
    $db->query("INSERT INTO probe.oc_information SET information_id=91005,status=1");
    $db->query("INSERT INTO probe.oc_information_description (information_id,language_id,title,description)
        SELECT 91005,language_id,'Example','Page text' FROM probe.oc_language WHERE code IN ('en-gb','ru-ru')");
    foreach (['manufacturer'=>91004,'information'=>91005] as $type=>$id) {
        $db->query("INSERT INTO probe.oc_{$type}_to_store SET {$type}_id=$id,store_id=0");
        $db->query("INSERT INTO probe.oc_{$type}_to_layout SET {$type}_id=$id,store_id=0,layout_id=1");
        $db->query("INSERT INTO probe.oc_seo_url SET seo_url_id=$id,store_id=0,language_id=1,`key`='{$type}_id',`value`='$id',keyword='sample-$type'");
    }
    $db->query("INSERT INTO probe.oc_manufacturer SET manufacturer_id=91006,name='Orphan'");
    $db->query("INSERT INTO probe.oc_manufacturer_to_store SET manufacturer_id=91006,store_id=888888");
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_product_count'");
    $db->query("UPDATE oc_setting SET value='33' WHERE store_id=0 AND `key`='config_pagination'");
    $db->query("UPDATE probe.oc_setting SET value='12' WHERE store_id=0 AND `key`='config_pagination'");
    $db->query("UPDATE probe.oc_setting SET value='CANARY',serialized=1 WHERE `key`='config_stock_display'");
    $db->query("INSERT INTO probe.oc_setting SET code='config',`key`='config_test_secret',value='CANARY',store_id=0");
    $db->query("INSERT INTO oc_setting SET code='config',`key`='config_test_secret',value='local',store_id=0");
    exit;
}
if ($argv[1]!=='verify')exit(2);
foreach ([
    "oc_customer WHERE customer_id=91001 AND firstname='Sample' AND email='fixture@example.invalid' AND status=0 AND newsletter=0
        AND safe=0 AND commenter=0 AND token='' AND code='' AND password='' AND ip='' AND custom_field='{}'"=>1,
    "oc_address WHERE customer_id=91001 AND address_id=91001 AND custom_field='{}' AND country_id=222"=>1,
    "oc_customer_token WHERE customer_id=91001"=>0,
    "oc_information WHERE information_id=91005 AND status=0"=>1,
    "oc_information_description WHERE information_id=91005 AND description='Page text'"=>2,
    "oc_manufacturer WHERE manufacturer_id=91004 AND name='Sample' AND image='catalog/demo/htc_touch_hd_1.jpg'"=>1,
    "oc_seo_url WHERE keyword IN ('sample-manufacturer','sample-information')"=>2,
    "oc_setting WHERE store_id=0 AND `key`='config_product_count'"=>0,
    "oc_setting WHERE store_id=0 AND `key`='config_pagination' AND value='33'"=>1,
    "oc_setting WHERE store_id=0 AND `key`='config_test_secret' AND value='local'"=>1
] as $query=>$expected) {
    if ((int)$db->query("SELECT COUNT(*) FROM $query")->fetch_row()[0]!==$expected)throw new RuntimeException(strtok($query,' '));
}
echo "PASS disabled customer, no secrets, address, manufacturer, translations, disabled page, SEO, unchanged local settings\n";
