<?php
declare(strict_types=1);

use OcnBackup\{ImagePack, Recovery, Runtime};

const VAULT='/var/www/vault';
const ROOT='/srv/initial/web';
if (PHP_SAPI!=='cli' || getenv('OCN_FAULT130')!=='isolated' || getenv('OCN_DB_HOST')!=='db'
    || getenv('OCN_DB_DATABASE')!=='opencart' || !in_array(getenv('OCN_RESTORE_DATABASE'),['probe','fault_sql','fault_files'],true)
    || getenv('OCN_CURRENT')!=='/srv/current' || getenv('OCN_WEBROOT')!==ROOT
    || getenv('OCN_BACKUP_DIR')!==VAULT || disk_total_space(VAULT)!==288.0*1048576) exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
umask(0077);
function expect130(bool $valid, string $message): void {
    if (!$valid) throw new LogicException($message);
}
function db130(): mysqli {
    return new mysqli('db','root',getenv('OCN_DB_PASSWORD'),'opencart');
}
function read130(string $path): array {
    return json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
}
function journal130(): array {
    return read130(VAULT.'/.rescue.json');
}
function stamp130(mysqli $db,string $schema): string {
    $hash=hash_init('sha256');
    $result=$db->query("SELECT * FROM $schema.oc_aa_fault ORDER BY id",MYSQLI_USE_RESULT);
    $n=0;
    while ($row=$result->fetch_row()) {
        hash_update($hash,serialize($row));
        ++$n;
    }
    $result->free();
    expect130($n===16384,'incomplete table');
    return hash_final($hash);
}
function source130(): void {
    clearstatcache(true);
    $db=db130();
    expect130(realpath('/srv/current')==='/srv/initial' && !file_exists(VAULT.'/.maintenance')
        && file_get_contents('/srv/initial/storage/upload/audit.txt')==='order-402'
        && (int)$db->query('SELECT COUNT(*) FROM oc_order WHERE order_id IN (401,402)')->fetch_row()[0]===2
        && stamp130($db,'opencart')===file_get_contents('/handoff/db.sha256')
        && str_contains(file_get_contents('http://shop/'),'common-home'),'source damaged');
}
function start130(): void {
    $point=read130('/handoff/chain');
    $out=(new Recovery())->run('init',$point);
    expect130($out['newOrders']===1 && $out['files']>4900 && $out['tables']===160,'preview');
}
function supervise130(string $step): void {
    $db=db130();
    $db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
    $process=proc_open([PHP_BINARY,'-d','memory_limit=96M','-d','auto_prepend_file=',__FILE__,'worker',$step],[], $pipes);
    expect130(is_resource($process),'worker');
    $until=time()+240;
    try {
        while (time()<$until && proc_get_status($process)['running']) {
            clearstatcache(true);
            if ($step==='sql' && $db->query("SHOW TABLES FROM fault_sql LIKE 'oc_aa_fault'")->num_rows) {
                $count=(int)$db->query('SELECT COUNT(*) FROM fault_sql.oc_aa_fault')->fetch_row()[0];
                if ($count>0 && $count<16384) {
                    expect130(proc_terminate($process,19),'stop child');
                    file_put_contents('/handoff/partial',(string)$count);
                    while (!is_file('/handoff/stopped') && time()<$until) usleep(50000);
                    expect130(is_file('/handoff/stopped') && proc_terminate($process,18),'resume after DB crash');
                    expect130(proc_close($process)===0 && journal130()['phase']==='failed','DB failure not observed');
                    touch('/handoff/lost');
                    return;
                }
            } elseif (($step==='files' && is_dir('/srv/fault_files/web/admin/controller'))
                || ($step==='switch' && is_file('/handoff/switched'))) {
                expect130(proc_terminate($process,9),'SIGKILL');
                do {
                    $status=proc_get_status($process);
                    if ($status['running']) usleep(10000);
                } while ($status['running'] && time()<$until);
                expect130($status['signaled'] && $status['termsig']===9,'worker not killed');
                return;
            }
            usleep(10000);
        }
        throw new LogicException("missed interruption: $step");
    } finally {
        if (is_resource($process)) {
            if (proc_get_status($process)['running']) proc_terminate($process,9);
            proc_close($process);
        }
    }
}
$mode=$argv[1] ?? '';
$phase=$mode==='worker' ? $argv[2] : $mode;
if ($phase==='sql' || $phase==='files') {
    putenv("OCN_RESTORE_DIR=/srv/fault_$phase");
    putenv("OCN_RESTORE_DATABASE=fault_$phase");
}
// Supervisors must not acquire the guard that their child will pause exclusively.
if ($mode!=='activate') {
    define('OCN_RESCUE_LOCAL',true);
    require '/opt/backup/system/guard.php';
    require '/opt/backup/system/library/recovery.php';
}
if ($mode==='worker') {
    if ($phase==='switch') {
        (new Recovery(function(string $stage) {
            if ($stage==='after') {
                touch('/handoff/switched');
                sleep(180);
                throw new LogicException('expected SIGKILL');
            }
        }))->run('activate',['accept'=>'1','tested'=>'1','confirm'=>'1']);
        throw new LogicException('worker survived');
    }
    try { (new Recovery())->run('rehearse'); }
    catch (mysqli_sql_exception $e) {
        expect130($phase==='sql' && in_array($e->getCode(),[2006,2013],true),'unexpected query failure');
        exit(0);
    }
    throw new LogicException('missed import interruption');
}
if ($mode==='seed') {
    $db=db130();
    foreach (['fault_files','fault_sql'] as $target) {
        mkdir("/srv/$target",0700);
        $db->query("CREATE DATABASE $target CHARACTER SET utf8mb4");
        $db->query("GRANT ALL PRIVILEGES ON $target.* TO 'trial'@'%'");
    }
    $db->query('CREATE TABLE oc_aa_fault (id INT PRIMARY KEY, payload BLOB NOT NULL) ENGINE=InnoDB');
    $db->query("INSERT INTO oc_aa_fault VALUES(1,REPEAT(UNHEX(SHA2(1,256)),16))");
    for ($i=1;$i<16384;$i*=2) $db->query("INSERT INTO oc_aa_fault SELECT id+$i,REPEAT(UNHEX(SHA2(id+$i,256)),16) FROM oc_aa_fault");
    file_put_contents('/handoff/db.sha256',stamp130($db,'opencart'));
    $images=ROOT.'/image/catalog/rc130';
    mkdir($images,0700);
    for ($i=0;$i<1024;$i++) file_put_contents("$images/$i.png",str_repeat(hash('sha256',(string)$i,true),64));
    $engine=Runtime::open(ROOT,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
    $capture=static function(string $parent='') use ($engine):array {
        $job=$engine->start('full',[],['parent'=>$parent]);
        while (!in_array($job['state'],['done','failed'],true)) $job=$engine->step($job['id'],$job['cursor']);
        expect130($job['state']==='done','capture');
        return $job;
    };
    $base=$capture();
    file_put_contents("$images/delta.png",'delta');
    $child=$capture($base['id']);
    $point=['id'=>$child['id'],'digest'=>$child['sha256'],'base'=>$base['id']];
    file_put_contents('/handoff/chain',json_encode($point,JSON_THROW_ON_ERROR));
    echo "PASS PHP ".PHP_VERSION." DB {$db->server_info}, 16384 extra rows, 1025 image objects, full and incremental\n";
} elseif ($mode==='verify') {
    start130();
    $base=read130('/handoff/chain')['base'];
    $path=VAULT."/$base/files/".ImagePack::name();
    $f=fopen($path,'r+b');
    $byte=fread($f,1);
    rewind($f);
    fwrite($f,$byte ^ "\x01");
    fflush($f);
    try {
        (new Recovery())->run('rehearse');
        throw new LogicException('corrupt parent accepted');
    } catch (RuntimeException $e) {
        expect130($e->getMessage()==='files','unexpected chain error');
    } finally {
        rewind($f);
        fwrite($f,$byte);
        fclose($f);
    }
    expect130(journal130()['phase']==='failed' && db130()->query('SHOW TABLES FROM probe')->num_rows===0
        && count(scandir('/srv/rehearsal'))===2,'dirty target');
    source130();
    echo "PASS altered parent image pack rejected, target empty, source intact\n";
    $pad=VAULT.'/rc130-pad';
    $f=fopen($pad,'xb');
    $block=str_repeat('x',1048576);
    try {
        while (disk_free_space(VAULT)>8388608) expect130(fwrite($f,$block)===1048576,'fill');
        (new Recovery())->run('rehearse');
        throw new LogicException('disk check bypassed');
    } catch (RuntimeException $e) {
        expect130($e->getMessage()==='disk' && journal130()['phase']==='failed','unexpected space error');
    } finally {
        fclose($f);
        unlink($pad);
    }
    expect130(db130()->query('SHOW TABLES FROM probe')->num_rows===0 && count(scandir('/srv/rehearsal'))===2,'space partial');
    source130();
    echo "PASS 288 MiB private tmpfs reduced to 8 MiB free, restore rejected, source intact\n";
} elseif ($mode==='sql') {
    start130();
    try { supervise130('sql'); } catch (Throwable $error) { touch('/handoff/sql-failed'); throw $error; }
} elseif ($mode==='files') {
    source130();
    $count=(int)file_get_contents('/handoff/partial');
    expect130($count>0 && $count<16384 && (int)db130()->query('SELECT COUNT(*) FROM fault_sql.oc_aa_fault')->fetch_row()[0]===0,'failed transaction persisted');
    echo "PASS DB SIGKILL after observing $count uncommitted rows, restart rolled back transaction, source intact\n";
    start130();
    supervise130('files');
    expect130(journal130()['phase']==='ready' && is_dir('/srv/fault_files/web/admin/controller')
        && !is_file('/srv/fault_files/web/system/framework.php') && !file_exists(VAULT.'/.last-restore.json'),'partial published');
    source130();
    echo "PASS PHP SIGKILL during file restore, no success stamp, source intact\n";
} elseif ($mode==='switch') {
    start130();
    $state=(new Recovery())->run('rehearse');
    expect130($state['phase']==='tested' && stamp130(db130(),'probe')===file_get_contents('/handoff/db.sha256'),'clean retry');
    expect130(file_get_contents('/srv/rehearsal/web/image/catalog/rc130/delta.png')==='delta','restored child');
    echo "PASS clean retry {$state['tables']} tables {$state['files']} files, restored delta and 16384 matched rows\n";
    exit;
} elseif ($mode==='activate') {
    supervise130('switch');
    clearstatcache(true);
    expect130(realpath('/srv/current')==='/srv/rehearsal' && journal130()['phase']==='switching'
        && is_file(VAULT.'/.maintenance') && str_contains(get_headers('http://shop/')[0],'503'),'maintenance');
    echo "PASS PHP SIGKILL after switch, maintenance HTTP 503 until explicit recovery\n";
} elseif ($mode==='recover') {
    $state=(new Recovery())->run('recover');
    expect130($state['phase']==='rolled_back','rollback');
    source130();
    echo "PASS rollback to original database, order 402, document, 16384 matched rows and storefront\n";
} else exit(2);
