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
function snapshotVault($engine, string $profile): array {
    $point = $engine->start($profile);
    while (!in_array($point['state'], ['done','failed'], true)) $point = $engine->step($point['id'],$point['cursor']);
    checkVault($point['state'] === 'done','Create');
    $id = $point['id'];
    $digest = $point['sha256'];
    $sealed = cliVault(['seal',$id,$digest,'--tested']);
    checkVault($sealed['state'] === 'verified' && is_dir("/var/www/vault/$id"), 'Seal');
    echo "PASS sealed $profile {$sealed['bytes']} bytes\n";
    return [$id,$digest];
}
$fresh = $argv[1] === 'restore';
$db = new mysqli(getenv('OCN_DB_HOST'),'root',getenv('TEST_PASSWORD'),getenv('OCN_DB_DATABASE'));
$engine = Runtime::open(getcwd(),getenv('OCN_DB_HOST'),3306,'root',getenv('TEST_PASSWORD'),getenv('OCN_DB_DATABASE'),'oc_');
$base = '/var/www/vault';
$keys = '/var/www/vkeys';
if ($fresh) {
    checkVault(!is_file('config.php') && !$engine->status()['copies'] && !$db->query('SHOW TABLES')->num_rows, 'Clean target');
    [$id,$digest] = json_decode(file_get_contents('/kit/receipt.json'),true);
    cliVault(['restore-key','--tested']);
    copy('/remote/clean.enc',"$base/.vault-$id.enc");
    checkVault(cliVault(['verify',$id,$digest])['state'] === 'verified','Clean verification');
    cliVault(['open',$id,$digest,'--tested']);
    cliVault(['open',$id,$digest,'--tested'],'verify');
    $result = $engine->restore($id, $digest);
    checkVault(count($result['tables']) >= 159 && $result['files'] > 4000
        && file_get_contents('/var/www/rehearsal/storage/upload/audit.txt') === 'stage3-document'
        && $db->query('SELECT COUNT(*) FROM oc_product')->fetch_row()[0] > 0, 'Fresh restore');
    echo 'PASS clean host, offline key, ',count($result['tables'])," tables, {$result['files']} files\n";
    exit;
}
require 'config.php';
putenv('OCN_CORE_VERSION=4.1.0.4');
$db->query("CREATE USER 'vaulttrial'@'%' IDENTIFIED BY '".$db->real_escape_string(getenv('OCN_PROBE_PASSWORD'))."'");
$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON \x60ocnprobe%\x60.* TO 'vaulttrial'@'%'");
cliVault(['keygen'],'confirmation');
cliVault(['keygen','--tested']);
cliVault(['keygen','--tested'],'occupied');
if ($argv[1] === 'minio') {
    require '/tests/vault_minio.php';
    exit;
}
if ($argv[1] === 'native') {
    require '/tests/vault_native.php';
    exit;
}
[$old,$oldDigest] = snapshotVault($engine, 'database');
$testPath = "$base/.vault-$old.enc";
$bytes = file_get_contents($testPath);
$first = 30;
$second = $first + 4 + unpack('N',substr($bytes,$first,4))[1];
$third = $second + 4 + unpack('N',substr($bytes,$second,4))[1];
$swapped = substr($bytes,0,$first) . substr($bytes,$second,$third-$second) . substr($bytes,$first,$second-$first) . substr($bytes,$third);
$bad = $bytes;
$bad[64] = $bad[64] ^ "\x01";
foreach ([$swapped, $bad, substr($bytes,0,-1), $bytes . 'x'] as $broken) {
    file_put_contents($testPath,$broken);
    cliVault(['verify',$old,$oldDigest],'verify');
    checkVault(!glob("$base/.inspect-*"),'Plaintext residue');
}
file_put_contents($testPath,$bytes);
$key = file_get_contents("$keys/vault.key");
file_put_contents("$keys/vault.key",random_bytes(32));
cliVault(['verify',$old,$oldDigest],'verify');
file_put_contents("$keys/vault.key",$key);
symlink("$keys/vault.key","$base/keylink");
refuseVault(fn()=>Vault::privateFile("$base/keylink"), 'key');
unlink("$base/keylink");
putenv('OCN_VAULT_KEYS=/var/www/html/admin');
cliVault(['verify',$old,$oldDigest],'config');
putenv("OCN_VAULT_KEYS=$keys");
foreach (['OCN_TRANSFER_DIR','OCN_CLOUD_AUTH_DIR','OCN_RECOVERY_KIT'] as $var) {
    putenv("$var=$keys");
    cliVault(['verify',$old,$oldDigest],'config');
    putenv($var);
}
putenv('OCN_BACKUP_DIR=/small');
copy($testPath,"/small/.vault-$old.enc");
cliVault(['verify',$old,$oldDigest],'disk');
putenv("OCN_BACKUP_DIR=$base");
checkVault(cliVault(['verify',$old,$oldDigest])['state'] === 'verified','Local verify');
echo "PASS corrupt, reordered, truncated, trailing, wrong key, symlink, webroot, low disk\n";
sleep(1);
[$id,$digest] = snapshotVault($engine, 'full');
$enc = "$base/.vault-$id.enc";
file_put_contents('/kit/receipt.json',json_encode([$id,$digest]));
copy($enc, '/remote/clean.enc');
file_put_contents("$keys/sftp.key",random_bytes(48));
$providers = ($argv[2] ?? '') === 'sftp' ? ['sftp'] : VaultStore::PROVIDERS;
foreach ($providers as $provider) {
    $config = ['host'=>'test.invalid','directory'=>'store','region'=>'eu-central-1','bucket'=>'test-bucket',
        'host_sha256'=>base64_encode(random_bytes(32)),'user'=>'vault','password'=>bin2hex(random_bytes(24)),
        'max_bytes'=>1073741824,'interval_hours'=>24];
    $settings = "$keys/$provider.json";
    file_put_contents($settings, json_encode($config));
    $mock = new VaultMock($provider);
    $vault = new Vault($engine, $mock(...));
    $run = fn(string $action, string $point='', string $sha='', bool $tested=true) => $vault->run($action,$provider,$point,$sha,$tested);
    checkVault($run('check')['state'] === 'connected','Check');
    foreach (['host'=>'revoked','auth'=>'revoked','redirect'=>'remote','offline'=>'paused'] as $fault=>$reason) {
        $mock->fault = $fault;
        refuseVault(fn()=>$run('check'),$reason);
    }
    if ($provider === 'webdav') {
        $mock->fault = 'href';
        refuseVault(fn()=>$run('check'),'remote');
    }
    $mock->fault = 'quota';
    refuseVault(fn()=>$run('upload',$old,$oldDigest),'quota');
    $mock->fault = 'interrupt';
    refuseVault(fn()=>$run('upload',$old,$oldDigest),'paused');
    checkVault(!is_file("/remote/$provider/ocn-$old.end"), 'Premature end');
    $mock->fault = '';
    $run('upload',$old,$oldDigest);
    checkVault($mock->puts === (int)ceil(strlen($bytes)/VaultStore::PART)+1,'Resume');
    refuseVault(fn()=>$run('delete',$old,$oldDigest),'protected');
    $run('upload',$id,$digest);
    checkVault(count($run('list')) === 2 && $run('verify-remote',$old,$oldDigest)['state'] === 'verified','List/verify');
    $mock->fault = 'corrupt';
    unlink($testPath);
    refuseVault(fn()=>$run('download',$old,$oldDigest),'verify');
    checkVault(!file_exists($testPath),'Bad download published');
    $mock->fault = '';
    $run('download',$old,$oldDigest);
    checkVault(file_get_contents($testPath) === $bytes,'Download');
    $probe = $run('tick');
    checkVault($probe['state'] === 'passed' && $probe['last'] === $id && $probe['files'] > 4000
        && $probe['tables'] >= 159 && $probe['rows'] > 100,'Trial');
    $count = $mock->calls;
    checkVault($run('tick')['state'] === 'early' && $mock->calls === $count,'Early tick');
    refuseVault(fn()=>$run('delete',$id,$digest),'protected');
    refuseVault(fn()=>$run('delete',$old,$oldDigest,false),'confirmation');
    $mock->fault = 'offline';
    refuseVault(fn()=>$run('probe'),'paused');
    $mock->fault = '';
    if ($provider === 's3') {
        file_put_contents("$keys/vault.key",random_bytes(32));
        refuseVault(fn()=>$run('probe'),'key');
        file_put_contents("$keys/vault.key",$key);
        file_put_contents($settings,json_encode(['max_bytes'=>10]+$config));
        refuseVault(fn()=>$run('probe'),'limit');
        file_put_contents($settings,json_encode($config));
        $password = getenv('OCN_PROBE_PASSWORD');
        putenv('OCN_PROBE_PASSWORD=denied');
        refuseVault(fn()=>$run('probe'),'database');
        putenv("OCN_PROBE_PASSWORD=$password");
        putenv('OCN_BACKUP_DIR=/small');
        $small = new Vault($engine,$mock(...));
        refuseVault(fn()=>$small->run('probe',$provider,'','',true),'disk');
        putenv("OCN_BACKUP_DIR=$base");
        echo "PASS probe key, resource limit, database and disk refusal\n";
    }
    $status = $run('status');
    checkVault($status['state'] === 'failed' && $status['last'] === $id && !empty($status['reason']), 'Failed status');
    refuseVault(fn()=>$run('delete',$old,$oldDigest),'protected');
    checkVault($run('probe')['state'] === 'passed', 'Recovery');
    if ($provider === 'webdav') {
        $mock->fault = 'ignored-delete';
        refuseVault(fn()=>$run('delete',$old,$oldDigest),'remote');
        checkVault(count($run('list')) === 2,'Ignored delete lost marker');
        $mock->fault = 'lost-delete';
        refuseVault(fn()=>$run('delete',$old,$oldDigest),'paused');
        checkVault(array_column($run('list'),'id') === [$id],'Incomplete point listed');
        $mock->fault = '';
        echo "PASS ignored DELETE, lost DELETE reply and hidden partial backup\n";
    }
    $run('delete',$old,$oldDigest);
    checkVault(array_column($run('list'),'id') === [$id] && count(scandir('/var/www/autotrial')) === 2
        && !glob("$base/.inspect-*") && !$db->query("SHOW DATABASES LIKE 'ocnprobe%'")->num_rows, 'Cleanup');
    echo "PASS $provider interrupted, resume, quota, readback, download, probe {$probe['tables']} tables {$probe['rows']} rows {$probe['files']} files, skip, failure, pin, retry, delete\n";
}
checkVault($db->query("SELECT 1 FROM oc_notification WHERE title LIKE 'OCN Backup%'")->num_rows > 0,'No alert');
checkVault(in_array('probe', array_column((new OcnBackup\Notify())->status()['pending'],'category'),true), 'No probe notification');
echo "PASS OpenCart notification and queued probe event\n";
