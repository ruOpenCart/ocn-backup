<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || !is_file('/core.tar')
    || getenv('OCN_PROBE_DIR') !== '/var/www/autotrial' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
$file = '/var/www/vault/.schedule.json';
$state = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
if (!$state['enabled'] || $state['profile'] !== 'full') exit(2);
if ($argv[1] === 'init') {
    $state['daily'] = 1;
    $state['weekly'] = 0;
    $state['probe_days'] = 1;
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR));
    exit;
}
$p = $state['probe'];
if ($state['alerts'] || $p['state'] !== 'passed' || $p['tables'] !== 160 || $p['files'] < 4000
    || $state['kept'] !== 1 || $state['pinned']['full'] !== $p['id']
    || count(glob('/var/www/vault/*/manifest.json')) !== 1 || count(scandir('/var/www/autotrial')) !== 2) exit(3);
$manifest = json_decode(file_get_contents('/var/www/vault/'.$p['id'].'/manifest.json'),true,32,JSON_THROW_ON_ERROR);
if ($manifest['package'] !== $argv[2]) exit(4);
if ($argv[1] === 'start') file_put_contents('/tmp/first-probe',json_encode($p));
$first = json_decode(file_get_contents('/tmp/first-probe'),true);
if ($argv[1] === 'end') {
    if ($first['id'] === $p['id'] || $p['at'] - $first['at'] < 86400 || $state['removed'] !== 1) exit(5);
} elseif ($first !== $p || $state['removed'] !== 0) exit(6);
printf("PASS %s %d tables %d files %d removed %d elapsed\n",$argv[1],$p['tables'],$p['files'],$state['removed'],$p['at']-$first['at']);
