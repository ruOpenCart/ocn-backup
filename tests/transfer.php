<?php
declare(strict_types=1);

use OcnBackup\{Runtime,Transfer};
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || getenv('OCN_BACKUP_DIR') !== '/tmp/transfer-vault'
    || !is_file('/core.tar') || !is_file('/package/system/guard.php') || getenv('OCN_TRANSFER_HOST') !== 'localhost'
    || is_dir('/sys/class/net/eth0')) exit(2);
umask(0077);
require '/package/system/guard.php';
require '/package/system/library/transfer.php';
function verify(bool $pass, string $label): void {
    if (!$pass) throw new LogicException($label);
}
function runCli(string $action, array|string $input, bool $success = true): array {
    $proc = proc_open([PHP_BINARY,'/package/system/backup.php','transfer',$action],
        [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    fwrite($pipes[0], is_string($input) ? $input : json_encode($input, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    foreach (['TEST_PASSWORD','OCN_TRANSFER_PASSWORD','OCN_CLONE_PASSWORD'] as $key) {
        if (getenv($key)) verify(!str_contains($output.$error, getenv($key)), 'Secret in output');
    }
    verify(!str_contains($output.$error, 'PRIVATE-CANARY'), 'Source marker in output');
    if (!$success) {
        verify($exit !== 0, "Unexpected success $action");
        return [];
    }
    if ($exit) {
        if (is_array($input) && $action === 'plan') (new Transfer())->run($input, false);
        throw new LogicException("CLI $action failed $error");
    }
    return json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
function applyPlan(array $request): array {
    $plan = runCli('plan', $request);
    verify($plan['ready'], 'Expected ready plan');
    return runCli('apply', $request + ['confirm'=>$plan['confirm'],'tested'=>true]);
}
$password = getenv('TEST_PASSWORD');
$engine = Runtime::open(getcwd(), 'localhost', 3306, 'root', $password, 'opencart', 'oc_');
$db = new mysqli('localhost','root',$password,'opencart');
$db->set_charset('utf8mb4');
$targetPass = bin2hex(random_bytes(16));
$adminPass = bin2hex(random_bytes(16));
putenv("OCN_TRANSFER_PASSWORD=$targetPass");
putenv("OCN_CLONE_PASSWORD=$adminPass");
function target(string $name): void {
    global $db,$targetPass;
    $db->query("CREATE DATABASE $name CHARACTER SET utf8mb4");
    $db->query("CREATE USER '$name'@'localhost' IDENTIFIED BY '$targetPass'");
    $db->query("GRANT CREATE,SELECT,INSERT,UPDATE,DELETE,REFERENCES ON $name.* TO '$name'@'localhost'");
    putenv("OCN_TRANSFER_DATABASE=$name");
    putenv("OCN_TRANSFER_USER=$name");
    putenv("OCN_TRANSFER_DIR=/tmp/$name");
    verify(mkdir("/tmp/$name", 0700), 'Create target');
}
function snapshot(string $parent = ''): array {
    global $engine;
    $job = $engine->start('full', [], ['gzip'=>true,'parent'=>$parent]);
    while (!in_array($job['state'], ['done','failed'], true)) $job = $engine->step($job['id'], $job['cursor']);
    verify($job['state'] === 'done', 'Snapshot failed');
    return ['id'=>$job['id'],'sha256'=>$job['sha256']];
}
$seed = snapshot();
putenv('OCN_CLONE_SEED_ID='.$seed['id']);
putenv('OCN_CLONE_SEED_SHA256='.$seed['sha256']);
echo "PASS source OpenCart 4.1.0.4 seed, ".$db->server_info." PHP ".PHP_VERSION."\n";
$db->query("SET SESSION sql_mode=''");
$db->query("INSERT INTO oc_customer SET customer_id=105,firstname='PRIVATE-CANARY',email='buyer@example.invalid',status=1");
$db->query("INSERT INTO oc_address SET address_id=106,customer_id=105,address_1='PRIVATE-CANARY'");
$db->query("INSERT INTO oc_order SET order_id=107,customer_id=105,comment='PRIVATE-CANARY'");
$db->query("INSERT INTO oc_order_product SET order_product_id=108,order_id=107,product_id=40,name='PRIVATE-CANARY'");
$db->query("UPDATE oc_customer SET password='PRIVATE-CANARY',token='PRIVATE-CANARY',telephone='PRIVATE-CANARY' WHERE customer_id=105");
$db->query("UPDATE oc_order SET transaction_id='PRIVATE-CANARY',payment_method='PRIVATE-CANARY',payment_address_1='PRIVATE-CANARY' WHERE order_id=107");
$db->query("INSERT INTO oc_setting SET store_id=0,code='payment_fixture',".chr(96)."key".chr(96)."='payment_fixture_token',value='PRIVATE-CANARY',serialized=0");
if (getenv('RESUME150') === '1') file_put_contents('image/catalog/resume.bin',str_repeat('R',16777216));
$db->query("INSERT INTO oc_setting SET store_id=0,code='config',".chr(96)."key".chr(96)."='config_url',value='http://shop/',serialized=0");
file_put_contents('system/storage/upload/secret.txt', 'PRIVATE-CANARY');
file_put_contents('image/catalog/synthetic.png','image-bytes');
$first = snapshot();
if (getenv('RESUME150') === '1') require '/resume150.php';
$focused = getenv('TRANSFER_FOCUS') === '1';
if (!$focused) {
$move = ['mode'=>'move','url'=>'https://new.example.test/path/'] + $first;
target('migration');
$result = applyPlan($move);
verify($result['catalog'] && $result['admin_form'] && $result['orders'] === 1
    && file_get_contents('/tmp/migration/storage/upload/secret.txt') === 'PRIVATE-CANARY'
    && file_get_contents('/tmp/migration/web/image/catalog/synthetic.png') === 'image-bytes'
    && str_contains(file_get_contents('/tmp/migration/web/admin/config.php'), $move['url'].'admin/')
    && $db->query("SELECT value FROM migration.oc_setting WHERE ".chr(96)."key".chr(96)."='config_url'")->fetch_row()[0] === $move['url']
    && $db->query('SELECT comment FROM migration.oc_order')->fetch_row()[0] === 'PRIVATE-CANARY', 'Move checks');
runCli('plan',$move,false);
echo "PASS migration, HTTPS, subdirectory, admin and catalog, documents, images, settings, occupied DB\n";
}
file_put_contents('index.php', "<?php file_put_contents('/tmp/source-executed','no'); exit;\n");
$working = snapshot($first['id']);
$clone = ['mode'=>'clone','url'=>'http://127.0.0.1:49172/'] + $working;
$variant = getenv('TRANSFER_VARIANT') ?: 'stock';
if (!$focused) {
target('interrupted');
putenv('OCN_TRANSFER_HOST=127.0.0.1');
runCli('plan',$clone,false);
putenv('OCN_TRANSFER_HOST=localhost');
$preview = runCli('plan', $clone);
verify($preview['clone']['variant'] === $variant, 'Wrong edition');
echo "PASS clone profile $variant\n";
$proc = proc_open([PHP_BINARY,'/package/system/backup.php','transfer','apply'],
    [['pipe','r'],['file','/dev/null','w'],['file','/dev/null','w']], $pipes);
try {
    fwrite($pipes[0], json_encode($clone + ['confirm'=>$preview['confirm'],'tested'=>true], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $until = time()+60;
    while (!$db->query('SHOW TABLES FROM interrupted')->num_rows) {
        verify(time() < $until && proc_get_status($proc)['running'], 'Clone staging');
        usleep(5000);
    }
} finally {
    proc_terminate($proc, 9);
    proc_close($proc);
}
verify(!is_file('/tmp/interrupted/web/index.php'), 'Interrupted before opening');
runCli('apply',$clone + ['confirm'=>$preview['confirm'],'tested'=>true],false);
echo "PASS isolation, interrupted clone before sanitization, refused non-empty retry\n";
}
target('clonetest');
putenv('OCN_TRANSFER_DATABASE=opencart');
runCli('plan',$clone,false);
putenv('OCN_TRANSFER_DATABASE=clonetest');
$result = applyPlan($clone);
verify($db->query('SELECT password FROM oc_customer WHERE customer_id=105')->fetch_row()[0] === 'PRIVATE-CANARY'
    && $db->query('SELECT transaction_id FROM oc_order WHERE order_id=107')->fetch_row()[0] === 'PRIVATE-CANARY','Source unchanged');
verify(is_file('/tmp/clonetest/.ready') && !file_exists('/tmp/source-executed') && !is_file('/tmp/clonetest/web/extension/ocn_updater/install.json'), 'Seed isolation');
verify($result['catalog'] && $result['admin_form'] && $result['orders'] === 1
    && $db->query("SELECT 1 FROM clonetest.oc_order o JOIN clonetest.oc_customer c ON o.customer_id=c.customer_id JOIN clonetest.oc_order_product p ON p.order_id=o.order_id WHERE c.customer_id=105 AND p.order_product_id=108")->num_rows === 1
    && !file_exists('/tmp/clonetest/storage/upload/secret.txt') && !file_exists('/tmp/clonetest/web/cron.php')
    && password_verify($adminPass, $db->query("SELECT password FROM clonetest.oc_user WHERE username='ocntest'")->fetch_row()[0])
    && !$db->query("SELECT 1 FROM clonetest.oc_api")->num_rows, 'Clone checks');
foreach ($db->query('SHOW TABLES FROM clonetest') as $row) {
    $table = array_values($row)[0];
    foreach ($db->query("SELECT * FROM clonetest.$table") as $values) {
        verify(!str_contains(serialize($values), 'PRIVATE-CANARY'), 'Clone marker');
    }
}
require '/tmp/clonetest/web/config.php';
foreach (['engine/registry','library/db','library/db/mysqli','library/cart/user'] as $class) require DIR_SYSTEM.$class.'.php';
$registry = new Opencart\System\Engine\Registry();
$registry->set('db', new Opencart\System\Library\DB(DB_DRIVER, DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT));
$registry->set('session', (object)['data'=>[]]);
$user = new Opencart\System\Library\Cart\User($registry);
verify(!$user->login('admin', $password) && $user->login('ocntest', $adminPass), 'Separate administrator login');
echo "PASS isolated clone, synthetic relationships, OpenCart login, no source PII or documents\n";
$server = proc_open([PHP_BINARY,'/package/system/backup.php','transfer','serve'],
    [['file','/dev/null','r'],['file','/dev/null','w'],['file','/dev/null','w']],$pipes);
try {
    $until=time()+60;
    while (!($socket = @fsockopen('127.0.0.1',49172))) {
        verify(time() < $until && proc_get_status($server)['running'], 'Local isolated launcher');
        usleep(50000);
    }
    fclose($socket);
    $curl = curl_init();
    curl_setopt_array($curl,[CURLOPT_TIMEOUT=>45, CURLOPT_RETURNTRANSFER=>true]);
    $searchRoute = 'index.php?route=product/search&search=Test';
    foreach ([''=>200,$searchRoute=>200,'admin/'=>200,'config.php'=>404,'index.php?route=api/cart'=>403] as $route=>$status) {
        curl_setopt($curl,CURLOPT_URL,$clone['url'].$route);
        $html=curl_exec($curl);
        verify(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===$status
            && ($status!==200 || str_contains($html,'<strong>OCN TEST</strong>'))
            && !str_contains($html,$targetPass), 'Launcher check '.$route.' HTTP '.curl_getinfo($curl,CURLINFO_RESPONSE_CODE).' errno '.curl_errno($curl));
        if ($route===$searchRoute) verify(preg_match('~Test [1-9][0-9]*~',$html)===1,'Synthetic storefront catalog');
        if (($route==='' || $route===$searchRoute) && is_dir('/capture')) {
            $public = preg_replace('~<script\b[^>]*>.*?</script\s*>~is','',$html);
            verify(!preg_match('/user_token|login_token|csrf|PRIVATE-CANARY|password=|api_token/i',$public)
                && !str_contains($public,$adminPass) && !str_contains($public,$password), 'No secrets in storefront');
            $web = '/tmp/clonetest/web';
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web,FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr($file->getPathname(),strlen($web));
                if (!preg_match('~^/(?:catalog/view/|extension/(?:opencart|ocn_theme_ai_simple)/catalog/view/|image/)[a-zA-Z0-9/_.-]+\.(?:css|png|gif|jpe?g|webp|ico|svg|woff2?|ttf)$~iD',$path)) continue;
                verify(!$file->isLink() && $file->isFile(), 'Regular static file');
                $asset = '/capture'.$path;
                if (!is_dir(dirname($asset))) mkdir(dirname($asset),0700,true);
                verify(copy($file->getPathname(),$asset),'Capture asset');
            }
            $page = $route==='' ? 'index' : 'catalog';
            verify(file_put_contents('/capture/'.$page.'.html',$public)===strlen($public),'Capture storefront');
        }
    }
} finally {
    rename('/tmp/clonetest/.ready','/tmp/clonetest/.closed');
    $end=time()+5;
    while (proc_get_status($server)['running'] && time()<$end) usleep(100000);
    if (proc_get_status($server)['running']) proc_terminate($server);
    proc_close($server);
}
echo "PASS guarded launcher, storefront, admin, denied config and API\n";
if ($focused) exit;
target('selection');
mkdir('extension/unknown');
file_put_contents('extension/unknown/test.php', '<?php exit;');
$extra = snapshot($first['id']);
runCli('plan', ['mode'=>'clone','url'=>'http://127.0.0.1/'] + $extra, false);
verify(!$db->query('SHOW TABLES FROM selection')->num_rows, 'Unknown extension refused before writes');
$db->query('CREATE TABLE oc_blob (id INT PRIMARY KEY, data BLOB, optional VARCHAR(50), label VARCHAR(50)) ENGINE=InnoDB');
$db->query("INSERT INTO oc_blob VALUES(1,X'00ffcafe',NULL,'Unicode Ж 🧪')");
$db->query('CREATE TABLE oc_attached (id INT PRIMARY KEY, owner INT, FOREIGN KEY(owner) REFERENCES oc_blob(id)) ENGINE=InnoDB');
$db->query('INSERT INTO oc_attached VALUES(1,1)');
$delta = snapshot($first['id']);
runCli('plan', ['mode'=>'clone','url'=>'http://127.0.0.1/'] + $delta, false);
$selection = ['mode'=>'select','tables'=>['oc_attached'],'files'=>['web/image/catalog/synthetic.png','storage/upload/secret.txt']] + $delta;
$plan = runCli('plan',$selection);
verify($plan['dependencies'] === ['oc_blob'] && $plan['ready'] && $plan['inherited_files']===['web/image/catalog/synthetic.png'], 'Dependencies');
runCli('apply',$selection+['confirm'=>$plan['confirm']],false);
runCli('apply',$selection+['confirm'=>str_repeat('a',64),'tested'=>true],false);
runCli('plan',['tables'=>['other_table']]+$selection,false);
runCli('plan',['files'=>['web/image/../../config.php']]+$selection,false);
verify(!runCli('plan',['files'=>['web/missing.png']]+$selection)['ready'],'Missing file');
file_put_contents('/tmp/selection/existing','keep');
verify(!runCli('plan',$selection)['ready'],'Conflict');
runCli('apply',$selection+['confirm'=>$plan['confirm'],'tested'=>true],false);
verify(file_get_contents('/tmp/selection/existing')==='keep' && !$db->query('SHOW TABLES FROM selection')->num_rows,'No overwrite');
unlink('/tmp/selection/existing');
$result = applyPlan($selection);
verify($db->query('SHOW TABLES FROM selection')->num_rows === 2 && $db->query('SELECT HEX(data),optional,label FROM selection.oc_blob')->fetch_row() === ['00FFCAFE',null,'Unicode Ж 🧪']
    && file_get_contents('/tmp/selection/web/image/catalog/synthetic.png') === 'image-bytes'
    && file_get_contents('/tmp/selection/storage/upload/secret.txt') === 'PRIVATE-CANARY' && !file_exists('/tmp/selection/web/config.php'), 'Selected only');
echo "PASS selection, FK closure, BLOB, NULL, Unicode, SQL.GZ, inherited image, missing, traversal, prefix, existing target\n";
target('onefile');
$result = runCli('wizard', "select\n".$first['id']."\n".$first['sha256']."\n[]\n[\"web/image/catalog/synthetic.png\"]\nAPPLY\n");
verify($result['files']===1 && !$db->query('SHOW TABLES FROM onefile')->num_rows,'One file');
target('onetable');
$result = applyPlan(['mode'=>'select','tables'=>['oc_blob']]+$delta);
verify($result['tables'] === ['oc_blob'] && $db->query('SHOW TABLES FROM onetable')->num_rows===1,'One table');
target('rejected');
putenv('OCN_TRANSFER_DATABASE=opencart');
runCli('plan',$move,false);
putenv('OCN_TRANSFER_DATABASE=rejected');
putenv('OCN_TRANSFER_PASSWORD=invalid');
runCli('plan',$move,false);
putenv("OCN_TRANSFER_PASSWORD=$targetPass");
putenv('OCN_TRANSFER_DIR=/var/www/html');
runCli('plan',$move,false);
symlink('/tmp/rejected','/tmp/transferlink');
putenv('OCN_TRANSFER_DIR=/tmp/transferlink');
runCli('plan',$move,false);
putenv('OCN_TRANSFER_DIR=/tmp/rejected');
file_put_contents('/tmp/transfer-vault/'.$delta['id'].'/data.sql.gz','broken',FILE_APPEND);
runCli('plan',$selection,false);
verify($db->query("SELECT comment FROM oc_order")->fetch_row()[0]==='PRIVATE-CANARY' && !$db->query('SHOW TABLES FROM rejected')->num_rows,'Source unchanged');
echo "PASS one-file wizard, one table, source protection, bad credentials, symlink, corrupted compressed copy\n";
