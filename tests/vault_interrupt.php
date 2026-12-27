<?php
declare(strict_types=1);

use OcnBackup\VaultStore;

if (PHP_SAPI !== 'cli' || !isset($run,$id,$provider,$digest) || getenv('VAULT_BETA') !== '1') exit(1);

// Interrupt the receiving worker after the first durable checkpoint. Throttle
// only this attempt, leaving enough time to terminate before the second fsync.
$settings = "$keys/$provider.json";
file_put_contents($settings,json_encode(['rate_kib'=>2048]+$config, JSON_THROW_ON_ERROR));
$proc = proc_open([PHP_BINARY,'/ocn_backup.ocmod/system/backup.php','vault','download',$provider,$id,$digest,'--tested'],
    [1=>['pipe','w'],2=>['pipe','w']], $pipes);
checkVault(is_resource($proc), 'Start download worker');
$checkpoint = "$path.$provider.part.json";
try {
    $end = microtime(true)+30;
    do {
        clearstatcache();
        if (is_file($checkpoint)) break;
        usleep(10000);
    } while (microtime(true)<$end && proc_get_status($proc)['running']);
} finally {
    if (proc_get_status($proc)['running']) proc_terminate($proc,9);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    file_put_contents($settings,json_encode($config,JSON_THROW_ON_ERROR));
}
clearstatcache();
checkVault(!is_file($path) && is_file($checkpoint),'Interrupted download');
$result = $run('download',$id,$digest);
checkVault($result['resumed_bytes'] === VaultStore::PART && !file_exists($checkpoint),'Partial download restart');
echo "PASS $provider interrupted worker, resumed {$result['resumed_bytes']} bytes\n";
