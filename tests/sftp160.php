<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Vault,VaultStore,Destinations};
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!getenv('ACCEPT_CASE')||!is_file('/clientkey/host.pub'))exit(2);
umask(0077);
ini_set('zend.exception_ignore_args','1');
$root='/var/www/html';
$dir=getenv('OCN_BACKUP_DIR');
putenv("OCN_WEBROOT=$root");
putenv('OCN_CORE_VERSION=4.1.0.4');
foreach (['VAULT_KEYS','VAULT_KIT','PROBE_DIR'] as $n) {
    if ($argv[1]==='setup' && !mkdir("/tmp/$n",0700)) exit(2);
    putenv("OCN_$n=/tmp/$n");
}
require "$root/extension/ocn_backup/system/library/destinations.php";
require "$root/config.php";
function ensure(bool $ok,string $why):void { if (!$ok) throw new LogicException($why); }
function refuse(Closure $op,string $reason):void {
    try {$op();} catch(Throwable $e){ if (Vault::reason($e)===$reason) return; throw $e; }
    throw new LogicException("expected $reason");
}
$engine=Runtime::open($root,'db',3306,'root',getenv('TEST_PASSWORD'),'opencart','oc_');
$keys=getenv('OCN_VAULT_KEYS');
$file="$keys/sftp.json";
$pin=base64_encode(hash('sha256',base64_decode(explode(' ',file_get_contents('/clientkey/host.pub'))[1],true),true));
$c=['host'=>'openssh','user'=>'vault','host_sha256'=>'SHA256:'.rtrim($pin,'='),
    'directory'=>'store','max_bytes'=>268435456,'interval_hours'=>24];
$profile=fn($config)=>file_put_contents($file,json_encode($config,JSON_THROW_ON_ERROR));
$worker=fn($action='dispatch')=>Destinations::worker($action,$engine)['rows']['sftp'];
$vault=new Vault($engine);
if ($argv[1]==='setup') {
    copy('/clientkey/sftp.key',"$keys/sftp.key");
    chmod("$keys/sftp.key",0600);
    $vault->run('keygen','','','',true);
    foreach (['','SHA256:bad',str_repeat('A',42).'B='] as $bad) {
        refuse(fn()=>new VaultStore('sftp',['host_sha256'=>$bad]+$c,$keys),'config');
    }
    $profile(['host_sha256'=>base64_encode(random_bytes(32))]+$c);
    ensure($worker('profiles')['ready'],'profile missing');
    Destinations::api($engine,['op'=>'check','provider'=>'sftp','tested'=>'1']);
    ensure($worker()['reason']==='revoked','wrong pin');
    echo "PASS malformed keys and foreign OpenSSH fingerprint rejected\n";
    exit;
}
if ($argv[1]==='send') {
    $worker();
    exit;
}
if ($argv[1]==='receive') {
    $vault->run('download','sftp',$argv[2],$argv[3],true);
    exit;
}
ensure($argv[1]==='transfer','mode');
$profile($c);
$store=new VaultStore('sftp',$c,$keys);
ensure($store->target()===(new VaultStore('sftp',['host_sha256'=>$pin]+$c,$keys))->target(),'canonical pin');
ensure(!$store->inventory() && $worker('profiles')['state']==='none','empty server');
Destinations::api($engine,['op'=>'save','providers'=>'sftp','rate'=>'0','tested'=>'1']);
$job=$engine->scheduled('full',static function(){});
$id=$job['id'];
$digest=$job['sha256'];
$path="$dir/.vault-$id.enc";
$tmp="$path.sftp.part";
$checkpoint="$tmp.json";
$kill=static function(string $mode, Closure $ready)use($profile,$c,$id,$digest){
    $profile(['rate_kib'=>2048]+$c);
    $proc=proc_open([PHP_BINARY,__FILE__,$mode,$id,$digest],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    ensure(is_resource($proc),'start');
    try {
        $end=microtime(true)+45;
        do {
            clearstatcache();
            if ($ready()) {
                ensure(proc_terminate($proc,9),'kill');
                return;
            }
            usleep(50000);
        } while (microtime(true)<$end && proc_get_status($proc)['running']);
        throw new LogicException("checkpoint $mode");
    } finally {
        if (proc_get_status($proc)['running']) proc_terminate($proc,9);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $profile($c);
    }
};
$first="ocn-$id-00000000.bin";
$kill('send',fn()=>isset($store->inventory()[$first]));
ensure(count($store->inventory())===1 && !$vault->run('list','sftp'),'partial point');
$hash=hash_file('sha256',"$dir/.dispatch-$id.enc");
$profile(['host_sha256'=>base64_encode(random_bytes(32))]+$c);
ensure($worker('profiles')['profile']==='changed','queued target not bound');
$profile($c);
$row=$worker();
ensure($row['state']==='transferred' && $row['sftp']['reused']===1 && !$row['pending'],'resume '.$row['reason']);
echo 'PASS killed upload and resumed ',json_encode($row['sftp']),"\n";
$get=fn()=>$vault->run('download','sftp',$id,$digest,true);
$stop=fn()=>$kill('receive',fn()=>is_file($checkpoint));
$stop();
ensure(!file_exists($path) && is_file($tmp),'early publication');
file_put_contents($tmp,random_bytes(64));
refuse($get,'verify');
ensure(!file_exists($path) && !file_exists($tmp) && !file_exists($checkpoint),'damaged checkpoint');
symlink("$keys/sftp.key",$tmp);
refuse($get,'key');
unlink($tmp);
ensure(hash_file('sha256',"$keys/sftp.key")===hash_file('sha256','/clientkey/sftp.key'),'link');
echo "PASS truncated partial rejected, no premature archive, symlink blocked\n";
$original=$store->get($first);
$bad=$original;
$bad[42]=$bad[42] ^ chr(1);
$store->delete($first);
$store->put($first,$bad);
refuse($get,'verify');
ensure(!file_exists($path) && !file_exists($tmp) && !file_exists($checkpoint),'remote damage');
$store->delete($first);
$store->put($first,$original);
echo "PASS one-byte remote corruption rejected before publication\n";
$stop();
file_put_contents($tmp,'uncommitted-tail',FILE_APPEND);
$profile(['host_sha256'=>base64_encode(random_bytes(32))]+$c);
refuse($get,'revoked');
ensure(!file_exists($path) && is_file($checkpoint),'foreign pin download');
$profile(['host_sha256'=>$pin]+$c);
$result=$get();
ensure($result['resumed_bytes']===VaultStore::PART && !file_exists($checkpoint)
    && hash_file('sha256',$path)===$hash && (fileperms($path)&0777)===0600,'digest');
refuse($get,'occupied');
echo "PASS killed download, resumed {$result['resumed_bytes']} bytes, SHA-256 and mode 0600, overwrite refused\n";
$pw=bin2hex(random_bytes(16));
putenv("OCN_PROBE_PASSWORD=$pw");
putenv('OCN_PROBE_USER=vaulttrial');
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->query("CREATE USER 'vaulttrial'@'%' IDENTIFIED BY '$pw'");
$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON \x60ocnprobe%\x60.* TO 'vaulttrial'@'%'");
$check=$vault->run('probe','sftp','','',true);
ensure($check['state']==='passed' && $check['tables']>=160 && $check['files']>4000,'probe');
ensure($worker('profiles')['probe']==='passed','status');
echo "PASS isolated restore {$check['tables']} tables {$check['files']} files\n";
