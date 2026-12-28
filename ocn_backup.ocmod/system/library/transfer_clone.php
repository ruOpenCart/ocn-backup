<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;

require_once __DIR__.'/transfer_sandbox.php';

final class TransferClone {
    // Sorted unprefixed table names from pristine 4.1.0.4 installations, including RE default installations.
    private const SCHEMA = 'f934151c9b338e9e4f13696b20912eacb5774c5cb268a559419693578475ca1a';
    private const RE = ['ocn_admin','ocn_benefits','ocn_captcha_yandex','ocn_cdek','ocn_collections','ocn_currency_cbr',
        'ocn_exchange','ocn_feedback','ocn_filters','ocn_footer','ocn_language_russian','ocn_menu_builder','ocn_metrika',
        'ocn_pochta','ocn_popular','ocn_privacy','ocn_promotions','ocn_quick_order','ocn_restock','ocn_search',
        'ocn_security','ocn_seo','ocn_slider','ocn_theme_ai_simple','ocn_wall','ocn_yml'];

    private static function edition(TransferSource $snapshot, bool $clean): array {
        $packages = $metadata = [];
        foreach ($snapshot->entries() as $path=>$entry) {
            if (str_starts_with($path, 'web/extension/') && $path !== 'web/extension/index.html') {
                Transfer::check(preg_match('~^web/extension/([a-z0-9_]+)/(.+)$~D', $path, $parts) === 1, 'extension');
                if ($parts[1] === 'ocn_backup') continue; // never deployed in the clone
                $packages[$parts[1]] = true;
                if ($parts[2] === 'install.json') $metadata[$parts[1]] = $entry['sha256'];
            }
            if ($clean && $entry['group'] === 'documents') {
                Transfer::check(in_array($path, ['storage/upload/index.html','storage/download/index.html'], true), 'seed_documents');
            }
        }
        Transfer::check(isset($packages['opencart'],$packages['ocmod']), 'extension');
        unset($packages['opencart'],$packages['ocmod']);
        ksort($metadata);
        $names = array_keys($packages);
        sort($names);
        $re2 = [...self::RE,'ocn_updater'];
        sort($re2);
        if (isset($packages['ocn_language_russian'])) $metadata['language_present'] = true;
        $variant = match ($names) {
            [], ['ocn_language_russian'] => 'stock',
            ['ocn_theme_ai_simple'], ['ocn_language_russian','ocn_theme_ai_simple'] => 'ai',
            self::RE => 're1', $re2 => 're2',
            default => throw new TransferFailure('extension')
        };
        return [$variant,$metadata];
    }

    public static function validate(TransferSource $source, TransferSource $seed): string {
        self::isolated();
        $p = $seed->meta['prefix'];
        $names = array_diff(array_map(static fn($name)=>substr($name,strlen($p)), array_keys($seed->ranges)),
            ['ocn_settings_history','ocn_backup_key']);
        sort($names, SORT_STRING);
        Transfer::check($seed->id !== $source->id && $seed->meta['server'] === $source->meta['server']
            && hash('sha256',implode(',',$names)) === self::SCHEMA && count($seed->ranges) === count($source->ranges), 'clone_schema');
        foreach ($source->ranges as $table => $range) {
            Transfer::check(($seed->ranges[$table]['schema'] ?? '') === $range['schema'], 'clone_schema');
        }
        $edition = self::edition($seed,true);
        Transfer::check($edition === self::edition($source,false), 'clone_edition');
        foreach (['customer','address','order','order_product','session'] as $table) {
            Transfer::check($seed->meta['tables'][$p.$table]['rows'] === 0, 'seed_used');
        }
        Transfer::check($seed->meta['tables'][$p.'user']['rows'] === 1, 'seed_used');
        $password = (string)getenv('OCN_CLONE_PASSWORD');
        Transfer::check(strlen($password) >= 16 && strlen($password) <= 72 && preg_match('/^[A-Za-z0-9_-]+$/D', $password), 'clone_password');
        return $edition[0];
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

    private static function cleanFiles(TransferSource $seed): \Generator {
        foreach ($seed->entries() as $path=>$entry) {
            if (in_array($entry['group'],['documents','logs'],true)
                || in_array($path,['web/config.php','web/admin/config.php','web/index.php','web/admin/index.php','web/cron.php'],true)
                || preg_match('~/(?:\.env(?:\..*)?|\.htaccess|\.user\.ini|php\.ini)$~i', $path)) continue;
            if (str_starts_with($path,'web/extension/') && !preg_match('~^web/extension/(?:opencart|ocn_theme_ai_simple|ocn_language_russian)/~', $path)) continue;
            yield $path=>$entry;
        }
    }

    public static function populate(mysqli $db, TransferSource $source, TransferSource $seed, string $target, string $variant): array {
        self::isolated();
        $database = $db->query('SELECT DATABASE()')->fetch_row()[0];
        $live = (string)getenv('OCN_DB_DATABASE');
        Transfer::check($live !== '' && is_string($database) && strcasecmp($live,$database) !== 0
            && !$db->query('SHOW TABLES')->num_rows, 'clone_target');
        $p = $source->meta['prefix'];
        $counts = [];
        // Every other relation gets DDL only, including settings, session, user and all integration queues.
        $seed->extractTables($db, array_keys($seed->ranges), [
            'language','currency','layout','layout_route','order_status','user_group','country','zone','address_format',
            'customer_group','customer_group_description','stock_status','weight_class','weight_class_description',
            'length_class','length_class_description','tax_class','tax_rate','tax_rule','geo_zone','zone_to_geo_zone'
        ]);
        $test = 'OCN TEST';
        $theme = $variant === 'stock' ? 'basic' : 'ai_simple';
        $settings = ['name'=>$test, 'owner'=>$test, 'email'=>'admin@example.invalid', 'theme'=>$theme, 'layout_id'=>4,
            'country_id'=>222,'zone_id'=>3563, 'timezone'=>'UTC','language_catalog'=>'en-gb','language_admin'=>'en-gb',
            'currency'=>'USD','length_class_id'=>1,'weight_class_id'=>1, 'pagination'=>10,'pagination_admin'=>10,
            'session_expire'=>3600,'session_samesite'=>'Strict','customer_group_id'=>1,'login_attempts'=>5,
            'product_description_length'=>100, 'logo'=>'opencart-logo.png','icon'=>'cart.png', 'error_log'=>0,'error_display'=>0,
            'error_filename'=>'error.log','encryption'=>bin2hex(random_bytes(24))];
        // Known local defaults for typed tax and image APIs. Never copy source settings.
        $settings['tax'] = 0;
        foreach (['product'=>228,'thumb'=>320,'popup'=>640,'additional'=>74,'category'=>80,'cart'=>47,
            'compare'=>90,'related'=>200,'wishlist'=>47,'location'=>268,'article'=>360,'topic'=>180] as $use=>$size) {
            $settings['image_'.$use.'_width'] = $settings['image_'.$use.'_height'] = $size;
        }
        $insert = $db->prepare("INSERT INTO ".$p."setting SET store_id=0,code=?,".chr(96)."key".chr(96)."=?,value=?,serialized=?");
        foreach ($settings as $key=>$value) $insert->execute(['config','config_'.$key,$value,0]);
        $description = [];
        foreach ($db->query("SELECT language_id FROM ".$p."language") as $language) {
            $description[$language['language_id']] = ['meta_title'=>$test,'meta_description'=>$test,'meta_keyword'=>''];
        }
        $insert->execute(['config','config_description',json_encode($description,JSON_THROW_ON_ERROR),1]);
        if ($theme === 'ai_simple') {
            $db->query("INSERT INTO ".$p."extension SET extension='ocn_theme_ai_simple',type='theme',code='ai_simple'");
            $insert->execute(['theme_ai_simple','theme_ai_simple_status','1',0]);
            $db->query("INSERT INTO ".$p."startup SET code='ocn_theme_ai_simple',description='Test theme',action='catalog/extension/ocn_theme_ai_simple/startup/plain',status=1,sort_order=0");
        }
        $password = getenv('OCN_CLONE_PASSWORD');
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare("INSERT INTO ".$p."user SET user_group_id=1,date_added=NOW(),username='ocntest',password=?,firstname='OCN',lastname='TEST',email='admin@example.invalid',status=1");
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
        self::checkPrivacy($db,$p);
        foreach (['web','web/admin','web/image','web/image/cache','storage','storage/backup','storage/cache','storage/download',
            'storage/logs','storage/marketplace','storage/session','storage/upload'] as $directory) {
            Transfer::check(mkdir("$target/$directory",0700), 'directory');
        }
        $seed->extractFiles(self::cleanFiles($seed), $target);
        Transfer::check(mkdir("$target/storage/launch",0700), 'directory');
        // Original entry points live outside the document root. Only guarded wrappers are public.
        foreach ($seed->entries() as $path=>$entry) {
            if (!in_array($path,['web/index.php','web/admin/index.php'],true)) continue;
            $name = $path === 'web/index.php' ? 'catalog' : 'admin';
            $seed->extractFiles([$path=>$entry], "$target/storage/launch");
            TransferSandbox::wrap($target,$name);
        }
        return $counts;
    }

    /** Reject unexpected writes before the first HTTP probe and again before publication. */
    public static function checkPrivacy(mysqli $db, string $p): void {
        foreach (['api','session','customer_token','user_token','customer_login','customer_transaction','cron','event','subscription'] as $table) {
            Transfer::check(!$db->query("SELECT 1 FROM $p$table LIMIT 1")->num_rows,'clone_privacy');
        }
        foreach ([
            'customer'=>"password<>'' OR token<>'' OR code<>'' OR ip<>'' OR status<>0 OR newsletter<>0",
            'order'=>"transaction_id<>'' OR payment_method<>'{}' OR shipping_method<>'{}' OR payment_custom_field<>'{}' OR ip<>''"
        ] as $table=>$forbidden) {
            $id = $table.'_id';
            Transfer::check(!$db->query("SELECT 1 FROM $p$table WHERE $forbidden OR telephone<>'0000000000'
                OR email<>CONCAT('test',$id,'@example.invalid') LIMIT 1")->num_rows,'clone_privacy');
        }
        Transfer::check(!$db->query("SELECT 1 FROM ".$p."setting WHERE code NOT IN ('config','theme_ai_simple')
            OR ".chr(96)."key".chr(96)." REGEXP '(smtp|payment|webhook|token|api_key|password)' LIMIT 1")->num_rows,'clone_privacy');
    }
}
