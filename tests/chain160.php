<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Files,Schedule};
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!getenv('ACCEPT_CASE'))exit(2);
$root='/var/www/html';
$storage="$root/system/storage";
$vault=getenv('OCN_BACKUP_DIR');
require "$root/extension/ocn_backup/system/library/schedule.php";
$engine=Runtime::open($root,'db',3306,'root',getenv('TEST_PASSWORD'),'opencart','oc_');
$service=new Files($root,$storage,"$root/admin",$vault);
function ensure160(bool $ok,string $why): void {if (!$ok)throw new RuntimeException($why);}
function deny160(callable $test): void {
    try {$test();} catch (RuntimeException $e) {return;}
    throw new LogicException('unexpected success');
}
$dirs=['core'=>"$root/system/qa",'extensions'=>"$root/extension/qa",
    'themes'=>"$root/catalog/view/qa",'languages'=>"$root/catalog/language/qa",
    'configs'=>"$root/qa",'images'=>"$root/image/catalog/qa",
    'documents'=>"$storage/upload/qa",'logs'=>"$storage/logs/qa"];
$paths=[];
foreach ($dirs as $group=>$dir) {
    $paths[$group]=[];
    for ($i=0;$i<3;$i++) {
        $d="$dir/$i";
        ensure160(mkdir($d,0700,true),'mkdir');
        $path=$d.($group==='configs'?'/config.php':'/test.bin');
        file_put_contents($path,"original");
        $paths[$group][]=$path;
    }
}
$meta=fn($id)=>json_decode(file_get_contents("$vault/$id/manifest.json"),true,512,JSON_THROW_ON_ERROR);
$make=function($parent='',$groups=null)use($engine,$dirs) {
    $job=$engine->start('custom',['oc_product'],['groups'=>$groups??array_keys($dirs),'parent'=>$parent]);
    while (!in_array($job['state'],['done','failed'],true))$job=$engine->step($job['id'],$job['cursor']);
    ensure160($job['state']==='done','publish');
    return $job['id'];
};
$base=$make();
foreach ($paths as $group=>[$file,$unchanged,$obsolete]) {
    $stamp=filemtime($file);
    file_put_contents($file,'modified');
    touch($file,$stamp);
    unlink($obsolete);
    $dir=$dirs[$group].'/3';
    mkdir($dir);
    file_put_contents($dir.'/'.basename($file),'added');
}
$delta=$make($base);
$leaf=$make($delta);
$result=$engine->chain($delta);
ensure160($result['status']==='ok' && count($result['groups'])===8,'groups');
foreach ($result['groups'] as $group=>$row) {
    ensure160($row['stored']===13 && $row['removed']===1 && $row['inherited']>=1,"delta $group ".json_encode($row));
}
ensure160($meta($leaf)['files']['stored_bytes']===0,'no changes');
foreach ([$base,$delta,$leaf] as $i=>$id) {
    $target='/tmp/chain-'.$i;
    mkdir($target,0700);
    $files=$meta($id)['files'];
    $service->restore($id,$files,$target);
    $count=0;
    foreach (Files::entries("$vault/$id",$files) as $name=>$entry) {
        ensure160(hash_file('sha256',"$target/$name")===$entry['sha256'],'restore');
        ++$count;
    }
    foreach ($dirs as $dir) {
        $d=$target.(str_starts_with($dir,$storage)?'/storage'.substr($dir,strlen($storage)):'/web'.substr($dir,strlen($root)));
        ensure160((bool)glob("$d/2/*")===($i===0) && (bool)glob("$d/3/*")===($i!==0),'removed');
    }
    echo "PASS restore $i files=$count bytes={$files['bytes']} stored={$files['stored_bytes']}\n";
}
$partial=$make($delta,['documents']);
ensure160(array_keys($engine->chain($partial)['groups'])===['documents'] && !$meta($partial)['files']['deleted'],'partial');
deny160(fn()=>$engine->delete($base));
rename("$vault/$base","$vault/hidden");
try {
    $error=$engine->chain($leaf);
    ensure160($error['status']==='missing' && count($error['affected'])===4,'missing');
} finally {rename("$vault/hidden","$vault/$base");}
foreach (['data.sql','files.ndjson','files/'.hash('sha256','web/system/qa/0/test.bin')] as $path) {
    $file="$vault/$base/$path";
    $old=file_get_contents($file);
    try {
        file_put_contents($file,chr(ord($old[0])^1).substr($old,1));
        $error=$engine->chain($leaf);
        ensure160($error['status']==='damaged' && $error['failed_id']===$base && count($error['affected'])===4,'corruption '.$path);
        deny160(fn()=>$engine->rotate([],1,0));
        deny160(fn()=>$make($leaf));
    } finally {file_put_contents($file,$old);}
}
ensure160($engine->chain($leaf)['status']==='ok','repair');
echo "PASS eight groups, same size/time, missing base, SQL, index and blob damage, branching and selected scope\n";
$schedule=new Schedule($engine);
$now=time();
$options=['profile'=>'full','time'=>'03:00','daily'=>'1','weekly'=>'0','chain_span'=>'3','enabled'=>'1','tested'=>'1'];
ensure160($schedule->status()['chain_span']===1,'default');
deny160(fn()=>$schedule->configure(['chain_span'=>'99']+$options,$now));
$state=$schedule->configure($options,$now);
for ($i=0;$i<4;$i++) {
    $state=$schedule->tick($state['next']);
    $points=$engine->automatic('full');
    ensure160(count($points)===1+$i%3,'cycle '.$i.' '.json_encode($state['alerts']));
    $latest=array_key_last($points);
    $report=$engine->chain($latest);
    ensure160($report['status']==='ok' && count($report['chain'])===count($points),'auto');
    if ($i===2) {
        $preserved=$engine->rotate($points,0,0,1);
        ensure160(!$preserved['removed'] && !$preserved['storage']['met'],'budget');
    }
}
ensure160($state['removed']===3,'prune entire expired chain');
echo "PASS scheduled 1-2-3-1, quota and three expired snapshots pruned together\n";
$branch=$make($latest,['documents']);
$engine->delete($branch,true);
$new=$engine->scheduled('full',static function(){},$state['next']);
$rotate=fn()=>$engine->rotate($engine->automatic('full'),1,0);
ensure160(!$rotate()['removed'],'trash protection');
$digest=hash_file('sha256',"$vault/.trash-$branch/manifest.json");
$engine->recycleAction($branch,$digest,false);
ensure160(!$rotate()['removed'],'manual branch');
$engine->delete($branch);
ensure160($rotate()['removed']===[$latest],'released base');
ensure160($engine->chain($new['id'])['status']==='ok','latest');
echo "PASS manual child, trash, release and last valid point\n";
