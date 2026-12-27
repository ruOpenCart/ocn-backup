<?php
declare(strict_types=1);

namespace OcnBackup;

if (PHP_SAPI !== 'cli' || getenv('OCN_DAY_TEST') !== 'disposable' || getcwd() !== '/var/www/html'
    || !is_file('/core.tar') || getenv('OCN_PROBE_DIR') !== '/var/www/autotrial'
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);

// Only the first cron process sees yesterday's module clock. The host,
// OpenCart and database keep real time. Never rewrite a probe or manifest.
if ($argv[0] === 'extension/ocn_backup/system/cron.php') {
    require '/opt/guard.php';
    function time(): int {
        return \time() - 86400;
    }
    return;
}

require 'config.php';
if (DB_HOSTNAME !== 'db' || DB_DATABASE !== 'opencart' || DB_PREFIX !== 'oc_') exit(2);
$path = '/var/www/vault/.schedule.json';
$state = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
$db = new \mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$mode = $argv[1];
if ($mode === 'yesterday') {
    if ($state['probe'] || $state['next'] > \time() || glob('/var/www/vault/*/manifest.json')) exit(3);
    $state['next'] -= 86400;
    if (!file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR))) exit(4);
    // probe5 setup already scheduled the first OpenCart invocation.
    exit(0);
} elseif ($mode === 'today' || $mode === 'repeat') {
    $first = json_decode(file_get_contents('/tmp/first-probe'), true, 32, JSON_THROW_ON_ERROR);
    if ($mode === 'today') {
        if ($first !== $state['probe'] || $state['next'] > \time() || $first['at'] > \time()-86400) exit(5);
    } else {
        if (file_exists('/var/www/vault/'.$first['id']) || $state['next'] <= \time()) exit(6);
        if (!file_put_contents('/tmp/day120-state', json_encode($state, JSON_THROW_ON_ERROR))) exit(7);
    }
} elseif ($mode === 'check') {
    if ($state !== json_decode(file_get_contents('/tmp/day120-state'), true, 32, JSON_THROW_ON_ERROR)
        || $db->query("SHOW DATABASES LIKE 'ocnprobe%'")->fetch_all() !== [['ocnprobeuntouched']]) exit(8);
    $db->query('SELECT * FROM ocnprobeuntouched.sentinel');
    exit("PASS repeated cron, unchanged point and untouched external schema\n");
} else {
    exit(9);
}
$db->query("UPDATE oc_cron SET date_modified=NOW()-INTERVAL 2 MINUTE WHERE code='ocn_backup'");
if ($db->affected_rows !== 1) exit(10);
