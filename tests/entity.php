<?php
declare(strict_types=1);

if (getenv('OCN_ENTITY_TEST') !== 'disposable' || getenv('OCN_DB_HOST') !== 'db') exit(1);
ini_set('zend.exception_ignore_args', '1');
require '/schema.php';
mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
$db = new mysqli('db', 'root', getenv('OCN_DB_PASSWORD'));
$db->set_charset('utf8mb4');
foreach (['seed', 'trial', 'shop'] as $schema) $db->query("CREATE DATABASE $schema");
foreach (['/tmp/web/image/catalog', '/tmp/vault', '/tmp/probe/image/catalog'] as $dir) mkdir($dir, 0700, true);
$db->select_db('seed');
foreach (oc_db_schema() as $t) {
    $name = $t['name'];
    if (!preg_match('/^(category|order|product|seo_url|language$|option$|attribute$|customer_group$)/', $name)) continue;
    $fields = [];
    foreach ($t['field'] as $field) {
        $fields[] = "`{$field['name']}` {$field['type']}" . (!empty($field['not_null']) ? ' NOT NULL' : '')
            . (isset($field['default']) && !preg_match('/text|blob|json/i', $field['type'])
                ? " DEFAULT '" . $db->real_escape_string($field['default']) . "'" : '')
            . (!empty($field['auto_increment']) ? ' AUTO_INCREMENT' : '');
    }
    $fields[] = 'PRIMARY KEY (`' . implode('`,`', $t['primary']) . '`)';
    $db->query("CREATE TABLE oc_$name (" . implode(',', $fields) . ") ENGINE=InnoDB CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $db->query("CREATE TABLE shop.oc_$name LIKE oc_$name");
}
$db->query("INSERT INTO oc_language (language_id,code) VALUES (1,'ru-ru')");
$db->query("INSERT INTO shop.oc_language SELECT * FROM oc_language");
$db->query("INSERT INTO oc_category (category_id,parent_id,status) VALUES (3,0,0)");
$db->query("INSERT INTO oc_category_path VALUES (3,3,0)");
$db->query("INSERT INTO oc_category_description (category_id,language_id,name) VALUES (3,1,'Фото')");
$db->query("INSERT INTO oc_product (product_id,model,price,image) VALUES (7,'Синий',9,'catalog/main.png')");
$db->query("INSERT INTO oc_product_description (product_id,language_id,name) VALUES (7,1,'Цвет')");
$db->query("INSERT INTO oc_product_to_category VALUES (7,3)");
$db->query("INSERT INTO oc_product_image (product_id,image) VALUES (7,'catalog/gallery.png')");
$db->query("INSERT INTO oc_product_discount (product_id,price) VALUES (7,5)");
$db->query("INSERT INTO oc_option (option_id) VALUES (1)");
$db->query("INSERT INTO shop.oc_option SELECT * FROM oc_option");
$db->query("INSERT INTO oc_product_option (product_option_id,product_id,option_id) VALUES (1,7,1)");
$db->query("INSERT INTO oc_attribute (attribute_id) VALUES (1)");
$db->query("INSERT INTO shop.oc_attribute SELECT * FROM oc_attribute");
$db->query("INSERT INTO oc_product_attribute (product_id,language_id,attribute_id,text) VALUES (7,1,1,'Тест')");
$db->query("INSERT INTO oc_seo_url (store_id,language_id,`key`,`value`,keyword) VALUES (0,1,'path','3','photos'),(0,1,'product_id','7','blue')");
$db->query("INSERT INTO oc_order (order_id,invoice_no,invoice_prefix,total,language_id) VALUES (11,8,'OC',5,1)");
$db->query("INSERT INTO oc_order_product (order_id,product_id,quantity) VALUES (11,7,1)");
$db->query("INSERT INTO oc_order_total (order_id,title,`value`) VALUES (11,'Итого',5)");
$db->query("INSERT INTO shop.oc_order (order_id,invoice_no,invoice_prefix,total) VALUES (12,9,'OC',13)");
$db->query("INSERT INTO shop.oc_product (product_id,model) VALUES (9,'unchanged')");
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aX8AAAAASUVORK5CYII=');
$img = '/tmp/probe/image/catalog/';
$dest = '/tmp/web/image/catalog/';
file_put_contents($img . 'main.png', $png);
file_put_contents($img . 'gallery.png', $png);
function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "ok $test\n";
}
function cli(array $args, int $code = 0): array {
    $process = proc_open(array_merge(['php'], $args), [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    if (proc_close($process) !== $code) throw new RuntimeException("$out $err");
    return $code === 1 ? [] : json_decode($out, true, 32, JSON_THROW_ON_ERROR);
}
function entity(string $type, int $id, string $hash = '', int $code = 0): array {
    $args = ['/module/system/library/cli/entities.php', $hash ? 'apply' : 'plan', 'trial', 'shop', 'oc_', $type, (string)$id];
    if ($hash) $args[] = $hash;
    return cli($args, $code);
}
$backup = cli(['/module/system/backup.php', 'create', 'seed', 'oc_', 'database']);
cli(['/module/system/backup.php', 'restore', 'trial', $backup['id'], $backup['sha256']]);
check(in_array('dependency:category', entity('product', 7, '', 2)['blockers']), 'trial import and missing category');
$cat = entity('category', 3);
check($cat['tables']['oc_seo_url'] === 1, 'category SEO');
check(in_array('confirmation', entity('category', 3, $cat['digest'], 2)['blockers']), 'explicit consent');
putenv('OCN_ENTITY_CONFIRM=TESTED_BACKED_UP_OFFLINE');
$db->query("CREATE USER 'reader'@'%' IDENTIFIED BY '" . $db->real_escape_string(getenv('OCN_DB_PASSWORD')) . "'");
$db->query("GRANT SELECT ON trial.* TO 'reader'@'%'");
$db->query("GRANT SELECT ON shop.* TO 'reader'@'%'");
putenv('OCN_DB_USER=reader');
check(in_array('permission:category', entity('category', 3, $cat['digest'], 2)['blockers']), 'read-only account');
putenv('OCN_DB_USER=root');
check(in_array('changed', entity('category', 3, str_repeat('0', 64), 2)['blockers']), 'wrong approval');
check(entity('category', 3, $cat['digest'])['state'] === 'applied', 'category');
$db->query("UPDATE shop.oc_category SET status=1 WHERE category_id=3");
check(in_array('dependency:category', entity('product', 7, '', 2)['blockers']), 'changed foreign row');
$db->query("UPDATE shop.oc_category SET status=(SELECT status FROM trial.oc_category WHERE category_id=3) WHERE category_id=3");
file_put_contents($dest . 'gallery.png', 'conflict');
check(in_array('image_conflict', entity('product', 7, '', 2)['blockers']), 'different bytes');
unlink($dest . 'gallery.png');
symlink($img . 'gallery.png', $dest . 'gallery.png');
check(in_array('image_destination', entity('product', 7, '', 2)['blockers']), 'symlink rejected');
unlink($dest . 'gallery.png');
$plan = entity('product', 7);
$db->query("UPDATE trial.oc_product SET image='../catalog/main.png' WHERE product_id=7");
check(in_array('image_path', entity('product', 7, $plan['digest'], 2)['blockers']), 'image traversal');
$db->query("UPDATE trial.oc_product SET image='catalog/main.png' WHERE product_id=7");
file_put_contents($img . 'main.png', $png . 'extra');
check(in_array('changed', entity('product', 7, $plan['digest'], 2)['blockers']), 'changed image');
file_put_contents($img . 'main.png', $png);
$db->query("UPDATE trial.oc_product SET price=10 WHERE product_id=7");
check(in_array('changed', entity('product', 7, $plan['digest'], 2)['blockers']), 'changed source');
$db->query("UPDATE trial.oc_product SET price=9 WHERE product_id=7");
$db->query("ALTER TABLE shop.oc_product_discount ADD CONSTRAINT fail_insert CHECK (price>10)");
entity('product', 7, $plan['digest'], 1);
check(!$db->query('SELECT 1 FROM shop.oc_product WHERE product_id=7')->num_rows && !file_exists($dest . 'main.png'), 'transaction rollback');
$db->query("ALTER TABLE shop.oc_product_discount DROP CONSTRAINT fail_insert");
check(entity('product', 7, $plan['digest'])['state'] === 'applied', 'product');
check(file_get_contents($dest . 'main.png') === $png && file_get_contents($dest . 'gallery.png') === $png, 'images');
check(entity('product', 7, $plan['digest'], 2)['state'] === 'blocked', 'replay');
$db->query("UPDATE shop.oc_order SET invoice_no=8 WHERE order_id=12");
check(in_array('invoice', entity('order', 11, '', 2)['blockers']), 'invoice collision');
$db->query("UPDATE shop.oc_order SET invoice_no=9 WHERE order_id=12");
$order = entity('order', 11);
check(entity('order', 11, $order['digest'])['state'] === 'applied', 'order');
check(entity('order', 11, $order['digest'], 2)['state'] === 'blocked', 'existing order');
check($db->query("SELECT 1 FROM shop.oc_order WHERE order_id=12 AND total=13")->num_rows === 1
    && $db->query("SELECT 1 FROM shop.oc_product WHERE product_id=9 AND model='unchanged'")->num_rows === 1, 'unrelated rows');
foreach (['category', 'category_path', 'category_description','product_description','product_image','product_discount',
    'product_to_category','product_attribute','product_option','seo_url','order_product','order_total'] as $table) {
    check($db->query("SELECT * FROM shop.oc_$table ORDER BY 1")->fetch_all() === $db->query("SELECT * FROM seed.oc_$table ORDER BY 1")->fetch_all(), $table);
}
