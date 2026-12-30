<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Vault,VaultStore,Destinations};
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!getenv('ACCEPT_CASE'))exit(2);
umask(0077);
ini_set('zend.exception_ignore_args','1');
$root='/var/www/html';
$dir=getenv('OCN_BACKUP_DIR');
putenv("OCN_WEBROOT=$root");
putenv('OCN_CORE_VERSION=4.1.0.4');
foreach (['VAULT_KEYS','VAULT_KIT','PROBE_DIR','MOCK'] as $n) {
    if (!mkdir("/tmp/$n",0700)) exit(2);
    putenv("OCN_$n=/tmp/$n");
}
require "$root/extension/ocn_backup/system/library/destinations.php";
require '/tests/vault_mock.php';
require "$root/config.php";
function checkVault(bool $ok,string $why):void { if (!$ok) throw new LogicException($why); }
function refuse(Closure $op,string $reason):void {
    try {$op();} catch(Throwable $e){ if (Vault::reason($e)===$reason) return; throw $e; }
    throw new LogicException("expected $reason");
}
$pw=bin2hex(random_bytes(16));
putenv("OCN_PROBE_PASSWORD=$pw");
putenv('OCN_PROBE_USER=vaulttrial');
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->query("CREATE USER 'vaulttrial'@'%' IDENTIFIED BY '$pw'");
$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON \x60ocnprobe%\x60.* TO 'vaulttrial'@'%'");
$engine=Runtime::open($root,'db',3306,'root',getenv('TEST_PASSWORD'),'opencart','oc_');
$keys=getenv('OCN_VAULT_KEYS');
foreach (['s3','minio'] as $name) {
    $c=['host'=>'test.invalid','directory'=>'store','region'=>'eu-central-1','bucket'=>'test-bucket',
        'user'=>'vault','password'=>bin2hex(random_bytes(24)),'max_bytes'=>268435456,'interval_hours'=>24,
        'prefix_bytes'=>$name==='s3'?67108864:1];
    file_put_contents("$keys/$name.json",json_encode($c));
    $mock[$name]=new VaultMock($name,'/tmp/MOCK');
}
$factory=fn($name)=>isset($mock[$name])?$mock[$name](...):static fn()=>throw new LogicException('unexpected provider');
$vault=new Vault($engine,$factory('s3'),true);
$vault->run('keygen','','','',true);
$worker=fn($action='dispatch')=>Destinations::worker($action,$engine,$factory)['rows'];
checkVault($worker('profiles')['s3']['ready'],'profiles');
Destinations::api($engine,['op'=>'save','rate'=>'0','providers'=>'s3,minio','tested'=>'1']);
file_put_contents("$root/system/storage/upload/audit.txt",'stage3-document');
$job=$engine->scheduled('full',static function(){});
$id=$job['id'];
$digest=$job['sha256'];
$mock['s3']->fault='interrupt';
$rows=$worker();
checkVault($rows['minio']['reason']==='quota' && !$mock['minio']->puts,'quota');
checkVault($rows['s3']['reason']==='paused' && $mock['s3']->puts===1,'interruption');
$mock['s3']->fault='';
checkVault(!$vault->run('list','s3'),'false readiness');
echo "PASS interrupted after first PUT, hidden incomplete point, quota before PUT\n";
$queue="$dir/.destinations.json";
$s=json_decode(file_get_contents($queue),true);
$s['queue'][$id]['s3']['next']=0;
file_put_contents($queue,json_encode($s));
$row=$worker()['s3'];
checkVault($row['state']==='transferred','retry '.$row['reason']);
$m=$row['s3'];
$files=glob('/tmp/MOCK/s3/*');
checkVault($m['parts']>1 && $m['reused']===1 && $m['parts']+1===$mock['s3']->puts
    && $m['used']===array_sum(array_map('filesize',$files)),'parts');
checkVault(count($vault->run('list','s3'))===1,'pagination');
echo 'PASS encrypted readback ',json_encode($m),"\n";
// Replay the same sealed archive in a separate namespace. Include the receipt.
mkdir('/tmp/MOCK/boundary');
$copy=new VaultMock('s3','/tmp/MOCK/boundary');
$limit=new Vault($engine,$copy(...),true);
$profile="$keys/s3.json";
$original=file_get_contents($profile);
$config=json_decode($original,true);
try {
    $config['prefix_bytes']=$m['used']-1;
    file_put_contents($profile,json_encode($config));
    refuse(fn()=>$limit->run('upload','s3',$id,$digest,true),'quota');
    checkVault($copy->puts===0,'one byte short');
    ++$config['prefix_bytes'];
    file_put_contents($profile,json_encode($config));
    $copy->fault='interrupt';
    refuse(fn()=>$limit->run('upload','s3',$id,$digest,true),'paused');
    $copy->fault='';
    $exact=$limit->run('upload','s3',$id,$digest,true)['s3'];
    checkVault($exact['used']===$exact['quota'] && $exact['reused']===1,'exact fit');
    echo "PASS one byte short denied, exact fit after resume with receipt\n";
} finally { file_put_contents($profile,$original); }
$verify=fn()=>$vault->run('verify-remote','s3',$id,$digest);
$mock['s3']->fault='corrupt';
refuse($verify,'verify');
$mock['s3']->fault='';
$key=file_get_contents("$keys/vault.key");
file_put_contents("$keys/vault.key",random_bytes(32));
refuse($verify,'key');
file_put_contents("$keys/vault.key",$key);
$check=$vault->run('probe','s3','','',true);
checkVault($check['state']==='passed' && $check['tables']>=160 && $check['files']>4000,'probe');
checkVault($worker('profiles')['s3']['probe']==='passed','probe display');
echo "PASS corrupted read, wrong key, isolated restore {$check['tables']} tables {$check['files']} files\n";
foreach (['<Size>-1</Size>','<Size>99999999999999999999999999</Size>',''] as $bad) {
    $store=new VaultStore('s3',$c,$keys,fn()=>[200,"<ListBucketResult><Contents><Key>store/ocn-x</Key>$bad</Contents><IsTruncated>false</IsTruncated></ListBucketResult>"]);
    $store->inventory();
    refuse(fn()=>$store->budget(1),'verify');
}
$store=new VaultStore('s3',$c,$keys,fn()=>[400,'<Error><Code>BucketQuotaExceeded</Code></Error>']);
refuse(fn()=>$store->inventory(),'quota');
echo "PASS invalid sizes and service quota\n";
