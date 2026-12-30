<?php
declare(strict_types=1);
namespace OcnUpdater;
use OcnBackup\Runtime;
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||getenv('ACCEPT_CASE')!=='stock') exit(2);
function verify170(bool $ok,string $label):void{if(!$ok)throw new \LogicException($label);}
function rename(string $from,string $to):bool{
    $ok=\rename($from,$to);
    if ($ok && ($GLOBALS['mode']??'')==='interrupt' && str_ends_with($to,'/install.json')) exit(73);
    return $ok;
}
umask(0077);
chdir('/var/www/html');
require 'admin/config.php';
define('VERSION','4.1.0.4');
require DIR_SYSTEM.'library/db.php';
require DIR_SYSTEM.'library/db/mysqli.php';
require '/opt/updater-dev/components.php';
putenv('OCN_BACKUP_INSTALL_OFFLINE=1');
$db=new \Opencart\System\Library\DB('mysqli','db','root',getenv('TEST_PASSWORD'),DB_DATABASE,'3306');
$service=new Components($db);
$mode=$argv[1]??'';
$code='ocn_backup';
$old=getenv('UPGRADE_TO');
$zip=Tree::archive($code);
$sum=hash_file('sha256','/opt/beta.zip');
$source=new Package('/opt/beta.zip',$code,$old);
$registry=fn()=>serialize([$db->query("SELECT * FROM oc_extension_install WHERE code='ocn_backup'")->rows,
    $db->query('SELECT * FROM oc_extension_path ORDER BY extension_path_id')->rows]);
if ($mode==='recover') {
    verify170(!interface_exists('OcnBackup\IndependentInstaller',false),'fresh process');
    $service->recoverBackup();
    verify170(hash_file('sha256',$zip)===$sum && $registry()===file_get_contents('/tmp/before170'),'registration');
    Tree::verify($code,$source);
    verify170(!$db->query("SELECT * FROM oc_ocn_snapshots WHERE code='ocn_backup'")->rows,'pending');
    echo "PASS independent recovery, archive, registration and paths\n";
    exit;
}
if(!class_exists('OcnBackup\Writers',false)) require_once DIR_EXTENSION.'ocn_backup/system/guard.php';
require_once DIR_EXTENSION.'ocn_backup/system/library/runtime.php';
$engine=Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$copy=$engine->status()['copies'][0];
$target='/tmp/synthetic.zip';
if ($mode==='') {
    $db->query("CREATE TABLE IF NOT EXISTS oc_ocn_updater(id INT PRIMARY KEY,phase VARCHAR(20)) ENGINE=InnoDB");
    $engine->protect($copy['id'],$copy['sha256'],1);
    $db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'");
    $db->query("INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_maintenance',value='1',serialized=0");
    // The file-only fixture switch does not register paths. Recreate the installer's path inventory.
    $id=(int)$db->query("SELECT extension_install_id FROM oc_extension_install WHERE code='ocn_backup'")->row['extension_install_id'];
    verify170($id>0,'id');
    $paths=[];
    foreach ($source->files as $file=>$_) for($p=$code.'/'.$file;$p!=='.';$p=dirname($p))$paths[$p]=true;
    $db->query("DELETE FROM oc_extension_path WHERE extension_install_id=$id");
    foreach(array_keys($paths) as $p)$db->query("INSERT INTO oc_extension_path SET extension_install_id=$id,path='".$db->escape($p)."'");
    file_put_contents('/tmp/before170',$registry());
    $meta=$source->meta;
    $meta['version']='1.7.0';
    $meta['ocn_schema']['from']=[$old];
    $z=new \ZipArchive();
    verify170($z->open($target,\ZipArchive::CREATE)===true,'zip');
    foreach($source->files as $file=>$bytes)$z->addFromString($file,$file==='install.json'?json_encode($meta):$bytes);
    $z->addFromString('system/library/fixture.php','<?php // fixture');
    $z->close();
    foreach(['interrupt'=>73,'recover'=>0,'finish'=>0] as $case=>$expected){
        passthru('php /opt/bridge170.php '.$case,$rc);
        verify170($rc===$expected,$case);
    }
    exit;
}
$service->installBackup($engine,$old,$sum,$target,hash_file('sha256',$target),'1.7.0',$copy['id'],$copy['sha256']);
verify170($mode==='finish' && hash_file('sha256',$zip)===hash_file('sha256',$target),'switch');
Tree::verify($code,new Package($target,$code,'1.7.0'));
echo "PASS offline install after recovery with tested point and real Engine\n";
