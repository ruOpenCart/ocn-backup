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
$schedule=hash_file('sha256',getenv('OCN_BACKUP_DIR').'/.schedule.json');
if ($mode==='') file_put_contents('/tmp/schedule170',$schedule);
else verify170(hash_equals(file_get_contents('/tmp/schedule170'),$schedule),'schedule');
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
$target='/opt/stable.zip';
verify170($old==='1.7.0-rc.1' && $sum==='ee2080e73fc7d93acebbe34d0d8af4710f7d29d72c6d1ffe311412f008963910','RC');
verify170(hash_file('sha256',$target)==='eb87ec3f3c5364c6e0562750d348fd38c5d325070e0436bd049349b6ac89e7f2','stable ZIP');
if ($mode==='repeat') {
    verify170(json_decode(file_get_contents(DIR_EXTENSION.'ocn_backup/install.json'),true)['version']==='1.7.0','new reader');
    require_once DIR_EXTENSION.'ocn_backup/system/library/schedule.php';
    $settings=(new \OcnBackup\Schedule($engine))->status();
    verify170($settings['enabled'] && $settings['daily']===9 && $settings['weekly']===3 && $settings['time']==='04:25','settings');
    echo "PASS schedule hash and settings after restart\n";
    $engine->assertTestedPoint($copy['id'],$copy['sha256']);
    $db->query("CREATE DATABASE probe_rc CHARACTER SET utf8mb4");
    $secret=bin2hex(random_bytes(24));
    $db->query("CREATE USER 'trial_rc'@'%' IDENTIFIED BY '$secret'");
    $db->query("GRANT SELECT, INSERT, CREATE ON probe_rc.* TO 'trial_rc'@'%'");
    $dir='/tmp/rehearsal_rc';
    verify170(mkdir($dir,0700) && count(scandir($dir))===2,'new target');
    putenv('OCN_RESTORE_DIR='.$dir);
    putenv('OCN_RESTORE_DATABASE=probe_rc');
    $reader=Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,'trial_rc',$secret,'probe_rc',DB_PREFIX);
    $result=$reader->restore($copy['id'],$copy['sha256'],DB_DATABASE);
    $manifest=getenv('OCN_BACKUP_DIR').'/'.$copy['id'].'/manifest.json';
    verify170(hash_file('sha256',$manifest)===$copy['sha256'],'manifest');
    $meta=json_decode(file_get_contents($manifest),true);
    $signature=static function(string $schema,string $table)use($db){
        $set=[];
        foreach($db->query("SELECT * FROM $schema.`$table`")->rows as $row)$set[]=hash('sha256',serialize($row));
        sort($set,SORT_STRING);
        return $set;
    };
    $count=0;
    foreach($meta['tables'] as $name=>$table){
        verify170((bool)preg_match('/^oc_[a-zA-Z0-9_]+$/D',$name),'name');
        $rows=$signature('probe',$name);
        verify170(count($rows)===$table['rows'] && $rows===$signature('probe_rc',$name),'rows '.$name);
        $count+=count($rows);
    }
    foreach (\OcnBackup\Files::entries(dirname($manifest),$meta['files']) as $path=>$entry) {
        verify170(hash_file('sha256',"$dir/$path")===$entry['sha256'],'file');
    }
    echo "PASS fresh reader repeat ",count($meta['tables'])," tables, $count row hashes, ",$result['files']," files, stable ",hash_file('sha256',$target),"\n";
    exit;
}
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
    foreach(['interrupt'=>73,'recover'=>0,'finish'=>0,'repeat'=>0] as $case=>$expected){
        passthru('php /opt/bridge170.php '.$case,$rc);
        verify170($rc===$expected,$case);
    }
    exit;
}
$service->installBackup($engine,$old,$sum,$target,hash_file('sha256',$target),'1.7.0',$copy['id'],$copy['sha256']);
verify170($mode==='finish' && hash_file('sha256',$zip)===hash_file('sha256',$target),'switch');
Tree::verify($code,new Package($target,$code,'1.7.0'));
echo "PASS offline install after recovery with tested point and real Engine\n";
