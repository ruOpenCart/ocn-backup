<?php
declare(strict_types=1);
use OcnBackup\Runtime;
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!getenv('ACCEPT_CASE'))exit(2);
$root='/var/www/html';
$dir=$root.'/image/catalog/demo';
$one=$dir.'/htc_touch_hd_1.jpg';
$two=$dir.'/htc_touch_hd_2.jpg';
$three=$dir.'/htc_touch_hd_3.jpg';
require "$root/extension/ocn_backup/system/library/runtime.php";
$engine=Runtime::open($root,'db',3306,'root',getenv('TEST_PASSWORD'),'opencart','oc_');
function check(bool $ok,string $why): void {if (!$ok) throw new RuntimeException($why);}
function refused(callable $try): void {
    try { $try(); } catch (Throwable $e) {return;}
    throw new RuntimeException('Expected refusal');
}
if ($argv[1]==='setup') {
    $point=$engine->status()['copies'][0];
    $plan=['id'=>$point['id'],'digest'=>$point['sha256'],'key'=>hash('sha256','web/image/catalog/demo/htc_touch_hd_1.jpg')];
    $preview=fn()=>$engine->fileRestore($plan,'file_plan',false);
    check($preview()['state']==='same','equal');
    unlink($one);
    symlink($three,$one);
    refused($preview);
    unlink($one);
    link($three,$one);
    refused($preview);
    unlink($one);
    copy($three,$one);
    unlink($two);
    check($preview()['state']==='changed','replace');
    $blob='/var/www/vault/'.$point['id'].'/files/'.hash('sha256','storage/upload/audit.txt');
    check(is_file($blob),'fixture');
    $saved=file_get_contents($blob);
    try {
        file_put_contents($blob,str_repeat('x',strlen($saved)));
        refused($preview);
    } finally {file_put_contents($blob,$saved);}
    check($preview()['state']==='changed','source');
    echo "PASS unchanged, symlink, hardlink, corrupted file, verified source\n";
} elseif ($argv[1]==='verify') {
    check(hash_file('sha256',$one)===hash_file('sha256',$three) && !file_exists($two),'undo');
    check(!glob($dir.'/.ocn-*.tmp'),'staging');
    $points=$engine->status()['copies'];
    $point=end($points);
    $job=$engine->status()['job'];
    $plan=['id'=>$point['id'],'digest'=>$point['sha256'],'key'=>hash('sha256','web/image/catalog/demo/htc_touch_hd_1.jpg')];
    $plan+=$engine->fileRestore($plan,'file_plan',false);
    $plan['checkpoint']=['id'=>$job['id'],'digest'=>$job['sha256']];
    $plan['until']=time()+300;
    $engine->fileRestore($plan,'file_check',false);
    file_put_contents($one,'later edit');
    refused(fn()=>$engine->fileRestore($plan,'file_apply',false));
    $plan['written']=$plan['before'];
    refused(fn()=>$engine->fileRestore($plan,'file_undo',false));
    check(file_get_contents($one)==='later edit','later edits');
    echo "PASS independent undo check, later edit refused, no staging files\n";
} else exit(2);
