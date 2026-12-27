<?php
declare(strict_types=1);
use OcnBackup\Runtime;

$run=$argv[1] ?? '';
$vault=getenv('OCN_BACKUP_DIR');
if (PHP_SAPI!=='cli' || getenv('OCN_LARGE_TEST')!=='isolated' || !preg_match('/^(?:beta|rc)[12]$/D',$run)
    || $vault!=="/srv/large-vault/$run" || getenv('OCN_DB_HOST')!=='db' || getenv('OCN_DB_DATABASE')!=='opencart') exit(2);
umask(0077);
function demandPerf(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
if (($argv[2] ?? '')==='observer') {
    // The storefront rejects LOCK_SH|LOCK_NB failures. Observe the same gate,
    // without taking a writer lease or interfering with the writer drain.
    $gate=fopen("$vault/.admission",'rb');
    $probes=0;
    $until=hrtime(true)+900000000000;
    $last=hrtime(true);
    echo "READY\n";
    flush();
    while (hrtime(true)<$until) {
        $before=hrtime(true);
        if (!flock($gate,LOCK_SH|LOCK_NB,$blocked)) {
            $hit=hrtime(true);
            demandPerf($blocked===1 && flock($gate,LOCK_SH),'gate');
            $end=hrtime(true);
            flock($gate,LOCK_UN);
            echo json_encode([$hit,$end,$before-$last,$probes]),"\n";
            exit;
        }
        flock($gate,LOCK_UN);
        $last=$before;
        $probes++;
        usleep(2000);
    }
    exit(1);
}
$rc=str_starts_with($run,'rc');
$module=$rc?'/opt/backup/rc':'/opt/backup';
demandPerf((new ReflectionClass(OcnBackup\Writers::class))->getFileName()==="$module/system/guard.php",'guard origin');
if ($rc) putenv('OCN_BACKUP_QUIET_CHECK=1');
demandPerf((getenv('OCN_BACKUP_QUIET_CHECK')==='1')===$rc,'mode');
require $module.'/system/library/runtime.php';
$engine=Runtime::open('/srv/initial/web','db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
$proc=proc_open([PHP_BINARY,'-d','auto_prepend_file=',__FILE__,$run,'observer'],[1=>['pipe','w']],$pipes);
demandPerf(is_resource($proc),'proc');
try {
    demandPerf(fgets($pipes[1])==="READY\n",'observer');
    $t=hrtime(true);
    $job=$engine->start('full',[],['gzip'=>true]);
    do {
        $job=$engine->step($job['id'],$job['cursor']);
        if ($job['cursor']===1) $captured=hrtime(true);
    } while ($job['state']==='verifying');
    $done=hrtime(true);
    demandPerf($job['state']==='done','job failed');
    stream_set_timeout($pipes[1],2);
    [$hit,$end,$gap,$probes]=json_decode((string)fgets($pipes[1]),true,8,JSON_THROW_ON_ERROR);
    demandPerf($hit>=$t && $end>$hit && $end<=$done && $probes>0,'observation window');
} finally {
    if (proc_get_status($proc)['running']) proc_terminate($proc);
    fclose($pipes[1]);
    proc_close($proc);
}
printf("TIMING %s paused %.6fs poll-gap %.6fs capture %.3fs total %.3fs PHP peak %.1f MiB\n",
    $run,($end-$hit)/1e9,$gap/1e9,($captured-$t)/1e9,($done-$t)/1e9,memory_get_peak_usage(true)/1048576);
$dir=$vault.'/'.$job['id'];
$raw=file_get_contents("$dir/manifest.json");
demandPerf(hash_equals($job['sha256'],hash('sha256',$raw)),'manifest');
$m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
demandPerf($m['package']===($rc?'1.3.0-rc.1':'1.3.0-beta.1'),'package');
$rows=array_sum(array_column($m['tables'],'rows'));
$index="$dir/files.ndjson";
demandPerf($m['files']['index']['sha256']===hash_file('sha256',$index) && $m['sql_sha256']===hash_file('sha256',"$dir/data.sql"),'digest');
$fh=fopen($index,'rb');
$ctx=hash_init('sha256');
$n=0;
while (($line=fgets($fh))!==false) {
    [$name,$item]=json_decode($line,true,8,JSON_THROW_ON_ERROR);
    demandPerf($item['source']===$job['id'],'unexpected parent');
    hash_update($ctx,serialize([$name,$item['bytes'],$item['sha256']]));
    $n++;
}
demandPerf(feof($fh) && $n===$m['files']['count'] && $n>=100000 && $rows>=270000,'counts');
fclose($fh);
$identity=json_encode([$rows,$n,$m['sql_sha256'],hash_final($ctx)]);
if ($run==='beta1') file_put_contents('/handoff/baseline',$identity);
demandPerf(file_get_contents('/handoff/baseline')===$identity,'inconsistent SQL or files between captures');
echo "PASS $run $rows rows $n files same SQL and file digests\n";
