<?php
if (PHP_SAPI!=='cli' || __FILE__!=='/test.php') exit(2);
echo PHP_VERSION,"\n";
foreach (['/dev/shm','/disk','/host'] as $path) {
    $buf=random_bytes(1000000);
    $dir="$path/test";
    if (!mkdir($dir,0700)) exit(1);
    $file="$dir/file";
    $n=$path==='/dev/shm'?40:160;
    $t=microtime(true);
    $f=fopen($file,'xb');
    for ($i=0;$i<$n;$i++) if (fwrite($f,$buf)!==1000000) exit(1);
    fsync($f);fclose($f);
    $written=microtime(true);
    $hash=hash_file('sha256',$file);
    $end=microtime(true);
    printf("%s free %.2f GB mode %o wrote %.1f MB/s sha256 %.1f MB/s nlink %d\n",$path,disk_free_space($dir)/1e9,fileperms($dir)&0777,$n/($written-$t),$n/($end-$written),stat($file)['nlink']);
    if (!unlink($file)||!rmdir($dir)) exit(1);
}
