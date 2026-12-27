<?php
declare(strict_types=1);
use OcnBackup\{Files,Runtime};
const WEB='/srv/initial/web';
const STORAGE='/srv/initial/storage';
const VAULT='/bulk/vault';
const TARGET='/bulk/target';
if (PHP_SAPI!=='cli' || __FILE__!=='/tests/loadrc140.php' || getenv('RESCUE_CASE')!=='stock'
    || getenv('OCN_BACKUP_DIR')!==VAULT || getenv('OCN_STORAGE')!==STORAGE
    || getenv('OCN_RESTORE_DIR')!==TARGET || getenv('OCN_DB_HOST')!=='db') exit(2);
require '/opt/backup/system/library/runtime.php';
function demandLoad(bool $ok,string $msg):void {
    if (!$ok) throw new RuntimeException($msg);
}
function reportLoad(string $msg):void {
    global $start,$previous,$bulk;
    $now=microtime(true);
    $free=disk_free_space(VAULT);
    printf("%.2fs (+%.2fs) peak %.1f MiB free %.2f GB %s\n",$now-$start,$now-$previous,memory_get_peak_usage(true)/1048576,$free/1e9,$msg);
    $previous=$now;
    demandLoad($free>($bulk?40000000000:8000000000),'disk reserve');
}
umask(0077);
$start=$previous=microtime(true);
$mode=getenv('RC140_MODE');
$bulk=$mode==='bulk';
demandLoad(($bulk || $mode==='gallery') && PHP_INT_SIZE===8 && disk_free_space(VAULT)>($bulk?260000000000:10000000000),'space');
$writer=Runtime::open(WEB,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
$probe=Runtime::open(WEB,'db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe','oc_');
$db=new mysqli('db','root',getenv('OCN_DB_PASSWORD'),'opencart');
$version=json_decode(file_get_contents('/opt/backup/install.json'),true)['version'];
reportLoad("OpenCart 4.1.0.4 / PHP ".PHP_VERSION." / SQL {$db->server_info} / Backup $version");
if (!$bulk) { require __DIR__.'/loadrc140gallery.php'; exit; }
$noop=static function(string $id):void {};
$old=$writer->scheduled('database',$noop,1700000000);
$latest=$writer->scheduled('database',$noop,1700090000);
reportLoad('Two database retention points');
$big=STORAGE.'/upload/volume.bin';
$size=100000000000;
$file=fopen($big,'xb');
for ($i=0;$i<1000;++$i) {
    demandLoad(fseek($file,$i*100000000)===0 && fwrite($file,hash('sha256',"marker$i",true))===32,'marker');
}
demandLoad(fseek($file,$size-4)===0 && fwrite($file,'END!')===4 && fsync($file),'end marker');
fclose($file);
demandLoad(filesize($big)===$size && stat($big)['blocks']*512<8000000,'sparse source');
$plan=$writer->preview('full');
demandLoad($plan['runnable'] && $plan['files']['bytes']>=$size && $plan['files']['bytes']<$size+200000000,'preview');
reportLoad("Preview {$plan['files']['count']} files {$plan['files']['bytes']} bytes, sparse source $size logical, ".(stat($big)['blocks']*512)." allocated");
$base=$writer->scheduled('full',$noop,1700180000);
$parent=$base['id'];
$object=VAULT."/$parent/files/".hash('sha256','storage/upload/volume.bin');
demandLoad($base['consistency']==='frozen' && filesize($object)===$size && stat($object)['blocks']*512>=$size,'full copy');
reportLoad("Full $size bytes, backing blocks ".(stat($object)['blocks']*512));
$path=STORAGE.'/upload/audit.txt';
$mtime=filemtime($path);
demandLoad(file_put_contents($path,'order-402')===9 && touch($path,$mtime),'changed');
$db->query("UPDATE oc_order SET comment='after-full' WHERE order_id=401");
demandLoad($db->affected_rows===1,'source row');
$job=$writer->start('full',[],['parent'=>$parent]);
do {$job=$writer->step($job['id'],$job['cursor']);} while ($job['state']==='verifying');
demandLoad($job['state']==='done' && $job['consistency']==='frozen','incremental');
$id=$job['id'];
$meta=json_decode(file_get_contents(VAULT."/$id/manifest.json"),true,512,JSON_THROW_ON_ERROR);
demandLoad($meta['files']['stored_bytes']===9 && $meta['files']['parent']===$parent,'deduplication');
$inherited=0;
foreach (Files::entries(VAULT."/$id",$meta['files']) as $name=>$entry) {
    if ($entry['source']===$parent) ++$inherited;
    if ($name==='storage/upload/volume.bin') $expected=$entry['sha256'];
}
demandLoad(isset($expected) && $inherited+1===$plan['files']['count'],'inherited');
reportLoad("Incremental $inherited inherited, stored 9 bytes, file SHA256 $expected");
demandLoad(disk_free_space(TARGET)>$size+50000000000,'target space');
$out=$probe->restore($id,$job['sha256'],'opencart');
$restored=TARGET.'/storage/upload/volume.bin';
demandLoad(count($out['tables'])>150 && $out['files']===$plan['files']['count'] && filesize($restored)===$size && stat($restored)['blocks']*512>=$size,'restore');
reportLoad('Restored '.count($out['tables']).' tables and '.$out['files'].' files, backing blocks '.(stat($restored)['blocks']*512));
foreach ($out['tables'] as $table=>$entry) {
    demandLoad(preg_match('/^oc_[a-zA-Z0-9_]+$/D',$table)===1 && (int)$db->query("SELECT COUNT(*) FROM probe.`$table`")->fetch_row()[0]===$entry['rows'],'row count');
}
foreach (['opencart','probe'] as $schema) {
    demandLoad($db->query("SELECT comment FROM $schema.oc_order WHERE order_id=401")->fetch_row()[0]==='after-full','order');
}
demandLoad(file_get_contents(TARGET.'/storage/upload/audit.txt')==='order-402' && hash_file('sha256',$restored)===$expected,'restored digest');
$fh=fopen($restored,'rb');
for ($i=0;$i<1000;++$i) {
    demandLoad(fseek($fh,$i*100000000)===0 && fread($fh,32)===hash('sha256',"marker$i",true),'marker check');
}
demandLoad(fseek($fh,$size-4)===0 && fread($fh,4)==='END!','last byte');
fclose($fh);
reportLoad('PASS original and restored order, all table row counts, hashes, offsets, last marker');
$result=$writer->rotate($writer->automatic('database'),1,0);
demandLoad($result['removed']===[$old['id']] && $result['kept']===[$latest['id']] && !file_exists(VAULT."/{$old['id']}")
    && is_file($object) && is_dir(VAULT."/$id") && is_dir(VAULT."/{$latest['id']}"),'retention');
reportLoad("PASS 100 GB real cycle, automatic rotation 1 obsolete database point removed, newer point + full and incremental intact");
