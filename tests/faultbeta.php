<?php
declare(strict_types=1);

use OcnBackup\Runtime;

const VAULT = '/tmp/vault';
const WEB = '/tmp/shop';
const DOCUMENT = 'storage/upload/test.bin';
if (PHP_SAPI !== 'cli' || getenv('OCN_FAULTBETA') !== 'isolated' || getenv('OCN_DB_HOST') !== 'db'
    || getenv('OCN_BACKUP_DIR') !== VAULT || getenv('OCN_RESTORE_DIR') !== '/tmp/restore'
    || disk_total_space(VAULT) !== 33554432.0) exit(2);
umask(0077);
require __DIR__.'/../ocn_backup.ocmod/system/guard.php';
require __DIR__.'/../ocn_backup.ocmod/system/library/runtime.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new LogicException($message);
}
function reject(callable $run, string $reason = ''): void {
    try {
        $run();
    } catch (RuntimeException $e) {
        if ($reason !== '' && $e->getMessage() !== $reason) throw $e;
        return;
    }
    throw new LogicException('Expected rejection '.$reason);
}
function engine(string $database = 'source'): OcnBackup\Engine {
    return Runtime::open(WEB,'db',3306,'root','',$database,'oc_');
}
if (($argv[1] ?? '') === 'lock') {
    engine()->whileIdle(static function () {
        echo "ready\n";
        fflush(STDOUT);
        check(fgets(STDIN) === "release\n",'lock handshake');
    });
    exit;
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('db','root','');
echo "PHP ",PHP_VERSION," MySQL ",$db->server_info,"\n";
$db->query('CREATE DATABASE source');
$db->query('CREATE DATABASE target');
$db->query('CREATE TABLE source.oc_item (id INT PRIMARY KEY) ENGINE=InnoDB');
$db->query('INSERT INTO source.oc_item VALUES (42)');
foreach ([WEB.'/admin',WEB.'/system/storage/upload','/tmp/restore'] as $dir) check(mkdir($dir,0700,true),'mkdir');
$engine = engine();
$target = engine('target');
$publish = static function (string $data, string $parent = '') use ($engine): array {
    check(file_put_contents(WEB.'/system/'.DOCUMENT,$data) === strlen($data),'fixture');
    $job = $engine->start('custom',['oc_item'],['groups'=>['documents'],'parent'=>$parent]);
    do {
        $job = $engine->step($job['id'],$job['cursor']);
    } while ($job['state'] === 'verifying');
    check($job['state'] === 'done','publish');
    return $job;
};
$first = $publish('first')['id'];
$middle = $publish('next',$first)['id'];
$last = $publish('next',$middle);
$id = $last['id'];
$restore = static fn() => $target->restore($id,$last['sha256']);
check($engine->chain($id)['chain'] === [$id,$middle,$first],'chain');
$worker = proc_open([PHP_BINARY,__FILE__,'lock'],[['pipe','r'],['pipe','w']],$pipes);
try {
    stream_set_timeout($pipes[1],10);
    check(fgets($pipes[1]) === "ready\n",'worker ready');
    foreach ([fn() => $engine->start('database'),fn() => $engine->delete($id),$restore] as $action) {
        reject($action,'busy');
    }
} finally {
    fwrite($pipes[0],"release\n");
    fclose($pipes[0]);
    fclose($pipes[1]);
    check(proc_close($worker) === 0,'worker exit');
}
check($engine->chain($id)['status'] === 'ok','release');
echo "PASS concurrent start, delete and restore while updating, lock released\n";

$file = VAULT."/$middle/files/".hash('sha256',DOCUMENT);
check(file_get_contents($file) === 'next','middle data');
file_put_contents($file,'lost');
$broken = $engine->chain($id);
check($broken['status'] === 'damaged' && $broken['failed_id'] === $middle
    && $broken['affected'] === [$middle,$id],'affected chain');
reject($restore);
check($db->query('SHOW TABLES FROM target')->num_rows === 0 && count(scandir('/tmp/restore')) === 2,'dirty target');
file_put_contents($file,'next');
check($engine->chain($id)['status'] === 'ok','repair');
echo "PASS damaged middle payload, descendants, clean refusal, repair\n";

$low = $engine->start('database')['id'];
$pad = fopen(VAULT.'/pad','xb');
try {
    $block = str_repeat('x',1048576);
    while (disk_free_space(VAULT) > 8388608) check(fwrite($pad,$block) === 1048576,'low space');
    reject(fn() => $engine->step($low,0),'disk');
    $failed = json_decode(file_get_contents(VAULT.'/job.json'),true,64,JSON_THROW_ON_ERROR);
    check($failed['id'] === $low && $failed['state'] === 'failed' && $failed['error'] === 'disk'
        && !file_exists(VAULT."/$low") && !file_exists(VAULT."/.$low"),'failed state');
    echo "PASS low space, persistent failure status, no publication\n";
} finally {
    fclose($pad);
    unlink(VAULT.'/pad');
}

$pending = $engine->start('database')['id'];
$pad = fopen(VAULT.'/pad','xb');
try {
    $block = str_repeat('x',1048576);
    while (($free = (int)disk_free_space(VAULT)) > 0) {
        $size = min($free,1048576);
        check(fwrite($pad,substr($block,0,$size)) === $size,'fill');
    }
    check(disk_free_space(VAULT) === 0.0 && !$engine->preview('database')['runnable'],'full');
    reject(fn() => @$engine->step($pending,0),'disk');
    check(!file_exists(VAULT."/$pending") && !file_exists(VAULT."/.$pending"),'partial publication');
} finally {
    fclose($pad);
    unlink(VAULT.'/pad');
}
$job = $engine->step($pending,0);
while ($job['state'] === 'verifying') $job = $engine->step($pending,$job['cursor']);
check($job['state'] === 'done' && $engine->chain($id)['status'] === 'ok','retry');
echo "PASS zero free bytes, disk error, no publication, retry\n";
$restore();
check(file_get_contents('/tmp/restore/'.DOCUMENT) === 'next'
    && $db->query('SELECT id FROM target.oc_item')->fetch_all() === [['42']]
    && $db->query('SELECT id FROM source.oc_item')->fetch_all() === [['42']],'restored data');
echo "PASS chain restored into empty database and directory, source intact\n";
