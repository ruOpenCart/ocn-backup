<?php
declare(strict_types=1);
use OcnBackup\{BackupAlert, Notify, NotifyDelivery};

if (PHP_SAPI !== 'cli' || !is_file('/core.tar') || getcwd() !== '/var/www/html' || getenv('OCN_NOTIFY_TEST') !== 'isolated'
    || getenv('OCN_NOTIFY_LIVE') || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
require 'config.php';
require DIR_EXTENSION.'ocn_backup/system/library/notify.php';
function checkNotify(bool $ok,string $label): void {
    if (!$ok) throw new LogicException($label);
}
function rejectNotify(callable $call): void {
    try { $call(); } catch (RuntimeException) { return; }
    throw new LogicException('Invalid operation was allowed');
}
$db=new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE,(int)DB_PORT);
$to='test@example.test';
$marker='source-order-54321';
$now=time();
$transport=static function ($channel,$recipient,$title,$body) use (&$sent,&$off,&$now) {
    $sent[]=[$channel,$recipient,$title,$body,$now];
    if ($off==='timeout') return 'retry';
    return $channel==='telegram' ? NotifyDelivery::telegramResult($off ?: 200, '{"ok":true}') : 'sent';
};
$create=static function () use ($transport,&$now) {
    return new Notify($transport,static function () use (&$now) { return $now; });
};
$sent=[]; $off=0;
checkNotify(!$create()->enqueue('create','verify'),'Disabled');
rejectNotify(fn()=>(new Notify())->worker());
putenv('OCN_NOTIFY_EVENTS=backup,cloud,schedule,history,probe');
putenv('OCN_NOTIFY_EMAIL=invalid');
rejectNotify(fn()=>$create()->enqueue('test','test','','email'));
putenv("OCN_NOTIFY_EMAIL=$to");
putenv('OCN_NOTIFY_TELEGRAM_CHAT=-123456789');
$queue=$create();
checkNotify(!$queue->status()['pending'],'Initial queue');
BackupAlert::send($db,'oc_','create',$marker);
BackupAlert::send($db,'oc_','create',$marker);
checkNotify(count($queue->status()['pending'])===2,'Deduplication');
checkNotify($db->query("SELECT COUNT(*) FROM oc_notification WHERE title LIKE 'OCN Backup%'")->fetch_row()[0]==='1','Original bell');
$status=$queue->worker();
checkNotify(!$status['pending'] && count($status['history'])===2 && str_contains($sent[0][3],'копию'),'Russian label');
checkNotify(!$queue->enqueue('create',$marker),'Cooldown');
checkNotify(!str_contains(json_encode($sent),$marker),'Unknown reason exposed');
echo "PASS disabled by default, invalid address, OpenCart bell, deduplication, RU and no exception details\n";
putenv('OCN_NOTIFY_LANG=en-gb');
$queue=$create();
$off=429;
checkNotify($queue->enqueue('upload','quota','google')===2,'Quota');
$status=$queue->worker();
checkNotify(count($status['pending'])===1 && $status['pending'][0]['due']===$now+60,'Telegram rate limit');
checkNotify(str_contains($sent[2][3],'Upload failed') && $sent[2][2]==='OCN Backup · Google Drive','English labels');
$size=count($sent);
$queue->worker();
checkNotify(count($sent)===$size,'Early retry');
foreach ([60,120,240] as $delay) {
    $off='timeout';
    $now+=$delay;
    $status=$queue->worker();
}
checkNotify(!$status['pending'] && $status['history'][0]['state']==='failed'
    && $status['history'][0]['attempt']===4 && count($sent)===$size+3,'Retry cap');
checkNotify(NotifyDelivery::telegramResult(200,'bad')==='failed' && NotifyDelivery::telegramResult(403,'')==='failed'
    && NotifyDelivery::telegramResult(503,'')==='retry','Telegram permanent and transient errors');
echo "PASS EN, 429, timeout, retry delays, max attempts and channel independence\n";
$off=0;
checkNotify($queue->enqueue('test','test','','email')===1,'Test message');
putenv('OCN_NOTIFY_EMAIL=other@example.test');
$status=$queue->worker();
checkNotify($status['history'][0]['state']==='cancelled','Changed address');
checkNotify($queue->enqueue('test','test','','telegram')===1,'Test chat');
$queue->worker();
checkNotify(end($sent)[3]==='Notification delivery test.','Test delivery');
BackupAlert::send($db,'oc_','probe','verify','s3');
checkNotify($db->query("SELECT COUNT(*) FROM oc_notification WHERE title='OCN Backup · S3' AND text LIKE 'Trial restore failed%'")->fetch_row()[0]==='1','Probe bell');
Notify::signal('schedule','missed');
Notify::signal('history','error');
$status=$queue->worker();
checkNotify(!$status['pending'] && count(array_filter($sent,fn($r)=>str_contains($r[2],'S3')))===2,'S3 failure');
$raw=file_get_contents('/var/www/vault/.notify.json');
foreach ([$marker,$to,'-123456789','other@example.test'] as $secret) {
    checkNotify(!str_contains($raw,$secret) && !str_contains(json_encode($status),$secret),'Sensitive data persisted');
}
echo "PASS recipient change, tests, probe, schedule, history and redacted status\n";
