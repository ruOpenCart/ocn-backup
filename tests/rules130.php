<?php
declare(strict_types=1);
use OcnBackup\{Schedule,Runtime,Notify};

if (PHP_SAPI !== 'cli' || getenv('OCN_RULES_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || getenv('OCN_NOTIFY_LIVE') || !is_file('/core.tar') || getcwd() !== '/var/www/html') exit(1);
require 'config.php';
if (DB_HOSTNAME !== 'db' || DB_DATABASE !== 'opencart' || DB_PREFIX !== 'oc_') exit(2);
require '/opt/module/system/library/schedule.php';
require '/opt/module/system/library/notify.php';
umask(0077);
function expectRule(bool $ok, string $why): void {
    if (!$ok) throw new LogicException($why);
}
$db = Runtime::open(getcwd(), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
$s = new Schedule($db);
$t = strtotime('2024-02-28 11:59:00 UTC');
$base = ['tested'=>'1','ocn_risk_ack'=>'1'];
expectRule($s->status()['cron_state'] === 'off', 'off');
$s->configure(['profile'=>'database','enabled'=>'1','time'=>'23:50','daily'=>'7','weekly'=>'4']+$base,$t);
expectRule($s->status($t)['cron_state'] === 'waiting','waiting');
$s->tick($t);
expectRule($s->status($t)['cron_state'] === 'ok' && $s->status($t+300)['cron_state'] === 'late','heartbeat');
$s->tick($t+300);
expectRule($s->status($t+300)['cron_state'] === 'ok','recovery');
echo "PASS heartbeat waiting, late, recovered\n";
$read = $s->rules(['op'=>'read']);
$cfg = $read['settings'];
$cfg['rules'] = [
    ['enabled'=>true,'profile'=>'database','time'=>'12:00','period'=>'month','day'=>31],
    ['enabled'=>true,'profile'=>'full','time'=>'12:00','period'=>'week','day'=>4],
    ['enabled'=>false,'profile'=>'database','time'=>'10:00','period'=>'day','day'=>1],
];
$payload = json_encode($cfg);
$revision = $read['revision'];
$save = $s->rules(['op'=>'save','report'=>'1']+compact('revision','payload')+$base,$t);
$due = strtotime('2024-02-29 12:00:00 UTC');
expectRule($save['next']===[$due,$due,null], 'February 29 and disabled rule');
$s->tick($due-1);
expectRule($s->status($due)['nearest'] === $due,'nearest');
$s->tick($due);
$s->tick($due+60);
$r = $s->rules(['op'=>'read']);
expectRule($r['next'] === [strtotime('2024-03-31 12:00 UTC'),$due+604800,null], 'clamp correction');
$stats = $s->status($due+60)['stats'];
expectRule(count($stats)===3 && $stats[2]['profile']==='full' && $stats[2]['state']==='done'
    && $stats[2]['bytes']>1000000 && $stats[2]['backup_ms']>0 && $stats[2]['restore_ms']===null, 'job statistics');
$s->tick($due+61);
expectRule($stats === $s->status($due+61)['stats'],'replay');
echo "PASS daily, weekly, monthly, leap day, simultaneous jobs, replay, size and duration\n";
$before = file_get_contents('/var/www/vault/.schedule.json');
expectRule(!str_contains($payload,'recipient') && !str_contains($payload,'report')
    && !str_contains($payload,'/var/') && !str_contains($payload,DB_PASSWORD),'secrets');
foreach (['{',str_replace('schedule.1','schedule.2',$payload),json_encode($cfg+['password'=>'example']),
    str_replace('"day":31','"day":32',$payload),str_replace('"daily":7','"daily":0',$payload)] as $bad) {
    try { $s->rules(['op'=>'preview','payload'=>$bad]); }
    catch (Throwable) { continue; }
    throw new LogicException('Accepted invalid settings');
}
$cfg['main']['time'] = '21:00';
$payload = json_encode($cfg);
$preview = $s->rules(['op'=>'preview','payload'=>htmlspecialchars($payload,ENT_QUOTES)]);
$in = ['op'=>'import','payload'=>$payload,'revision'=>$r['revision'],'digest'=>$preview['digest']];
foreach ([$in,['digest'=>'wrong']+$in+$base,['revision'=>'wrong']+$in+$base] as $bad) {
    try { $s->rules($bad); }
    catch (Throwable) { continue; }
    throw new LogicException('Unexpected import');
}
expectRule($before === file_get_contents('/var/www/vault/.schedule.json'),'preview changed state');
$changed = $s->rules($in+$base,$due+62);
expectRule($changed['settings']===$cfg && $changed['report'] && $changed['enabled'],'import');
echo "PASS strict export, dry run, stale revision, missing confirmation, round trip\n";
$s->tick($t+604800);
$s->tick($t+604801);
$sent = [];
$worker = new Notify(function ($channel,$to,$title,$body) use (&$sent) {
    expectRule(str_contains($body, '7 дней') && !str_contains($body,DB_PASSWORD), 'summary');
    $sent[] = $channel;
    return 'sent';
});
$worker->worker();
$worker->worker();
expectRule($sent === ['email','telegram'],'one delivery per channel');
echo "PASS weekly report delivered once to email and Telegram fakes\n";

// A held point must survive actual automatic rotation. Expire its lease only
// inside this disposable fixture; the production API may only extend leases.
$first = $db->scheduled('database', static function () {}, time() - 90000);
$last = $db->scheduled('database', static function () {}, time());
$hold = $db->protect($first['id'], $first['sha256'], 1);
$points = $db->automatic('database');
$rotated = $db->rotate($points, 1, 0);
expectRule(in_array($first['id'], $rotated['kept'], true), 'hold ignored');
$path = '/var/www/vault/.holds.json';
file_put_contents($path, json_encode([$first['id']=>time()-1]));
$rotated = $db->rotate($db->automatic('database'), 1, 0);
expectRule($rotated['removed'] === [$first['id']], 'expired lease');
try {
    $db->delete($last['id'], true);
    throw new LogicException('Deleted final automatic point');
} catch (RuntimeException $e) {
    expectRule($e->getMessage() === 'last', 'unexpected refusal');
}
// The other copy may vanish after trashing but before final purge.
$new = $db->scheduled('database', static function () {},time()+86400);
$db->delete($last['id'],true);
$dir = '/var/www/vault/'.$new['id'];
expectRule(rename($dir,$dir.'.offline'),'simulate missing storage');
try {
    try {
        $db->recycleAction($last['id'],$last['sha256'],true);
        throw new LogicException('Purged final automatic copy');
    } catch (RuntimeException $e) {
        expectRule($e->getMessage()==='last','unexpected purge error');
    }
    $db->recycleAction($last['id'],$last['sha256'],false);
} finally {
    expectRule(rename($dir.'.offline',$dir),'return storage');
}
echo "PASS final purge revalidates remaining automatic points, undo available\n";
foreach (['dispatch','destinations'] as $name) {
    $lock=fopen('/var/www/vault/.'.$name.'.lock','c');
    expectRule(flock($lock,LOCK_EX|LOCK_NB),'lock');
    try {
        $db->whileIdle(static function () { throw new LogicException('Updated during dispatch'); });
        throw new LogicException('Unexpected update');
    } catch (RuntimeException $e) {
        expectRule($e->getMessage()==='busy','wrong update refusal');
    } finally {
        fclose($lock);
    }
}
echo "PASS update denied during dispatch and destination changes\n";
echo "PASS rotation retained the protected point, expired lease, protected final automatic backup\n";
