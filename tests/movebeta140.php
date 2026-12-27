<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Transfer,Vault};

if (PHP_SAPI!=='cli' || getcwd()!=='/var/www/html' || !is_file('/package.zip')
    || !in_array(getenv('SIDE'),['origin','destination'],true) || !is_file('/move.php')) exit(2);
umask(0077);
ini_set('zend.exception_ignore_args','1');
ini_set('display_errors','0');
ini_set('log_errors','0');
$stage='initialization';
set_exception_handler(static function(Throwable $e) use (&$stage): void {
    fwrite(STDERR,"FAIL ".$stage." ".get_class($e)." ".basename($e->getFile()).":".$e->getLine().PHP_EOL);
    exit(1);
});
function checkMove(bool $ok): void {
    if (!$ok) throw new LogicException('assertion');
}
function deniedMove(callable $fn): void {
    try { $fn(); } catch (RuntimeException $e) { return; }
    throw new LogicException('expected failure');
}
function orderDigest(mysqli $db): string {
    $hash=hash_init('sha256');
    foreach (['order','order_product','order_total'] as $table) {
        $rows=$db->query("SELECT * FROM oc_$table ORDER BY order_id")->fetch_all();
        checkMove(count($rows)===2);
        hash_update($hash,json_encode($rows,JSON_THROW_ON_ERROR));
    }
    return hash_final($hash);
}
require_once '/package/system/guard.php';
require_once '/package/system/library/transfer.php';
require_once '/package/system/library/vault.php';

$origin=getenv('SIDE')==='origin';
$pass=getenv('TEST_PASSWORD');
$db = new mysqli('localhost','root',$pass,$origin?'opencart':'mysql');
$db->set_charset('utf8mb4');
$location = 'http://destination:8081/';
$key=chr(96).'key'.chr(96);
if (($argv[1]??'')==='audit') {
    $stage='post-switch orders';
    $proof=json_decode(file_get_contents('/receipt/point.json'),true,8,JSON_THROW_ON_ERROR);
    if (!$origin) $db->select_db('migrated');
    checkMove(orderDigest($db)===$proof['orders']);
    $url=$db->query("SELECT value FROM oc_setting WHERE $key='config_url' AND store_id=0")->fetch_row()[0];
    checkMove($url===($origin?'http://origin:8081/':$location));
    checkMove(is_file($origin?'image/catalog/marker.txt':'/tmp/release/web/image/catalog/marker.txt'));
    echo 'PASS '.getenv('SIDE')." final orders, lines, totals and URL\n";
    exit;
}

if ($origin) {
    $stage='source orders';
    $db->query("SET SESSION sql_mode=''");
    foreach ([107,108] as $id) {
        $db->query("INSERT INTO oc_order SET order_id=$id, order_status_id=1, total=$id, store_url='http://origin:8081/', comment='SYNTHETIC-ORDER-$id'");
        $db->query("INSERT INTO oc_order_product SET order_id=$id, product_id=40, name='Test', quantity=1, price=$id, total=$id");
        $db->query("INSERT INTO oc_order_total SET order_id=$id, code='total', title='Total', value=$id");
    }
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND $key='config_url'");
    $db->query("INSERT INTO oc_setting SET store_id=0,code='config',$key='config_url',value='http://origin:8081/',serialized=0");
    file_put_contents('image/catalog/marker.txt','synthetic image');
    file_put_contents('system/storage/upload/test-document.txt','synthetic document');
    $stage='source snapshot';
    $engine=Runtime::open(getcwd(),'localhost',3306,'root',$pass,'opencart','oc_');
    $job=$engine->start('full');
    while (!in_array($job['state'],['done','failed'],true)) $job=$engine->step($job['id'],$job['cursor']);
    checkMove($job['state']==='done');
    $stage='seal';
    $id=$job['id'];
    $digest=$job['sha256'];
    $vault=new Vault($engine);
    $vault->run('keygen','','','',true);
    $vault->run('seal','',$id,$digest,true);
    $private="/tmp/source/.vault-$id.enc";
    $vault->run('verify','',$id,$digest,false);
    checkMove(copy($private,'/tmp/transit/export.enc'));
    $receipt=['id'=>$id,'sha256'=>$digest,'orders'=>orderDigest($db),'wire'=>hash_file('sha256',$private),
        'origin'=>gethostname(),'db'=>$db->query('SELECT @@hostname')->fetch_row()[0]];
    checkMove(file_put_contents('/receipt/point.json',json_encode($receipt,JSON_THROW_ON_ERROR))>0);
    checkMove(count(scandir('/tmp/transit'))===3);
    echo "PASS source full snapshot, two orders, encrypted export only\n";
    exit;
}

$stage='receipt';
$proof=json_decode(file_get_contents('/receipt/point.json'),true,8,JSON_THROW_ON_ERROR);
checkMove(gethostname()!==$proof['origin'] && $db->query('SELECT @@hostname')->fetch_row()[0]!==$proof['db']);
checkMove($db->query("SHOW DATABASES LIKE 'opencart'")->num_rows===0 && !is_dir('/tmp/source'));
$stage='encrypted transfer';
$id=$proof['id'];
$digest=$proof['sha256'];
$archive="/tmp/incoming/.vault-$id.enc";
$stream=fopen('http://origin:8080/export.enc','rb',false,stream_context_create(['http'=>['timeout'=>120,'follow_location'=>0]]));
checkMove(is_resource($stream) && file_put_contents($archive,$stream)>0);
fclose($stream);
checkMove(hash_file('sha256',$archive)===$proof['wire']);
echo 'PASS separate nodes and servers, '.filesize($archive)." encrypted bytes, independent receipt and key\n";

$stage='independent import user';
$secret=bin2hex(random_bytes(24));
$db->query("CREATE DATABASE migrated CHARACTER SET utf8mb4");
$db->query("CREATE USER 'receiver'@'localhost' IDENTIFIED BY '$secret'");
$db->query("GRANT CREATE,SELECT,INSERT,UPDATE,DELETE,REFERENCES ON migrated.* TO 'receiver'@'localhost'");
putenv('OCN_TRANSFER_DATABASE=migrated');
putenv('OCN_TRANSFER_USER=receiver');
putenv('OCN_TRANSFER_PASSWORD='.$secret);
$engine=Runtime::open(getcwd(),'localhost',3306,'receiver',$secret,'migrated','oc_');
$stage='unseal, wrong key and bad digest';
$vault=new Vault($engine);
$vault->run('restore-key','','','',true);
$local='/tmp/keys/vault.key';
file_put_contents($local,random_bytes(32));
deniedMove(fn()=>$vault->run('open','',$id,$digest,true));
checkMove(!is_dir("/tmp/incoming/$id"));
file_put_contents($local,file_get_contents('/offline/vault.key'));
deniedMove(fn()=>$vault->run('open','',$id,str_repeat('0',64),true));
checkMove(!is_dir("/tmp/incoming/$id"));
$stage='verify and open';
$vault->run('verify','',$id,$digest,false);
$vault->run('open','',$id,$digest,true);
$stage='preview and changed URL';
$transfer=new Transfer();
$request=['mode'=>'move','url'=>$location,'id'=>$id,'sha256'=>$digest];
$plan=$transfer->run($request,false);
checkMove($plan['ready'] && $plan['replace']['HTTP_SERVER']===$location);
$input=$request+['tested'=>true,'confirm'=>$plan['confirm']];
deniedMove(fn()=>$transfer->run(array_replace($input,['url'=>'https://other.invalid/']),true));
deniedMove(fn()=>$transfer->run(array_replace($input,['tested'=>false]),true));
checkMove(!$db->query('SHOW TABLES FROM migrated')->num_rows && count(scandir('/tmp/release'))===2);
echo "PASS wrong key, bad digest, changed destination and missing consent denied before import\n";
$stage='apply';
$result=$transfer->run($input,true);
checkMove($result['catalog'] && $result['admin_form'] && $result['orders']===2 && !$result['switched']);
deniedMove(fn()=>$transfer->run($input,true));
$stage='target checks';
$db->select_db('migrated');
checkMove(orderDigest($db)===$proof['orders']);
checkMove($db->query("SELECT value FROM oc_setting WHERE $key='config_url'")->fetch_row()[0]===$location);
checkMove(file_get_contents('/tmp/release/storage/upload/test-document.txt')==='synthetic document');
checkMove(file_get_contents('/tmp/release/web/image/catalog/marker.txt')==='synthetic image');
foreach (['config.php','admin/config.php'] as $file) {
    $config=file_get_contents('/tmp/release/web/'.$file);
    checkMove(str_contains($config,$location) && str_contains($config,'receiver') && !str_contains($config,'http://origin:'));
}
echo "PASS move ".$plan['tables']." tables ".$plan['files']." files, order checksums, documents, new configs, store and admin, occupied target denied\n";
