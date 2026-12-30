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
