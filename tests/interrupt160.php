<?php
namespace OcnBackup;
require '/opt/guard.php';

// Only loaded by a disposable CLI child. Stop after a real atomic checkpoint.
function rename($from, $to) {
    if (getenv('BREAK_AT')==='torn' && basename($to)==='job.json'
        && (json_decode(file_get_contents($from),true)['sql_progress']['table_rows'] ?? 0)===49152) {
        touch('/tmp/stopped');
        sleep(60);
    }
    $ok = \rename($from, $to);
    if ($ok && basename($to) === 'job.json') {
        $j = json_decode(file_get_contents($to), true);
        $count=$j['sql_progress']['table_rows'] ?? 0;
        if (getenv('BREAK_AT')==='verify' && $j['profile']==='full' && $count===65536) {
            $other = new \mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
            $other->query('INSERT INTO oc_zz_heap VALUES(-1)');
            $other->close();
        }
        $stop = match (getenv('BREAK_AT')) {
            'range' => $count===32768,
            'repeat' => $count===98304,
            'files' => ($j['files_processed'] ?? 0) >= 512,
            'sql' => $j['state'] === 'running' && $j['processed'] > 2,
            'verify' => $j['state'] === 'verifying' && $j['verified'] > 0,
            default => false
        };
        if ($stop) {
            touch('/tmp/stopped');
            sleep(60);
        }
    }
    if ($ok && getenv('BREAK_AT') === 'publish' && preg_match('/^[a-f0-9]{32}$/D', basename($to))) {
        touch('/tmp/stopped');
        sleep(60);
    }
    return $ok;
}
