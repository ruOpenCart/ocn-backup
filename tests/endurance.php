<?php
declare(strict_types=1);
use OcnBackup\{Schedule, Runtime, Notify};
if (PHP_SAPI !== 'cli' || getenv('OCN_RULES_TEST') !== 'isolated' || getenv('OCN_NOTIFY_LIVE')
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || getcwd() !== '/var/www/html') exit(1);
function checkCycle(bool $ok, string $label): void {
    if (!$ok) throw new LogicException($label);
}
require 'config.php';
checkCycle(DB_HOSTNAME==='db' && DB_DATABASE==='opencart' && DB_PREFIX==='oc_', 'target');
umask(0077);
$d = (int)$argv[1];
$t = strtotime('2026-02-21 00:00:00 UTC') + $d * 86400;
if (!$d) {
    $zip = new ZipArchive;
    checkCycle($zip->open('/beta.zip')===true && $zip->extractTo('/tmp/beta'),'zip');
    $sql = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE);
    $password = $sql->real_escape_string(getenv('OCN_PROBE_PASSWORD'));
    $sql->query("CREATE USER 'audit5'@'%' IDENTIFIED BY '$password'");
    $sql->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON `ocnprobe%`.* TO 'audit5'@'%'");
}
require '/tmp/beta/system/library/schedule.php';
require '/tmp/beta/system/library/notify.php';
$engine=Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$s=new Schedule($engine);
if (!$d) {
    $base=['enabled'=>'1','tested'=>'1','ocn_risk_ack'=>'1'];
    $s->configure(['profile'=>'database','time'=>'00:01','daily'=>'2','weekly'=>'0','probe_days'=>'1']+$base,$t);
    $cfg=$s->rules(['op'=>'read']);
    $s->rules(['op'=>'save','report'=>'1','revision'=>$cfg['revision'],'payload'=>json_encode($cfg['settings'])]+$base,$t);
}
checkCycle(count($s->status($t)['stats'])===$d,'history after restart');
for ($i=0;$i<1440;$i++) $s->tick($t+$i*60);
$r=$s->status($t+86340);
checkCycle(count($r['stats'])===$d+1 && $r['stats'][$d]['state']==='done' && $r['cron_state']==='ok','stats');
checkCycle($r['probe']['state']==='passed' && $r['probe']['tables']>=159 && $r['probe']['at']===$t+60,'restore');
checkCycle(count(glob('/var/www/vault/*/manifest.json'))===min($d+1,2) && $r['removed']===(int)($d>=2),'rotation');
$sent=[];
$worker=new Notify(function ($channel,$to,$title,$body) use (&$sent) {
    checkCycle(str_contains($body,'7 дней') && !str_contains($body,DB_PASSWORD),'report');
    $sent[]=$channel;
    return 'sent';
});
$worker->worker();
$worker->worker();
checkCycle($sent===($d && $d%7===0 ? ['email','telegram'] : []),'delivery');
echo "PASS day $d ticks 1440 tables {$r['probe']['tables']} removed {$r['removed']} sent ".count($sent)."\n";
