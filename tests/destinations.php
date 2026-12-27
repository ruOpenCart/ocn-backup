<?php
declare(strict_types=1);

use OcnBackup\{Runtime, Vault, VaultStore};

if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || getenv('OCN_CLOUD_MODE') !== 'mock'
    || getenv('OCN_VAULT_KEYS') !== '/var/www/vkeys' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || getenv('OCN_VAULT_KIT') !== '/kit' || !is_dir('/remote')) exit(1);
umask(0077);
ini_set('zend.exception_ignore_args','1');
require '/ocn_backup.ocmod/system/library/vault.php';
require '/tests/vault_mock.php';
function checkVault(bool $ok, string $message): void {
    if (!$ok) throw new LogicException($message);
}
function refuseVault(Closure $operation, string $code): void {
    try {
        $operation();
    } catch (Throwable $error) {
        if (Vault::reason($error) !== $code) throw $error;
        return;
    }
    throw new LogicException("Missing refusal $code");
}
function cliVault(array $args, string $failure = ''): array {
    $proc = proc_open([PHP_BINARY,'/ocn_backup.ocmod/system/backup.php','vault',...$args],
        [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    checkVault(!str_contains($out.$err, getenv('TEST_PASSWORD')), 'CLI leak');
    checkVault($failure ? ($code === 1 && str_contains($err, '"reason":"'.$failure.'"')) : $code === 0,
        "CLI {$args[0]} " . substr(trim($err), -65));
    return $failure ? [] : json_decode($out, true, 16, JSON_THROW_ON_ERROR);
}
$db = new mysqli(getenv('OCN_DB_HOST'),'root',getenv('TEST_PASSWORD'),getenv('OCN_DB_DATABASE'));
$engine = Runtime::open(getcwd(),getenv('OCN_DB_HOST'),3306,'root',getenv('TEST_PASSWORD'),getenv('OCN_DB_DATABASE'),'oc_');
$base = '/var/www/vault';
$keys = '/var/www/vkeys';
require 'config.php';
putenv('OCN_CORE_VERSION=4.1.0.4');
$db->query("CREATE USER 'vaulttrial'@'%' IDENTIFIED BY '".$db->real_escape_string(getenv('OCN_PROBE_PASSWORD'))."'");
$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON \x60ocnprobe%\x60.* TO 'vaulttrial'@'%'");
cliVault(['keygen'],'confirmation');
cliVault(['keygen','--tested']);
cliVault(['keygen','--tested'],'occupied');

require '/ocn_backup.ocmod/system/library/destinations.php';
use OcnBackup\Destinations;
file_put_contents("$keys/sftp.key",random_bytes(48));
foreach (VaultStore::PROVIDERS as $provider) {
    $config = ['host'=>'test.invalid','directory'=>'store','region'=>'eu-central-1','bucket'=>'test-bucket',
        'host_sha256'=>base64_encode(random_bytes(32)),'user'=>'vault','password'=>bin2hex(random_bytes(24)),
        'max_bytes'=>1073741824,'interval_hours'=>24,'rate_kib'=>64];
    $settings = "$keys/$provider.json";
    if ($provider === 's3') {
        $policy = ['mode'=>'COMPLIANCE','until'=>gmdate('Y-m-d\TH:i:s\Z',time()+7200),'acknowledged'=>true];
        $config['object_lock'] = $policy;
    }
    file_put_contents($settings, json_encode($config));
    $mocks[$provider] = new VaultMock($provider);
}
$fault = 'quota';
$locked = static function($method,$url,$headers,$body) use ($policy,$mocks,&$fault) {
    if ($method === 'DELETE') throw new LogicException('Unexpected delete marker');
    $res = $mocks['s3']($method,$url,$headers,$body);
    if ($res[0] >= 300 || str_contains($url,'?')) return $res;
    $h = ['x-amz-version-id'=>'v1','x-amz-object-lock-mode'=>$policy['mode'],
        'x-amz-object-lock-retain-until-date'=>str_replace('Z','.000Z',$policy['until'])];
    if ($method === 'PUT') {
        $res[0] = 200; // S3 PutObject. Other mock providers may respond with 201.
        checkVault(in_array('x-amz-object-lock-mode: COMPLIANCE',$headers,true)
            && in_array('x-amz-object-lock-retain-until-date: '.$policy['until'],$headers,true),'Policy not requested');
        if ($fault === 'mismatch') $h['x-amz-version-id'] = 'v2';
    } elseif ($fault === 'accepted') $res[0] = 202;
    elseif ($fault === 'malformed') $h['x-amz-version-id'] = 'bad version';
    elseif ($fault === 'fraction') $h['x-amz-object-lock-retain-until-date'] = str_replace('Z','.123Z',$policy['until']);
    elseif ($fault === 'missing') unset($h['x-amz-version-id']);
    elseif ($fault === 'null') $h['x-amz-version-id'] = 'null';
    elseif ($fault === 'wrong') $h['x-amz-object-lock-mode'] = 'GOVERNANCE';
    elseif ($fault === 'short') $h['x-amz-object-lock-retain-until-date'] = gmdate('Y-m-d\TH:i:s\Z',time()+60);
    elseif ($fault === 'marker' && str_ends_with($url,'.end')) unset($h['x-amz-object-lock-mode']);
    return [...$res,$h];
};
$factory = fn($name) => $name==='s3' ? $locked : $mocks[$name](...);
$run = fn($op) => Destinations::worker($op, $engine, $factory);
$view = fn($options=[]) => Destinations::api($engine,$options);
cliVault(['profiles'],'confirmation');
cliVault(['profiles','--tested']);
$first = $run('profiles');
checkVault(count(array_filter(array_column($first['rows'],'ready'))) === 4,'Readiness');
foreach (['test.invalid','password','host_sha256','vault.key','/var/www'] as $needle) {
    checkVault(!str_contains(json_encode($first),$needle),'Credential leak');
}
$save = ['op'=>'save','rate'=>'512','providers'=>'s3,webdav'];
refuseVault(fn()=>$view($save),'confirmation');
$save['tested']='1';
refuseVault(fn()=>$view(['providers'=>'s3,../escape']+$save),'config');
refuseVault(fn()=>$view(['rate'=>'-123']+$save),'config');
$view($save);
$view(['op'=>'check','provider'=>'sftp','tested'=>'1']);
checkVault($run('dispatch')['rows']['sftp']['state']==='connected','Worker connection');
$db->query("CREATE TABLE oc_dest_fixture (id INT PRIMARY KEY, payload LONGBLOB) ENGINE=InnoDB");
for ($n = 1; $n <= 20; $n++) $db->query("INSERT INTO oc_dest_fixture VALUES ($n, REPEAT('z',160000))");
$job = $engine->scheduled('database',static function(){});
$id = $job['id'];
$digest = $job['sha256'];
checkVault(Destinations::pending($base,$id) && $view()['rows']['s3']['pending'] === 1,'Not pinned');
$mocks['s3']->fault = 'quota';
$res = $run('dispatch');
checkVault($res['errors'] === 1 && $res['rows']['s3']['reason'] === 'quota'
    && $res['rows']['webdav']['state'] === 'transferred' && $res['rows']['webdav']['pending'] === 0
    && Destinations::pending($base,$id), 'Fanout');
$original = $mocks['webdav']->calls;
refuseVault(fn()=>$view(['providers'=>'']+$save),'confirmation');
$mocks['s3']->fault = '';
$state = "$base/.destinations.json";
$data = json_decode(file_get_contents($state),true);
$data['queue'][$id]['s3']['next']=0;
file_put_contents($state,json_encode($data));
$s3 = "$keys/s3.json";
$config = json_decode(file_get_contents($s3),true,8,JSON_THROW_ON_ERROR);
file_put_contents($s3, json_encode(['directory'=>'changed']+$config));
checkVault($run('dispatch')['rows']['s3']['reason'] === 'config', 'Wrong target');
file_put_contents($s3,json_encode($config));
foreach (['mismatch','missing','null','wrong','short','marker','accepted','malformed','fraction'] as $fault) {
    file_put_contents($state,json_encode($data));
    $failed = $run('dispatch');
    checkVault($failed['errors'] === 1 && $failed['rows']['s3']['reason'] === 'verify'
        && $failed['rows']['s3']['object_lock'] === null && Destinations::pending($base,$id), $fault);
}
$puts = $mocks['s3']->puts;
$fault = '';
file_put_contents($state,json_encode($data));
$res = $run('dispatch');
$lockedStore = new VaultStore('s3',$config,$keys,$locked);
refuseVault(fn()=>$lockedStore->delete("ocn-$id.end"),'protected');
refuseVault(fn()=>new VaultStore('webdav',$config,$keys,$locked),'config');
$denied = $config;
$denied['object_lock']['acknowledged'] = false;
refuseVault(fn()=>new VaultStore('s3',$denied,$keys,$locked),'config');
$denied['object_lock'] = ['until'=>'2020-01-01T00:00:00Z']+$policy;
$expired = new VaultStore('s3',$denied,$keys,$locked);
refuseVault(fn()=>$expired->put("ocn-$id.end",'test'),'protected');
checkVault($expired->get("ocn-$id.end") !== '' && $expired->target() !== $lockedStore->target(),'Expired read');
checkVault($res['rows']['s3']['object_lock'] === $lockedStore->retention() && $puts === $mocks['s3']->puts,
    'Retry with retention');
echo "PASS Object Lock multipart replay, receipt, version mismatch, missing, null, mode, expiry, delete blocked\n";
checkVault($res['errors']===0 && $res['rows']['s3']['state']==='transferred' && !Destinations::pending($base,$id)
    && $original === $mocks['webdav']->calls && !file_exists("$base/.dispatch-$id.enc"),'Retry');
echo "PASS scheduled fanout, quota, target change, replay, no credential leak or duplicate\n";

$fail = true;
$hits = 0;
$transport = function($method,$url,$headers,$body) use (&$fail,&$hits,$mocks) {
    if ($method === 'GET' && str_ends_with($url,'-00000000.bin')) $hits++;
    if ($fail && $method === 'GET' && str_ends_with($url,'-00000001.bin')) return [503,''];
    return $mocks['webdav']($method,$url,$headers,$body);
};
$vault = new Vault($engine,$transport);
$download = fn()=>$vault->run('download','webdav',$id,$digest,true);
$dest = "$base/.vault-$id.enc";
$part = $dest.'.webdav.part';
refuseVault($download,'paused');
checkVault(is_file($part) && filesize($part)===VaultStore::PART && !file_exists($dest),'Checkpoint');
$h = fopen($part,'r+b'); fwrite($h,'bad'); fclose($h);
refuseVault($download,'verify');
checkVault(!is_file($part) && !is_file($dest),'Bad prefix');
refuseVault($download,'paused');
$fail=false;
file_put_contents($part,'uncommitted',FILE_APPEND);
$res = $download();
checkVault($hits===2 && $res['state']==='downloaded' && $res['resumed_bytes']===VaultStore::PART
    && is_file($dest) && !file_exists($part) && !file_exists($part.'.json'),'Resume');
echo "PASS encrypted checkpoint, tamper refusal, partial write rollback, resume at {$res['resumed_bytes']} bytes\n";

$proc = proc_open([PHP_BINARY,'/tests/vault_https.php','server'],[1=>['pipe','w']],$pipes);
try {
    unset($config['object_lock']);
    $local = ['host'=>'localhost','port'=>(int)fgets($pipes[1])] + $config;
    $object = 'ocn-' . bin2hex(random_bytes(16)) . '-00000000.bin';
    $body = random_bytes(512*1024);
    $fast = new VaultStore('webdav',['rate_kib'=>0]+$local,$keys);
    $fast->put($object,$body);
    $limited = new VaultStore('webdav',['rate_kib'=>128]+$local,$keys);
    $started = hrtime(true);
    checkVault($limited->get($object)===$body,'Rate test body');
    $seconds = (hrtime(true)-$started)/1e9;
    checkVault($seconds >= 2.5,'Download cap');
    echo "PASS local cURL TLS 512 KiB, 128 KiB/s cap, ",round($seconds,2)," seconds\n";
} finally {
    proc_terminate($proc);
    fclose($pipes[1]);
    proc_close($proc);
}
