<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;

final class TransferClone {
    // Use only an independently prepared, stock, never-used installation as the executable base.
    // Never execute SQL, PHP, templates, assets or configuration from the source shop in this mode.
    public static function validate(TransferSource $source, TransferSource $seed): void {
        self::isolated();
        Transfer::check($seed->id !== $source->id && count($seed->ranges) === count($source->ranges), 'clone_schema');
        foreach ($source->ranges as $table => $range) {
            Transfer::check(($seed->ranges[$table]['schema'] ?? '') === $range['schema'], 'clone_schema');
        }
        foreach ([$source,$seed] as $snapshot) {
            foreach ($snapshot->entries() as $path => $entry) {
                if (preg_match('~^web/extension/([^/]+)/~', $path, $parts)) {
                    Transfer::check(in_array($parts[1], ['opencart','ocmod','ocn_backup'], true), 'extension');
                }
                if ($snapshot === $seed && $entry['group'] === 'documents') {
                    Transfer::check(in_array($path, ['storage/upload/index.html','storage/download/index.html'], true), 'seed_documents');
                }
            }
        }
        $p = $seed->meta['prefix'];
        foreach (['customer','address','order','order_product','session'] as $table) {
            Transfer::check($seed->meta['tables'][$p.$table]['rows'] === 0, 'seed_used');
        }
        Transfer::check($seed->meta['tables'][$p.'user']['rows'] === 1, 'seed_used');
        $password = (string)getenv('OCN_CLONE_PASSWORD');
        Transfer::check(strlen($password) >= 16 && strlen($password) <= 72 && preg_match('/^[A-Za-z0-9_-]+$/D', $password), 'clone_password');
    }

    public static function isolated(): void {
        Transfer::check(PHP_OS_FAMILY === 'Linux' && is_dir('/sys/class/net/lo')
            && getenv('OCN_TRANSFER_HOST') === 'localhost', 'isolation');
        // Some Linux kernels create inert GRE/IP tunnel devices even in --network none.
        foreach (array_diff(scandir('/sys/class/net'), ['.','..','lo','bonding_masters']) as $interface) {
            Transfer::check(in_array($interface, ['erspan0','gre0','gretap0','ip6_vti0','ip6gre0','ip6tnl0','ip_vti0','sit0','tunl0'], true)
                && !(intval(trim(file_get_contents("/sys/class/net/$interface/flags")), 0) & 1), 'isolation');
        }
    }

    private const KEYS = [
        'customer'=>['customer_id'], 'address'=>['address_id','customer_id'],
        'order'=>['order_id','customer_id'], 'order_product'=>['order_product_id','order_id','product_id'],
        'product'=>['product_id']
    ];

    public static function populate(mysqli $db, TransferSource $source, string $target): array {
        self::isolated();
        $p = $source->meta['prefix'];
        $test = 'OCN TEST';
        $counts = [];
        foreach (['session','api','cron','event','cart','user_login','customer_login','product','product_description',
            'product_to_store','product_to_category','product_image','product_option','product_option_value','product_discount',
            'product_related','product_attribute','review','seo_url'] as $table) {
            if (isset($source->ranges[$p.$table])) $db->query("DELETE FROM ".$p.$table);
        }
        $db->query("DELETE FROM ".$p."extension WHERE type IN ('payment','shipping','fraud','analytics','captcha','advertise','other')");
        $db->query("DELETE FROM ".$p."setting WHERE code != 'config' OR " . chr(96)."key".chr(96)
            ." REGEXP 'mail|token|password|secret|api|oauth|payment|webhook|cron|analytics|fraud|captcha|encryption|telephone|address|geocode'");
        $db->query("UPDATE ".$p."setting SET value='$test' WHERE ".chr(96)."key".chr(96)." IN ('config_name','config_meta_title','config_owner')");
        $db->query("INSERT INTO ".$p."setting SET store_id=0,code='config',".chr(96)."key".chr(96)."='config_email',value='admin@example.invalid',serialized=0");
        $password = getenv('OCN_CLONE_PASSWORD');
        Transfer::check(!password_verify($password, $db->query("SELECT password FROM ".$p."user")->fetch_row()[0]), 'clone_password');
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare("UPDATE ".$p."user SET username='ocntest',password=?,firstname='OCN',lastname='TEST',email='admin@example.invalid',status=1");
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        Transfer::check($stmt->affected_rows === 1 && password_verify($password, $db->query("SELECT password FROM ".$p."user")->fetch_row()[0]), 'login');
        foreach (self::KEYS as $table=>$keys) {
            $name = $p.$table;
            $columns = $db->query("SHOW COLUMNS FROM $name")->fetch_all(MYSQLI_ASSOC);
            $names = array_column($columns, 'Field');
            Transfer::check(!array_diff($keys, $names), 'clone_schema');
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $insert = $db->prepare("INSERT INTO $name VALUES ($placeholders)");
            $db->begin_transaction();
            foreach ($source->values($name) as $fields) {
                Transfer::check(count($fields) === count($columns), 'clone_row');
                $values = [];
                $id = $fields[array_search($keys[0], $names, true)];
                foreach ($columns as $i=>$column) {
                    $field = $column['Field'];
                    if (in_array($field, $keys, true)) {
                        Transfer::check((bool)preg_match('/^[0-9]{1,10}$/D', $fields[$i]), 'clone_id');
                        $values[] = $fields[$i];
                        continue;
                    }
                    $values[] = match ($field) {
                        'email'=>"test$id@example.invalid", 'firstname','payment_firstname','shipping_firstname'=>'Test',
                        'lastname','shipping_lastname','payment_lastname'=>"User $id",
                        'address_1','shipping_address_1','payment_address_1'=>'Test Street', 'telephone'=>'0000000000',
                        'model'=>"TEST-$id", 'name'=>"Test product $id", 'store_name'=>$test,
                        'customer_group_id','language_id','currency_id','quantity','order_status_id'=>'1',
                        'status'=> $table === 'product' ? '1' : '0', 'currency_code'=>'USD',
                        'custom_field','shipping_custom_field','payment_custom_field','payment_method','shipping_method'=>'{}',
                        default=>match (true) {
                            str_starts_with($column['Type'],'date'),str_starts_with($column['Type'],'timestamp')=>'2001-01-01',
                            preg_match('/int|decimal|float|double/', $column['Type']) === 1=>'0',
                            default=>''
                        }
                    };
                }
                $insert->execute($values);
                Transfer::check($insert->affected_rows === 1 && !$db->warning_count, 'clone_row');
                if ($table === 'product') {
                    $db->query("INSERT INTO ".$p."product_to_store SET product_id=$id,store_id=0");
                    $db->query("INSERT INTO ".$p."product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword)
                        SELECT $id,language_id,'Test $id','Test product','','Test $id','','' FROM ".$p."language");
                }
            }
            $counts[$table] = (int)$db->query("SELECT COUNT(*) FROM $name")->fetch_row()[0];
            Transfer::check($counts[$table] === $source->meta['tables'][$name]['rows'], 'clone_count');
            $db->commit();
        }
        foreach ([['order','customer','customer_id'],['address','customer','customer_id'],['order_product','order','order_id']] as [$child,$parent,$key]) {
            Transfer::check(!$db->query("SELECT 1 FROM $p$child c LEFT JOIN $p$parent p ON c.$key=p.$key WHERE c.$key<>0 AND p.$key IS NULL LIMIT 1")->num_rows, 'clone_relation');
        }
        $web = "$target/web";
        if (is_file("$web/cron.php")) Transfer::check(unlink("$web/cron.php"), 'cron');
        foreach (['index.php','admin/index.php'] as $file) {
            $path = "$web/$file";
            Transfer::check(Snapshot::regularFile($path), 'entrypoint');
            $body = file_get_contents($path);
            Transfer::check(str_starts_with($body, '<?php'), 'entrypoint');
            $guard = <<<'GUARD'
<?php
foreach (array_diff(scandir('/sys/class/net'), ['.','..','lo','bonding_masters']) as $interface) {
    if (!in_array($interface, ['erspan0','gre0','gretap0','ip6_vti0','ip6gre0','ip6tnl0','ip_vti0','sit0','tunl0'], true)
        || intval(trim(file_get_contents("/sys/class/net/$interface/flags")), 0) & 1) exit;
}
if (!in_array(PHP_SAPI, ['cli','cli-server'], true) || !is_dir('/sys/class/net/lo')
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
    || preg_match('~(?:api|cron|payment|webhook|mail)~i', $_GET['route'] ?? '')) {
    http_response_code(403);
    exit;
}
ob_start(static fn(string $html): string => preg_replace('~<body[^>]*>~i', '$0<strong>OCN TEST</strong>', $html, 1));
GUARD;
            Transfer::check(file_put_contents($path, $guard."\n".substr($body, 5)) === strlen($guard)+strlen($body)-4, 'entrypoint');
        }
        return $counts;
    }
}
