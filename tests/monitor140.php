<?php
declare(strict_types=1);
use OcnBackup\{Monitor, SnapshotCatalog};
if (PHP_SAPI !== 'cli') exit(1);
$lib=__FILE__==='/monitor140.php' ? '/package/system/library' : __DIR__.'/../ocn_backup.ocmod/system/library';
require $lib.'/monitor.php';
require $lib.'/catalog.php';
function check140(bool $ok): void {
    if (!$ok) throw new RuntimeException('check failed');
}
$t = time();
$sample = [['at'=>$t-2*86400,'bytes'=>1000]];
check140(SnapshotCatalog::report([], $t, 0, 0, 10)['rate'] === null);
check140(SnapshotCatalog::report($sample, $t, 900, 100, 8000)['days'] === null);
check140(SnapshotCatalog::report($sample, $t, 2000, 0, 8000)['days'] == 0);
check140(SnapshotCatalog::report($sample, $t, 2000, 1001, 8000)['days'] == 3);
check140(is_finite(SnapshotCatalog::report($sample, $t, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX)['rate']));
echo "PASS forecast, no samples, shrinking, full, rounding, overflow\n";
if (DIRECTORY_SEPARATOR!=='/') exit;
umask(0077);
$vault = sys_get_temp_dir().'/m140'.bin2hex(random_bytes(8));
mkdir($vault);
mkdir($vault.'/monitor');
putenv("OCN_BACKUP_DIR=$vault");
putenv('OCN_WEBROOT='.(__FILE__==='/monitor140.php' ? '/var/www/html' : __DIR__));
try {
    $point=['profile'=>'full','consistency'=>'frozen','sha256'=>str_repeat('a',64),'completed'=>gmdate('c',$t-100)];
    $overview=['usage'=>['free'=>10000],'copies'=>[$point],'secret'=>'private'];
    check140(Monitor::report($overview)['startup']==='unknown');
    file_put_contents("$vault/.startup.json", json_encode(['sha256'=>$point['sha256'],'at'=>$t,'state'=>'passed']));
    $report = Monitor::report($overview);
    check140($report['startup']==='passed' && !str_contains(json_encode($report),'private'));
    $old=$overview;
    $old['copies'][0]['completed']=gmdate('c',$t+10);
    check140(Monitor::report($old)['startup']==='unknown');
    $overview['copies'][0]['sha256']=str_repeat('b',64);
    check140(Monitor::report($overview)['startup']==='unknown');
    file_put_contents("$vault/monitor/test.json",json_encode($report+['key'=>'private']));
    file_put_contents("$vault/monitor/old.json",json_encode(array_replace($report,['at'=>$t-90000,'backup'=>$t-91000,'tested'=>$t-90100])));
    file_put_contents("$vault/monitor/bad.json",str_repeat('a',2000));
    symlink("$vault/monitor/test.json","$vault/monitor/link.json");
    $list=Monitor::fleet();
    $states=array_column($list,'state','name');
    check140(count($states)===4 && $states['test']==='passed' && $states['old']==='stale'
        && $states['bad']==='invalid' && $states['link']==='invalid' && !str_contains(json_encode($list),'private'));
    echo "PASS monitor, digest binding, filtering, stale, oversized, symlink\n";
} finally {
    foreach (glob("$vault/monitor/*.json") as $f) unlink($f);
    if (file_exists("$vault/.startup.json")) unlink("$vault/.startup.json");
    rmdir("$vault/monitor");
    rmdir($vault);
}
