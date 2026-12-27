<?php
declare(strict_types=1);
use OcnBackup\Files;
function require140(bool $ok):void {
    if (!$ok) throw new RuntimeException('measurement');
}
if (PHP_SAPI!=='cli' || __FILE__!=='/compare140.php' || !is_dir('/bench')) exit(2);
umask(0077);
$web='/bench/web';
if (isset($argv[1])) {
    $source=$argv[1];
    require140(in_array($source,['base','new'],true));
    require "/$source/files.php";
    $vault="/bench/$source";
    $id=str_repeat('a',32);
    require140(mkdir("$vault/.$id",0700,true));
    $files=new Files($web,'/bench/storage',"$web/admin",$vault);
    $meta=$files->capture($id,['core','images']);
    require140($meta['count']===19903);
    echo "ready\n";
    while (($line=fgets(STDIN))!==false) {
        $start=hrtime(true);
        $files->unchanged($id,$meta,true,trim($line)==='strict');
        echo (hrtime(true)-$start)."\n";
    }
    exit;
}
require140(mkdir('/bench/storage',0700) && mkdir("$web/admin",0700,true));
for ($i=0;$i<19903;++$i) {
    $group=$i<16000?'image/catalog':'system/library';
    $dir="$web/$group/".intdiv($i,500);
    if (!is_dir($dir)) require140(mkdir($dir,0700,true));
    require140(file_put_contents("$dir/$i.bin",str_repeat(hash('sha256',(string)$i,true),64))===2048);
}
foreach (['base','new'] as $source) {
    $jobs[$source]=proc_open([PHP_BINARY,'-d','memory_limit=128M','-d','realpath_cache_size=0',__FILE__,$source],[['pipe','r'],['pipe','w']],$io);
    require140(is_resource($jobs[$source]) && fgets($io[1])==="ready\n");
    $channels[$source]=$io;
}
foreach (range(0,6) as $pass) {
    $order=['base','new','nonfrozen'];
    if ($pass%2) $order=array_reverse($order);
    foreach ($order as $variant) {
        [$in,$out]=$channels[$variant==='base'?'base':'new'];
        fwrite($in,$variant==='nonfrozen'?"normal\n":"strict\n");
        $ns=(int)fgets($out);
        require140($ns>0);
        if ($pass) $samples[$variant][]=$ns/1e6;
    }
}
foreach ($jobs as $source=>$job) {
    fclose($channels[$source][0]);
    fclose($channels[$source][1]);
    require140(proc_close($job)===0);
}
foreach ($samples as $variant=>$values) {
    echo "$variant ".json_encode($values)." ms ";
    sort($values);
    printf("median %.3f ms\n",($values[2]+$values[3])/2);
}
echo "PASS identical files, warm-up excluded, alternating 6 samples\n";
