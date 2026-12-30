<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_RESTORE_DATABASE')!=='probe'||!getenv('ACCEPT_CASE'))exit(2);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->set_charset('utf8mb4');
$tables=['oc_product','oc_product_description','oc_product_image'];
if ($argv[1]==='setup') {
    foreach ($tables as $name) $db->query("GRANT UPDATE ON opencart.$name TO 'recover'@'%'");
    $db->query("UPDATE oc_product SET model='OCN-2026',quantity=87,price=479.90,image='catalog/demo/iphone_1.jpg' WHERE product_id=28");
    $db->query("UPDATE oc_product_description SET name='Смартфон · новая серия',meta_title='Новая серия' WHERE product_id=28 AND language_id=1");
    $db->query("UPDATE oc_product_image SET image='catalog/demo/iphone_1.jpg' WHERE product_id=28 ORDER BY product_image_id LIMIT 1");
}
$rows=[];
foreach ($tables as $name) {
    $rows[$name]=$db->query("SELECT * FROM $name ORDER BY 1,2")->fetch_all();
}
$hash=hash('sha256',serialize($rows));
if ($argv[1]==='setup') file_put_contents('/tmp/field-check',$hash);
elseif ($argv[1]!=='verify'||$hash!==file_get_contents('/tmp/field-check')) throw new RuntimeException('Mismatch');
else echo "PASS original products, descriptions and gallery after undo\n";
