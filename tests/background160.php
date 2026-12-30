<?php
declare(strict_types=1);
function check($ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$zip = new ZipArchive();
check($zip->open('/opt/backup.zip') === true && $zip->extractTo('/var/www/html/extension/ocn_backup'), 'zip');
$zip->close();
putenv('OCN_WEBROOT=/var/www/html');
putenv('OCN_CORE_VERSION=4.1.0.4');
putenv('OCN_DB_HOST=db');
putenv('OCN_DB_USER=root');
putenv('OCN_DB_PASSWORD='.getenv('TEST_PASSWORD'));
$source = new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$source->query("CREATE TABLE oc_background (id INT PRIMARY KEY, payload MEDIUMBLOB) ENGINE=InnoDB");
for ($i=0;$i<12;$i++) $source->query("INSERT INTO oc_background VALUES ($i,REPEAT(0x0041FF,300000))");
require '/opt/ranges.php';
seedRanges($source);
function runCli(array $args, int $expected=0, string $stop=''): array {
    $cmd = [PHP_BINARY];
    if ($stop) {
        putenv("BREAK_AT=$stop");
        array_push($cmd,'-d','auto_prepend_file=/opt/interrupt.php');
    }
    $cmd[]='/var/www/html/extension/ocn_backup/system/backup.php';
    $p=proc_open([...$cmd,...$args], [1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if ($stop) {
        try {
            for ($i=0;$i<9000;$i++) {
                if (file_exists('/tmp/stopped')) {
                    unlink('/tmp/stopped');
                    $now=runCli(['progress','opencart','oc_']);
                    check($now['worker_active'] && !isset($now['sha256']), 'active');
                    if ($stop==='files') {
                        runCli(['worker','opencart','oc_'],75);
                        runCli(['enqueue','opencart','oc_'],75);
                    }
                    echo "SIGKILL $stop cursor=$now[cursor] processed=$now[processed] verified=$now[verified]\n";
                    return $now;
                }
                if (!proc_get_status($p)['running']) break;
                usleep(10000);
            }
            throw new RuntimeException("No checkpoint $stop ".stream_get_contents($pipes[2]));
        } finally {
            proc_terminate($p,9);
            proc_close($p);
        }
    }
    $out=stream_get_contents($pipes[1]);
    $err=stream_get_contents($pipes[2]);
    $code=proc_close($p);
    check($code===$expected, "$args[0] exit $code $err");
    return $code ? [] : json_decode($out,true,512,JSON_THROW_ON_ERROR);
}
$worker=['worker','opencart','oc_'];
$progress=['progress','opencart','oc_'];
check(runCli($worker)['state']==='idle','idle');
foreach (['database','full'] as $profile) {
    $id=runCli(['enqueue','opencart','oc_',$profile])['id'];
    runCli(['step','opencart','oc_',$id,'0'],1);
    runCli(['worker','opencart','wrong_'],1);
    foreach ($profile==='full' ? ['files','sql','verify','publish'] : ['verify'] as $phase) {
        if ($profile==='full' && $phase==='verify') rangeFaults($source,$worker,$id);
        $at=runCli([...$worker,$id],0,$phase);
        $now=runCli($progress);
        check(!$now['worker_active'] && $now['id']===$id && $now['cursor']===$at['cursor']
            && !isset($now['sha256']) && !runCli(['status','opencart','oc_'])['copies'],'partial');
        if ($phase==='sql') {
            check($now['reused_bytes']>0, 'reuse');
            echo "Reused $now[reused_bytes] bytes\n";
            $source->query("UPDATE oc_background SET payload='changed' WHERE id=0");
            check($source->affected_rows===1,'mutation');
            file_put_contents('/var/www/html/image/catalog/audit.png','updated');
        }
    }
    if ($profile==='database') {
        $f=fopen(getenv('OCN_BACKUP_DIR')."/.$id/data.sql",'r+b');
        fwrite($f,"\x00");
        fclose($f);
        runCli($worker,1);
        $failed=runCli(['status','opencart','oc_']);
        check($failed['job']['state']==='failed' && $failed['job']['error']==='verify'
            && !isset($failed['job']['sha256']) && !$failed['copies'],'corruption');
        echo "Corrupt first block rejected\n";
    }
}
$done=runCli([...$worker,$id]);
check($done['state']==='done' && runCli($worker)===$done && count(runCli(['status','opencart','oc_'])['copies'])===1,'done');
check(!$source->query('SHOW TABLES FROM probe')->num_rows && count(scandir(getenv('OCN_RESTORE_DIR')))===2,'empty');
putenv('OCN_DB_USER=trial');
putenv('OCN_DB_PASSWORD='.getenv('OCN_RESTORE_PASSWORD'));
runCli(['restore','probe',$id,$done['sha256']]);
require '/opt/audit.php';
check($done['sql_progress']['confirmed_bytes']===$meta['bytes'] && $done['sql_progress']['reused_bytes']>0,'confirmed');
echo json_encode($done['sql_progress']),PHP_EOL;
$rows=compareRanges($source,$db);
foreach ([$source,$db] as $conn) {
    $conn->set_charset('utf8mb4');
    $conn->query("SET time_zone='+00:00'");
    check($conn->query("SHOW TABLES LIKE 'oc_%'")->num_rows===count($meta['tables']),'coverage');
}
foreach ($meta['tables'] as $name=>$table) {
    if ($name==='oc_a_ranges') continue;
    $a=$source->query("SELECT * FROM `$name`")->fetch_all();
    $b=$db->query("SELECT * FROM `$name`")->fetch_all();
    sort($a);
    sort($b);
    check($a===$b,"Rows $name");
    $rows+=count($a);
}
check($done['sql_progress']['rows']===$rows,'row progress');
echo "PASS equal rows $rows\n";
