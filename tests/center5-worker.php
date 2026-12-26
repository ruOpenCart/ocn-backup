<?php
declare(strict_types=1);

// Only the CLI supervisor runs without guard. Workers must enter the normal guard.
if (PHP_SAPI !== 'cli' || getenv('ACCEPT_CASE') !== 're1' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || getenv('OCN_RESTORE_DATABASE') !== 'probe' || !is_dir('/handoff')) exit(2);

function awaitMarker(string $name): void {
    $deadline = time()+200;
    while (!is_file('/handoff/'.$name)) {
        if (time()>$deadline) throw new RuntimeException('Missing '.$name);
        usleep(100000);
    }
}
try {
    awaitMarker('start');
    require '/var/www/html/admin/config.php';
    foreach ([
        'WEBROOT'=>dirname(DIR_APPLICATION),'ADMIN'=>rtrim(DIR_APPLICATION,'/'),'STORAGE'=>rtrim(DIR_STORAGE,'/'),
        'DB_HOST'=>DB_HOSTNAME,'DB_PORT'=>DB_PORT,'DB_DATABASE'=>DB_DATABASE,'PREFIX'=>DB_PREFIX,
        'DB_USER'=>DB_USERNAME,'DB_PASSWORD'=>DB_PASSWORD,'CORE_VERSION'=>'4.1.0.4'
    ] as $name=>$value) putenv("OCN_$name=$value");
    $cmd = [PHP_BINARY,DIR_EXTENSION.'ocn_backup/system/update.php','worker'];
    $out = [1=>['file','/dev/null','w'],2=>['file','/dev/null','w']];
    $worker = proc_open($cmd,$out,$pipes);
    $deadline = time()+100;
    $killed = false;
    try {
        while (time()<$deadline && proc_get_status($worker)['running']) {
            clearstatcache();
            foreach (glob('/var/www/vault/.*/files.ndjson') as $index) {
                if (filesize($index)>600000) {
                    $killed = proc_terminate($worker,9);
                    $id = substr(basename(dirname($index)),1);
                    break 2;
                }
            }
            usleep(10000);
        }
    } finally {
        if (!$killed && proc_get_status($worker)['running']) proc_terminate($worker,9);
        proc_close($worker);
    }
    if (!$killed || !preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('SIGKILL');
    file_put_contents('/handoff/interrupted',$id);
    awaitMarker('resume');
    $retry = proc_open($cmd,$out,$pipes);
    if (proc_close($retry)!==0 || !is_file("/var/www/vault/$id/manifest.json")) throw new RuntimeException('Resume');
    touch('/handoff/finished');
} catch (Throwable $e) {
    file_put_contents('/handoff/failure',(string)$e->getLine());
    exit(1);
}
