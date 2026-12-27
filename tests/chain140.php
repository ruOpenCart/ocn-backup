<?php
declare(strict_types=1);
use OcnBackup\Runtime;
require '/opt/backup/system/library/runtime.php';
function checkChain140(bool $ok):void {
    if (!$ok) throw new RuntimeException('chain test');
}
$vault=getenv('OCN_BACKUP_DIR');
if (PHP_SAPI!=='cli' || getenv('OCN_LARGE_TEST')!=='isolated' || $vault!=='/srv/large-vault') exit(2);
$root='/srv/initial/web';
$engine=Runtime::open($root,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
$publish=static function(string $parent='') use ($engine): string {
    $job=$engine->start('custom',['oc_product'],['groups'=>['documents'],'parent'=>$parent]);
    do {$job=$engine->step($job['id'],$job['cursor']);} while ($job['state']==='verifying');
    checkChain140($job['state']==='done');
    return $job['id'];
};
$uploads=getenv('OCN_STORAGE').'/upload';
if (!is_dir($uploads)) checkChain140(mkdir($uploads,0700));
$path="$uploads/changed.bin";
file_put_contents($path,'start');
file_put_contents("$uploads/removed.bin",'old');
$first=$publish();
$mtime=filemtime($path);
file_put_contents($path,'other');
touch($path,$mtime);
unlink("$uploads/removed.bin");
file_put_contents("$uploads/added.bin",'new');
$second=$publish($first);
$third=$publish($second);
$files=static fn($id)=>json_decode(file_get_contents("$vault/$id/manifest.json"),true)['files'];
checkChain140($files($second)['stored_bytes']===8 && $files($second)['deleted']===1 && $files($third)['stored_bytes']===0);
$chain=$engine->chain($third);
checkChain140($chain['chain']===[$third,$second,$first] && $chain['status']==='ok' && !$chain['affected']);
try {
    $engine->delete($first);
    throw new LogicException('removed parent');
} catch (RuntimeException $error) {}
checkChain140(rename("$vault/$first","$vault/hidden"));
$missing=$engine->chain($third);
checkChain140($missing['status']==='missing' && $missing['failed_id']===$first && count($missing['affected'])===3);
checkChain140(rename("$vault/hidden","$vault/$first"));
$sql="$vault/$first/data.sql";
checkChain140(chmod($sql,0000));
try {
    $denied=$engine->chain($third);
    checkChain140($denied['status']==='unavailable' && $denied['failed_id']===$first);
} finally {
    checkChain140(chmod($sql,0600));
}
$file="$vault/$second/files/".hash('sha256','storage/upload/changed.bin');
checkChain140(file_get_contents($file)==='other');
file_put_contents($file,'WRONG');
$broken=$engine->chain($third);
checkChain140($broken['status']==='damaged' && $broken['failed_id']===$second && $broken['affected']===[$second,$third]);
file_put_contents($file,'other');
checkChain140($engine->chain($third)['status']==='ok');
checkChain140(unlink($path) && unlink("$uploads/added.bin"));
echo "PASS three non-image points, retained parent, equal size + mtime, deleted, added, missing, denied, damaged, dependents, repaired\n";
