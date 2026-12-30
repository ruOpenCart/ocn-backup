<?php
declare(strict_types=1);
use OcnBackup\Runtime;
use OcnBackup\Schedule;

if (PHP_SAPI!=='cli' || getenv('OCN_DRILL_TEST')!=='disposable' || getcwd()!=='/var/www/html'
    || is_dir('/sys/class/net/eth0') || getenv('OCN_BACKUP_DIR')!=='/tmp/transfer-vault') exit(2);
umask(0077);
require 'config.php';
require '/package/system/guard.php';
require '/package/system/library/schedule.php';
function expect160(bool $condition,string $why): void {
    if (!$condition) throw new RuntimeException($why);
}
$engine=Runtime::open(getcwd(),DB_HOSTNAME,3306,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$db=new mysqli('localhost','root',getenv('TEST_PASSWORD'),'opencart');
$root='/tmp/auto';
mkdir($root,0700);
putenv("OCN_PROBE_DIR=$root");
foreach (['PROBE'=>'ocnprobe','TRANSFER'=>'ocndrill'] as $kind=>$name) {
    $password=bin2hex(random_bytes(18));
    $db->query("CREATE USER '$name'@'localhost' IDENTIFIED BY '$password'");
    $db->query("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES ON ".chr(96).$name.'%'.chr(96).".* TO '$name'@'localhost'");
    putenv("OCN_{$kind}_USER=$name");
    putenv("OCN_{$kind}_PASSWORD=$password");
}
putenv('OCN_CLONE_PASSWORD='.bin2hex(random_bytes(18)));
putenv('OCN_PROBE_STOREFRONT=1');
$seed=function () use ($engine) {
    $job=$engine->start('full');
    while (!in_array($job['state'],['done','failed'],true)) $job=$engine->step($job['id'],$job['cursor']);
    expect160($job['state']==='done','seed');
    return $job;
};
$select=function ($point) {
    putenv('OCN_CLONE_SEED_ID='.$point['id']);
    putenv('OCN_CLONE_SEED_SHA256='.$point['sha256']);
};
$good=$seed();
$select($good);
$schedule=new Schedule($engine);
$now=time();
$options=['enabled'=>'1','tested'=>'1','time'=>'03:00','daily'=>'1','weekly'=>'0','probe_days'=>'1','profile'=>'full'];
$quick=getenv('TRANSFER_FOCUS')==='beta160';
if ($quick) $options['chain_span']='3';
$schedule->configure($options,$now);
$step=function ($site,$reason=null) use (&$now,$db,$root,$schedule) {
    $state=$schedule->tick($now+=86400);
    $trial=$state['probe'];
    $event=\OcnBackup\RestoreHistory::report(getenv('OCN_BACKUP_DIR'),null,null)['rows'][0]??[];
    expect160(($event['type']??null)==='scheduled' && $event['state']===$trial['state']
        && $event['point']===substr($trial['id'],0,12) && $event['window']==='none','scheduled history');
    $safe=array_intersect_key($trial,array_flip(['profile','state','storefront','duration_ms','restore_ms','storefront_ms','reason','tables','files']));
    $safe['at']=time();
    echo json_encode($safe),PHP_EOL;
    expect160(($trial['reason']??null)===$reason && $trial['state']===($reason?'failed':'passed')
        && $trial['storefront']===$site && $trial['duration_ms']>0 && $trial['restore_ms']>0,'report');
    if ($site==='passed') expect160($trial['storefront_ms']>0 && $trial['duration_ms']>=$trial['restore_ms']+$trial['storefront_ms'],'duration');
    expect160(count(scandir($root))===2 && !$db->query("SHOW DATABASES LIKE 'ocnprobe%'")->num_rows
        && !$db->query("SHOW DATABASES LIKE 'ocndrill%'")->num_rows,'cleanup');
    if ($reason) expect160($state['removed']===0 && $state['pinned']['full']!==$trial['id'],'rotation');
    return $trial;
};
$first=$step('passed');
expect160($schedule->tick($now+1)['probe']===$first,'duplicate');
if ($quick) {
    $second=$step('passed');
    $chain=$engine->chain($second['id']);
    expect160($chain['status']==='ok' && count($chain['chain'])===2,'incremental rehearsal');
    echo "PASS scheduled chain and isolated storefront\n";
    require '/fanout160.php';
    exit;
}
$entry=file_get_contents('index.php');
file_put_contents('index.php','<?php exit(1);');
$step('failed','code');
$select($seed());
$step('failed','catalog');
file_put_contents('index.php',$entry);
$select($good);
putenv('OCN_CLONE_SEED_SHA256='.str_repeat('0',64));
$step('failed','seed');
$select($good);
$step('passed');
$options['profile']='database';
$schedule->configure($options,$now);
$step('database');
// Model the last durable state left by a killed cron process.
$file=getenv('OCN_BACKUP_DIR').'/.schedule.json';
$stale=json_decode(file_get_contents($file),true);
$stale['probe']=['state'=>'running','at'=>$now,'profile'=>'database','id'=>$stale['probe']['id']];
file_put_contents($file,json_encode($stale));
$probe=$schedule->tick($now+1)['probe'];
expect160($probe['state']==='failed' && $probe['reason']==='interrupted' && !isset($probe['duration_ms']),'interruption');
echo "PASS interrupted scheduler detected\n";
echo "PASS isolated rehearsal, cleanup, failures, recovery and database only\n";
