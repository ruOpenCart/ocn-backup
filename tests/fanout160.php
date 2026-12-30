<?php
declare(strict_types=1);
use OcnBackup\{Vault,Destinations};
if (!isset($quick,$engine,$schedule,$now) || !$quick || getenv('OCN_DRILL_TEST')!=='disposable') exit(2);
require_once '/package/system/library/destinations.php';
require '/vault_mock.php';
function checkVault(bool $ok,string $why):void {expect160($ok,$why);}
foreach (['VAULT_KEYS','VAULT_KIT','MOCK'] as $name) {
    mkdir("/tmp/$name",0700);
    putenv("OCN_$name=/tmp/$name");
}
$keys=getenv('OCN_VAULT_KEYS');
file_put_contents("$keys/sftp.key",random_bytes(48));
foreach (['sftp','s3'] as $name) {
    $config=['host'=>'test.invalid','directory'=>'store','user'=>'vault','password'=>bin2hex(random_bytes(24)),
        'host_sha256'=>base64_encode(random_bytes(32)),'region'=>'eu-central-1','bucket'=>'test-bucket',
        'max_bytes'=>268435456,'interval_hours'=>24];
    file_put_contents("$keys/$name.json",json_encode($config));
    $mock[$name]=new VaultMock($name,'/tmp/MOCK');
}
$factory=fn($name)=>isset($mock[$name])?$mock[$name](...):static fn()=>throw new LogicException('unexpected provider');
$vault=new Vault($engine,$factory('s3'));
$vault->run('keygen','','','',true);
$dispatch=fn($op)=>Destinations::worker($op,$engine,$factory)['rows'];
$dispatch('profiles');
Destinations::api($engine,['op'=>'save','rate'=>'0','providers'=>'sftp,s3','tested'=>'1']);
$state=$schedule->tick($now+=86400);
$id=$state['probe']['id'];
expect160($state['probe']['state']==='passed' && count($engine->chain($id)['chain'])===1,'standalone');
$mock['s3']->fault='quota';
$rows=$dispatch('dispatch');
expect160($rows['sftp']['state']==='transferred' && $rows['s3']['reason']==='quota' && $rows['s3']['pending']===1,'fanout');
$remote=new Vault($engine,$factory('sftp'));
expect160($remote->run('verify-remote','sftp',$id,$state['probe']['sha256'])['state']==='verified','encrypted');
echo "PASS standalone scheduled fallback, S3 quota queue, encrypted SFTP readback on mock transports\n";

require_once '/package/system/library/operations.php';
$ops=new \OcnBackup\Operations($engine,$factory);
$digest=$state['probe']['sha256'];
expect160($ops->move('push',$id,$digest,true)['state']==='verified','send');
$id=$good['id'];
$digest=$good['sha256'];
expect160($ops->move('push',$id,$digest,true)['state']==='verified','new push');
$sealed=getenv('OCN_BACKUP_DIR')."/.vault-$id.enc";
$proof=hash_file('sha256',$sealed);
rename($sealed,$sealed.'.sender');
$mock['sftp']->fault='offline';
try { $ops->move('pull',$id,$digest,true);throw new LogicException('offline'); } catch(RuntimeException){}
$mock['sftp']->fault='';
expect160($ops->move('pull',$id,$digest,true)['state']==='verified' && hash_file('sha256',$sealed)===$proof,'pull');
$config['nextcloud_user']='vault';
file_put_contents("$keys/webdav.json",json_encode($config));
$dav=new VaultMock('webdav','/tmp/MOCK');
$adapter=static function ($method,$url,$headers,$body) use ($dav) {
    $prefix='/remote.php/dav/files/vault';
    checkVault(str_contains($url,$prefix.'/store/'),'Nextcloud path');
    [$status,$data]=$dav($method,str_replace($prefix,'',$url),$headers,$body);
    return [$status,$method==='PROPFIND'?str_replace('/store/',$prefix.'/store/',$data):$data];
};
$nc=new Vault($engine,$adapter);
$nc->run('upload','webdav',$id,$digest,true);
expect160($nc->run('verify-remote','webdav',$id,$digest)['state']==='verified','Nextcloud');
$dav->fault='href';
try { $nc->run('list','webdav');throw new LogicException('foreign path'); } catch(RuntimeException){}
$dav->fault='';
putenv('OCN_NOTIFY_EVENTS=report');
putenv('OCN_NOTIFY_TELEGRAM_CHAT=10001');
putenv('OCN_NOTIFY_LANG=en-gb');
$mock['s3']->fault='offline';
$rep=$ops->audit('s3,sftp',true);
expect160($rep['failed']===1 && $rep['status']['sftp']==='verified' && $rep['queued']===1,'audit');
expect160($ops->audit('s3,sftp',true)['queued']===0,'dedup');
$sent=[];
$notify=new \OcnBackup\Notify(static function($channel,$to,$title,$body)use(&$sent){
    $sent[]=$body;return 'sent';
});
$notify->worker();
expect160(count($sent)===1 && str_contains($sent[0],'Unverified: 1') && !str_contains($sent[0],$id),'report');
$queue=fn($op)=>Destinations::api($engine,['op'=>$op,'id'=>$id,'digest'=>$digest]+['hold'=>'8','pause'=>'15','hours'=>'4','providers'=>'sftp','tested'=>'1','ocn_risk_ack'=>'1']);
$queue('policy');
$service=fn()=>Destinations::service($engine,$factory)['state'];
expect160($service()==='idle','idle');
$queue('audit');
$inspect=fn()=>Destinations::api($engine,['op'=>'status'])['server'];
expect160($inspect()['phase']==='queued','queued');
$file=getenv('OCN_BACKUP_DIR').'/.destinations.json';
$task=json_decode(file_get_contents($file),true);
$task['task']+=['started'=>time()-10,'attempts'=>1];
file_put_contents($file,json_encode($task));
$lock=fopen(getenv('OCN_BACKUP_DIR').'/.service.lock','c');
expect160(flock($lock,LOCK_EX) && $inspect()['phase']==='running','active');
fclose($lock);
expect160($inspect()['phase']==='interrupted','lost worker');
expect160($service()==='verified' && $inspect()['result']['attempts']===2 && $inspect()['phase']==='idle','retry');
echo "PASS queued, active, interrupted, retry verified\n";
foreach(['audit','push','pull'] as $job){
    if ($job==='pull') rename($sealed,$sealed.'.receiver');
    $queue($job);
    expect160($service()==='verified','service '.$job);
}
expect160(hash_file('sha256',$sealed)===$proof,'received');
$queue('push');
$old=file_get_contents("$keys/sftp.json");
file_put_contents("$keys/sftp.json",str_replace('store','other',$old));
expect160($service()==='failed','destination changed');
file_put_contents("$keys/sftp.json",$old);
echo "PASS queued audit, push, pull, target binding\n";
$last=$remote->run('list','sftp')[0]['id'];
$part=glob("/tmp/MOCK/sftp/ocn-$last-*.bin")[0];
file_put_contents($part,'x');
expect160($ops->audit('sftp')['failed']===1,'corruption');
echo "PASS direct SFTP push/pull, offline, Nextcloud, foreign href, audit, Telegram mock, corrupt remote\n";
