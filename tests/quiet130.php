<?php
declare(strict_types=1);
use OcnBackup\Writers;
if (PHP_SAPI!=='cli' || getenv('OCN_RULES_TEST')!=='isolated' || getenv('OCN_BACKUP_DIR')!=='/var/www/vault'
    || !Writers::active('/var/www/vault')) exit(2);
function demandQuiet(bool $ok): void {
    if (!$ok) throw new LogicException('quiet scan invariant');
}
function admitWriter(string $code) {
    $proc=proc_open([PHP_BINARY,'-r','require "/opt/guard.php";'.$code],[1=>['pipe','w']],$pipes);
    demandQuiet(is_resource($proc));
    return [$proc,$pipes[1]];
}
foreach (['off','quiet','admit','occupied','drift','fail'] as $mode) {
    putenv('OCN_BACKUP_QUIET_CHECK='.($mode==='off'?'0':'1'));
    $checks=[];
    $pinned=false;
    if ($mode==='occupied') {
        [$worker,$stream]=admitWriter('echo "ready\n"; usleep(350000);');
        demandQuiet(trim(fgets($stream))==='ready');
    }
    $expected=match ($mode) {
        'off','occupied'=>[true], 'quiet','fail'=>[false], default=>[false,true]
    };
    try {
        Writers::pin(function(bool $frozen) use ($mode,&$checks) {
            $checks[]=$frozen;
            if (!$frozen && in_array($mode,['admit','drift'],true)) {
                [$worker,$stream]=admitWriter('echo "done";');
                demandQuiet(stream_get_contents($stream)==='done' && proc_close($worker)===0);
            }
            if ($mode==='fail' || ($frozen && $mode==='drift')) throw new RuntimeException('changed');
        },function () use (&$pinned) { $pinned=true; });
    } catch (RuntimeException $e) {
        demandQuiet($e->getMessage()==='changed');
    }
    if ($mode==='occupied') {
        fclose($stream);
        demandQuiet(proc_close($worker)===0);
    }
    demandQuiet($checks===$expected && $pinned===!in_array($mode,['fail','drift'],true));
    demandQuiet(!file_exists('/var/www/vault/.scan-active'));
    echo "PASS writer guard $mode\n";
}
