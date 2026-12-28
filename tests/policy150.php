<?php
declare(strict_types=1);
use OcnBackup\{Engine, Files, Notify, NotifyDelivery};

// php -n in a disposable Linux container. No database client, network or store.
if (PHP_SAPI !== 'cli' || extension_loaded('mysqli') || getenv('OCN_NOTIFY_LIVE')
    || getenv('OCN_POLICY_TEST') !== 'isolated' || PHP_OS_FAMILY !== 'Linux') exit(1);
if (!class_exists('mysqli')) {
    class mysqli { public string $server_info = 'fixture'; }
}
require __DIR__.'/../ocn_backup.ocmod/system/library/engine.php';
require __DIR__.'/../ocn_backup.ocmod/system/library/notify.php';
function checkPolicy(bool $ok, string $label): void {
    if (!$ok) throw new LogicException($label);
}
umask(0077);
$base = '/tmp/policy-'.bin2hex(random_bytes(10));
$vault = "$base/vault";
$web = "$base/web";
foreach ([$base,$web,"$web/admin","$web/image","$base/storage",$vault] as $dir) mkdir($dir,0700);
putenv("OCN_BACKUP_DIR=$vault");
putenv("OCN_WEBROOT=$web");
putenv('OCN_NOTIFY_EMAIL');
putenv('OCN_NOTIFY_TELEGRAM_CHAT=-123456789');
putenv('OCN_NOTIFY_EVENTS=backup');
putenv('OCN_NOTIFY_LANG=en-gb');
$sent = [];
$transport = static function ($channel,$recipient,$title,$body) use (&$sent) {
    checkPolicy($channel === 'telegram','wrong channel');
    $sent[] = "$title $body";
    return NotifyDelivery::telegramResult(count($sent) === 1 ? 200 : 403, '{"ok":true}');
};
$clock = static fn()=>1700000000;
checkPolicy(!(new Notify($transport,$clock))->enqueue('completed','ok'),'opt-in');
putenv('OCN_NOTIFY_EVENTS=completed,backup');
$queue = new Notify($transport,$clock);
$queue->enqueue('completed','ok');
$queue->enqueue('create','/private/path?token=marker');
$status = $queue->worker();
checkPolicy(array_column($status['history'],'state') === ['failed','sent']
    && str_contains($sent[0],'verified') && str_contains($sent[1],'failed')
    && str_contains($sent[1],'2023-11-14 22:13:20 UTC'),'delivery');
checkPolicy(!preg_match('~marker|private/path|123456789~',implode($sent).file_get_contents("$vault/.notify.json")),'leak');
putenv('OCN_NOTIFY_LANG=ru-ru');
$ru = new Notify($transport,static fn()=>1700000600);
$ru->enqueue('completed','ok');
$ru->worker();
checkPolicy(str_contains($sent[2],'Локальная копия создана и проверена.'),'Russian completion');
echo "PASS Telegram stub, opt-in, UTC, success, rejection, redaction\n";

putenv('OCN_CLOUD_MODE');
putenv('OCN_BACKUP_LIMIT_BYTES');
putenv('OCN_BACKUP_LIMIT_CONFIRM');
$roots = [$web,"$base/storage","$web/admin"];
$engine = new Engine(new mysqli(),$vault,'1.4.1','oc_',$roots);
$files = new Files($web,"$base/storage","$web/admin",$vault);
file_put_contents("$web/image/example.jpg",str_repeat('a',1024));
$index = $sizes = [];
$make = static function (string $parent = '',bool $manual = false) use ($vault,$files,&$sizes,&$index) {
    $id = bin2hex(random_bytes(16));
    $dir = "$vault/.$id";
    mkdir($dir);
    file_put_contents("$dir/data.sql","SELECT 1;\n");
    $meta = ['id'=>$id,'format'=>1,'package'=>'1.4.1','server'=>'fixture','prefix'=>'oc_','profile'=>'full',
        'structure'=>true,'data'=>true,'tables'=>['oc_item'],'completed'=>gmdate('c'),'consistency'=>'frozen',
        'bytes'=>filesize("$dir/data.sql"),'sql_sha256'=>hash_file('sha256',"$dir/data.sql"),
        'files'=>$files->capture($id,['images'],$parent)];
    file_put_contents("$dir/manifest.json",json_encode($meta,JSON_THROW_ON_ERROR));
    $sizes[$id] = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS)) as $file) {
        $sizes[$id] += $file->getSize();
    }
    if (!$manual) $index[$id] = ['profile'=>'full','prefix'=>'oc_','sha256'=>hash_file('sha256',"$dir/manifest.json"),
        'timestamp'=>1700000000+count($sizes)*86400];
    rename($dir,"$vault/$id");
    return $id;
};
$parent = $make();
$child = $make($parent);
$held = $make();
$root = $make();
$manual = $make($root,true);
$latest = $make();
file_put_contents("$vault/.automatic.json",json_encode($index));
file_put_contents("$vault/.holds.json",json_encode([$held=>time()+3600]));
$rotate = static fn()=>$engine->rotate($engine->automatic('full'),7,4);
checkPolicy($rotate() === ['removed'=>[],'kept'=>array_reverse(array_keys($index))],'disabled');
putenv('OCN_BACKUP_LIMIT_BYTES=1');
try { $rotate(); throw new LogicException('unconfirmed'); }
catch (RuntimeException $e) { checkPolicy($e->getMessage() === 'rotation','confirmation'); }
putenv('OCN_BACKUP_LIMIT_CONFIRM=tested-independent-copy-accept-deletion');
$r = $rotate();
checkPolicy(!$r['removed'] && !$r['storage']['met'] && $r['storage']['bytes'] === array_sum($sizes),'unreachable');
$limit = array_sum($sizes)-$sizes[$child]-$sizes[$parent];
putenv("OCN_BACKUP_LIMIT_BYTES=$limit");
$r = $rotate();
checkPolicy($r['removed'] === [$child,$parent] && $r['storage']['met'] && $r['storage']['bytes'] === $limit,'leaf first');
checkPolicy($r['kept'] === [$latest,$root,$held] && is_dir("$vault/$manual") && !$rotate()['removed'],'protection');
putenv('OCN_BACKUP_LIMIT_BYTES=0');
$index = json_decode(file_get_contents("$vault/.automatic.json"),true);
$another = $make();
file_put_contents("$vault/.automatic.json",json_encode($index));
$r = $engine->rotate($engine->automatic('full'),1,0);
checkPolicy($r === ['removed'=>[$latest], 'kept'=>[$another,$root,$held]],'ordinary daily rotation');
echo "PASS calendar default, confirmation, exact bytes, unreachable limit, child first, manual ancestry, hold, last point\n";
