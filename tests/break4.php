<?php
declare(strict_types=1);

use OcnBackup\Runtime;

function requireBreak(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}

$vault = '/srv/break4-vault';
$root = '/srv/initial/web';
$target = '/srv/rehearsal';
if (PHP_SAPI !== 'cli' || getenv('OCN_BREAK4') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== $vault
    || getenv('OCN_WEBROOT') !== $root || getenv('OCN_RESTORE_DATABASE') !== 'probe'
    || getenv('OCN_RESTORE_DIR') !== $target || getenv('OCN_DB_HOST') !== 'db') exit(2);
umask(0077);
require '/opt/backup/system/library/runtime.php';
$engine = Runtime::open($root,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
if (isset($argv[1])) {
    // This branch always runs under the real guard in a fresh worker.
    $job = $engine->step($argv[1], 0);
    requireBreak($job['state']==='verifying', 'Unexpected state after capture');
    // wchar counts bytes passed to write calls, including writes to the page cache.
    requireBreak(preg_match('/^wchar: (\d+)$/m',file_get_contents('/proc/self/io'),$m)===1,'No write counter');
    file_put_contents('/handoff/written',$m[1]);
    exit(0);
}

// Do not hold a shared lease while waiting for the child to enter its exclusive phase.
requireBreak(disk_free_space('/srv') > 3*1073741824,'Need 3 GiB free in the test container');
$relative = 'storage/upload/break4';
$src = "/srv/initial/$relative";
mkdir($src,0700);
foreach (['a-good','b-corrupt','c-missing','d-obsolete','e-changed'] as $name) {
    file_put_contents("$src/$name",random_bytes(262144));
}
$size = 384*1048576;
$out = fopen("$src/z-large",'xb');
for ($i=0; $i<384; ++$i) {
    requireBreak(fwrite($out,pack('N',$i).random_bytes(1048572))===1048576,'Fixture write');
}
fclose($out);
$start = proc_open([PHP_BINARY,'/opt/backup/system/backup.php','start','opencart','oc_','full'],
    [1=>['pipe','w']],$pipes);
$job = json_decode(stream_get_contents($pipes[1]),true,512,JSON_THROW_ON_ERROR);
fclose($pipes[1]);
requireBreak(proc_close($start)===0 && $job['cursor']===0,'Start');
$id = $job['id'];
$stage = "$vault/.$id";
$object = static fn(string $name) => hash('sha256',"$relative/$name");
$path = static fn(string $name) => "$stage/files/".$object($name);
$large = $path('z-large');
$cmd = [PHP_BINARY,'-d','memory_limit=64M',__FILE__,$id];
$worker = proc_open($cmd,[], $pipes);
$killed = false;
try {
    $until = time()+150;
    while (time() < $until && proc_get_status($worker)['running']) {
        clearstatcache();
        if (is_file($large) && filesize($large) >= $size/2) {
            $killed = proc_terminate($worker,9);
            break;
        }
        usleep(2000);
    }
} finally {
    if (!$killed && proc_get_status($worker)['running']) proc_terminate($worker,9);
    proc_close($worker);
}
clearstatcache();
requireBreak($killed && is_file($large) && filesize($large)<$size,'Did not interrupt partial write');
$partial = filesize($large);
$state = $engine->status();
requireBreak(!$state['copies'] && $state['job']['id']===$id && $state['job']['cursor']===0
    && !file_exists("$vault/$id"),'Partial result visible or cursor lost');
echo "PASS SIGKILL after $partial of $size bytes, uncommitted and resumable\n";

// Keep descriptors open so that deleting and recreating an object cannot reuse its inode.
$goodHandle = fopen($path('a-good'),'rb');
$largeHandle = fopen($large,'rb');
$mtime = time()-7200;
touch($path('a-good'),$mtime);
file_put_contents($path('b-corrupt'),random_bytes(262144));
unlink($path('c-missing'));
unlink("$src/d-obsolete");
file_put_contents("$src/e-changed",random_bytes(262144));
file_put_contents("$src/f-added",random_bytes(262144));
$retry = proc_open($cmd,[], $pipes);
requireBreak(proc_close($retry)===0,'Resume failed');
$written = (int)file_get_contents('/handoff/written');
requireBreak($written < $size,'Large object rewritten from byte zero');
$job = $engine->status()['job'];
while ($job['state']==='verifying') {
    $job = $engine->step($id,$job['cursor']);
}
requireBreak($job['state']==='done' && $job['id']===$id && count($engine->status()['copies'])===1,'Publication');
requireBreak(($job['reused_bytes'] ?? 0) >= $partial + 262144,'Reuse counter missing or too small');
echo "PASS reused {$job['reused_bytes']} bytes across {$job['files_processed']} files processed\n";
$path = static fn(string $name) => "$vault/$id/files/".$object($name);
clearstatcache();
requireBreak(fstat($goodHandle)['ino']===fileinode($path('a-good')) && filemtime($path('a-good'))===$mtime,
    'Complete object rewritten');
requireBreak(fstat($largeHandle)['ino']===fileinode($path('z-large')),'Partial object replaced');
fclose($goodHandle);
fclose($largeHandle);
requireBreak(!file_exists($path('d-obsolete')) && !file_exists($stage),'Obsolete object or stale stage');
echo "PASS same job and both inodes, complete file untouched, resumed worker wrote $written bytes total\n";

$trial = Runtime::open($root,'db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe','oc_');
$result = $trial->restore($id,$job['sha256']);
foreach (['a-good','b-corrupt','c-missing','e-changed','f-added','z-large'] as $name) {
    $hash = hash_file('sha256',"$src/$name");
    requireBreak($hash===hash_file('sha256',$path($name)) && $hash===hash_file('sha256',"$target/$relative/$name"),
        "SHA-256 mismatch $name");
}
requireBreak(!file_exists("$target/$relative/d-obsolete"),'Removed file restored');
$db = new mysqli('db','trial',getenv('OCN_RESTORE_PASSWORD'),'probe');
requireBreak((int)$db->query('SELECT COUNT(*) FROM oc_order WHERE order_id=401')->fetch_row()[0]===1,'Restored order');
printf("PASS PHP %s DB %s restored %d tables %d files, order 401, six SHA-256 checks, deletion\n",
    PHP_VERSION,$db->server_info,count($result['tables']),$result['files']);
