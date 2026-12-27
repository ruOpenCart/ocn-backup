<?php
declare(strict_types=1);

// Only the disposable fixture in tests/probe5.ps1. The test changes grants for its own probe user.
if (PHP_SAPI !== 'cli' || !is_file('/core.tar') || getcwd() !== '/var/www/html'
    || getenv('OCN_PROBE_DIR') !== '/var/www/autotrial' || getenv('OCN_PROBE_USER') !== 'audit5'
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(2);
require 'config.php';
require DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
use OcnBackup\Runtime;
use OcnBackup\Schedule;
function requireSafe(bool $ok, string $why): void {
    if (!$ok) throw new LogicException($why);
}
function expectDenial(callable $fn, string $what): void {
    try {
        $fn();
    } catch (RuntimeException $e) {
        echo "PASS denied $what\n";
        return;
    }
    throw new LogicException('Missing rejection for ' . $what);
}
$engine = Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$job = $engine->status()['job'];
requireSafe($job['profile']==='full' && $job['state']==='done' && isset($job['automatic']), 'No fixture');
$vault = getenv('OCN_BACKUP_DIR');
$trial = getenv('OCN_PROBE_DIR');
$identity = $db->query("SELECT DATABASE(),COUNT(*) FROM oc_product")->fetch_row();
requireSafe($identity[0] === 'opencart' && $identity[1] > 0,'Unexpected fixture');
$db->query("GRANT SELECT ON opencart.oc_product TO 'trial'@'%'");
try {
    $manual = Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe',DB_PREFIX);
    expectDenial(fn()=>$manual->restore($job['id'],$job['sha256'],DB_DATABASE),'manual account with access to source');
    requireSafe($db->query("SHOW TABLES FROM probe")->num_rows===0,'Manual probe wrote before permission check');
} finally {
    $db->query("REVOKE SELECT ON opencart.oc_product FROM 'trial'@'%'");
}
$db->query("GRANT SELECT ON opencart.oc_product TO 'audit5'@'%'");
try {
    expectDenial(fn()=>$engine->rehearse($job),'overprivileged account');
} finally {
    $db->query("REVOKE SELECT ON opencart.oc_product FROM 'audit5'@'%'");
}
foreach (['OCN_PROBE_USER'=>DB_USERNAME,'OCN_PROBE_DIR'=>getcwd(),'OCN_PROBE_PASSWORD'=>''] as $key=>$bad) {
    $good = getenv($key);
    putenv("$key=$bad");
    try {
        expectDenial(fn()=>$engine->rehearse($job),$key);
    } finally {
        putenv("$key=$good");
    }
}
$alias = '/tmp/ocn-test-' . bin2hex(random_bytes(12));
requireSafe(symlink($trial,$alias),'symlink setup');
putenv("OCN_PROBE_DIR=$alias");
try {
    expectDenial(fn()=>$engine->rehearse($job),'symlink trial directory');
} finally {
    putenv("OCN_PROBE_DIR=$trial");
    unlink($alias);
}
$alias = "$vault/.audit-alias";
foreach (['.schedule.lock'=>fn()=>(new Schedule($engine))->acknowledge(),'.lock'=>fn()=>$engine->rehearse($job)] as $name=>$attempt) {
    requireSafe(link("$vault/$name",$alias),'hardlink setup');
    clearstatcache(true);
    try {
        expectDenial($attempt,'multiple links for '.$name);
    } finally {
        unlink($alias);
        clearstatcache(true);
    }
}
$unchanged = $db->query("SELECT DATABASE(),COUNT(*) FROM oc_product")->fetch_row();
requireSafe($identity===$unchanged && count(scandir($trial))===2, 'Source changed or trial data left over');
requireSafe($db->query("SHOW DATABASES LIKE 'ocnprobe%'")->fetch_all() === [['ocnprobeuntouched']], 'Schema leak');
$engine->download($job['id']);
expectDenial(fn()=>$engine->download($job['id'],'manifest.json'),'non-export file');
$settings = new Schedule($engine);
$now = time();
$set = $settings->configure(['enabled'=>'1','profile'=>'database','time'=>'01:30','daily'=>'1','weekly'=>'0',
    'probe_days'=>'30','tested'=>'1'],$now);
putenv('OCN_PROBE_DIR');
$first = $settings->tick($set['next']);
requireSafe($first['probe']['state']==='passed' && $first['probe']['files']===0 && $first['probe']['tables']>100,'DB only');
$second = $settings->tick($first['next']);
requireSafe($second['probe']===$first['probe'] && $second['kept']===2,'30 day protection');
$third = $settings->tick($first['probe']['at']+30*86400);
requireSafe($third['probe']['state']==='passed' && $third['probe']['id']!==$first['probe']['id']
    && $third['kept']===1 && $third['removed']===2,'Protected point not replaced');
requireSafe($db->query("SHOW DATABASES LIKE 'ocnprobe%'")->fetch_all() === [['ocnprobeuntouched']], 'Trial database leak');
echo "PASS database-only trial, 30-day cycle, rollover after successful import, unrelated schema untouched\n";
