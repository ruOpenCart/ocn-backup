<?php
declare(strict_types=1);

use OcnBackup\{Runtime, Schedule, Vault, VaultStore, Destinations};

if (PHP_SAPI !== 'cli' || getenv('OCN_STATE_TEST') !== 'isolated' || getenv('OCN_VERSION_TEST') !== 'isolated'
    || getenv('OCN_CLOUD_MODE') !== 'mock' || getcwd() !== '/var/www/html' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || getenv('OCN_VAULT_KEYS') !== '/var/www/vkeys' || getenv('OCN_VAULT_KIT') !== '/kit' || !is_dir('/remote')) exit(1);
umask(0077);
ini_set('zend.exception_ignore_args','1');
require 'config.php';
if (DB_HOSTNAME !== 'db' || DB_DATABASE !== 'opencart' || DB_PREFIX !== 'oc_') exit(2);
$module = DIR_EXTENSION.'ocn_backup/';
require $module.'system/library/schedule.php';
require $module.'system/library/destinations.php';
require '/tests/vault_mock.php';
function checkVault(bool $ok, string $why): void {
    if (!$ok) throw new LogicException($why);
}
$read = static fn(string $name) => json_decode(file_get_contents($name),true,32,JSON_THROW_ON_ERROR);
$version=$read($module.'install.json')['version'];
$phase=$argv[1];
checkVault($version === ($phase === 'after' ? '1.3.0' : '1.3.0-rc.1'), 'package');
$engine=Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$schedule=new Schedule($engine);
$vault='/var/www/vault';
$keys='/var/www/vkeys';
$state='/tmp/state130.json';
foreach (VaultStore::PROVIDERS as $provider) $mocks[$provider]=new VaultMock($provider);
$factory=fn($name)=>$mocks[$name](...);
$worker=fn($op)=>Destinations::worker($op,$engine,$factory);
$targets=['s3','webdav'];
if ($phase === 'seed') {
    $rules=$schedule->rules(['op'=>'read']);
    $settings=$rules['settings'];
    $settings['rules']=[
        ['enabled'=>true,'profile'=>'database','period'=>'day','time'=>gmdate('H:i',time()+3600),'day'=>1],
        ['enabled'=>false,'profile'=>'full','period'=>'month','time'=>'22:23','day'=>31],
    ];
    $saved=$schedule->rules(['op'=>'save','report'=>'1','revision'=>$rules['revision'],'tested'=>'1',
        'ocn_risk_ack'=>'1','payload'=>json_encode($settings,JSON_THROW_ON_ERROR)]);
    checkVault($saved['enabled'] && $saved['report'] && $saved['next'][0] && !$saved['next'][1],'schedule');
    $job=$engine->start('database');
    do { $job=$engine->step($job['id'],$job['cursor']); } while ($job['state']==='verifying');
    checkVault($job['state']==='done','database point');
    $engine->delete($job['id'],true);
    (new Vault($engine))->run('keygen','','','',true);
    foreach ($targets as $name) {
        $config=['host'=>'test.invalid','directory'=>'store','region'=>'eu-central-1','bucket'=>'test-bucket',
            'user'=>'vault','password'=>bin2hex(random_bytes(24)),'max_bytes'=>1073741824,'interval_hours'=>24,'rate_kib'=>65536];
        file_put_contents("$keys/$name.json",json_encode($config,JSON_THROW_ON_ERROR));
    }
    $profiles=$worker('profiles');
    foreach ($targets as $name) checkVault($profiles['rows'][$name]['ready'],'profile '.$name);
    Destinations::api($engine,['op'=>'save','rate'=>'32768','providers'=>implode(',',$targets),'tested'=>'1']);
    echo "PASS configured daily and disabled monthly rules, weekly report, trash and two mock destinations\n";
    exit;
}
$queue=Destinations::api($engine,[]);
foreach ($targets as $name) {
    $item=$queue['rows'][$name];
    checkVault($item['enabled'] && $item['pending']===1 && $queue['rate']===32768,'queued '.$name);
}
$trash=glob("$vault/.trash-*/manifest.json");
checkVault(count($trash)===1,'missing trash');
$deleted=$read($trash[0])['id'];
$points=array_values(array_filter($engine->status()['copies'],static fn($row)=>$row['automatic']));
checkVault(count($points)===1 && $points[0]['profile']==='full','automatic point');
$id=$points[0]['id'];
checkVault(Destinations::pending($vault,$id),'point missing from queue');
if ($phase==='before') $engine->protect($id,$points[0]['sha256'],30);
$hashes=[];
foreach (['.schedule.json','.destinations.json','.automatic.json','.holds.json',"$id/manifest.json",
    ".trash-$deleted/manifest.json",".trash-$deleted/data.sql"] as $path) {
    checkVault(is_file("$vault/$path"),$path);
    $hashes[$path]=hash_file('sha256',"$vault/$path");
}
foreach (['s3.json','webdav.json','vault.key'] as $file) $hashes[$file]=hash_file('sha256',"$keys/$file");
if ($phase==='before') {
    file_put_contents($state,json_encode($hashes,JSON_THROW_ON_ERROR));
    echo "PASS RC protected full point queued on two targets, separate database point in trash\n";
    exit;
}
checkVault($phase==='after' && $read($state)===$hashes,'state changed during update');
echo "PASS byte-matching schedule, profiles, encryption key, queue, protection, active and trashed manifests, trashed SQL\n";
$result=$worker('dispatch');
foreach ($targets as $name) checkVault($result['rows'][$name]['state']==='transferred' && $mocks[$name]->puts>0,'dispatch '.$name);
checkVault(!$result['errors'] && !Destinations::pending($vault,$id),'drain');
$puts=array_map(static fn($mock)=>$mock->puts,$mocks);
$worker('dispatch');
checkVault($puts===array_map(static fn($mock)=>$mock->puts,$mocks),'duplicate transfer');
try {
    $engine->delete($id,true);
    throw new LogicException('Protected deletion');
} catch (RuntimeException $e) {
    checkVault($e->getMessage()==='busy','hold lost');
}
$engine->recycleAction($deleted,$hashes[".trash-$deleted/manifest.json"],false);
checkVault(hash_file('sha256',"$vault/$deleted/data.sql")===$hashes[".trash-$deleted/data.sql"],'undo');
echo "PASS RC queue delivered once to S3 and WebDAV mocks on stable, deletion refused and trash restored intact\n";
$rules=$schedule->rules(['op'=>'read']);
$due=$rules['next'][0];
checkVault($rules['report'] && $due && $rules['next'][1]===null && $due<$schedule->status()['next'],'rules');
$schedule->tick($due);
$new=$engine->status()['job'];
checkVault($new['state']==='done' && $new['profile']==='database' && Destinations::pending($vault,$new['id']),'scheduled job');
checkVault($read($vault.'/'.$new['id'].'/manifest.json')['package']==='1.3.0','new point package');
echo "PASS imported rule created a 1.3.0 database snapshot and queued it for transfer\n";
