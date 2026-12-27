<?php
declare(strict_types=1);
// Bounded storage benchmark, not an end-to-end database restoration.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--write-100GB' || PHP_INT_SIZE !== 8) exit(2);
function demand140(bool $ok):void {
    if (!$ok) throw new RuntimeException('fixture');
}
umask(0077);
$base = realpath(__DIR__.'/screens').DIRECTORY_SEPARATOR.'big140-'.bin2hex(random_bytes(12));
demand140(disk_free_space(dirname($base)) > 165000000000 && mkdir($base,0700));
try {
    $block = random_bytes(5000000);
    $readBytes = $writtenBytes = 0;
    $started = microtime(true);
    foreach ([50,100] as $gb) {
        $start = microtime(true);
        $file = "$base/$gb.bin";
        if ($gb===50 && ($argv[2]??'')==='--reuse-first') {
            $file = getcwd().DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'screens'.DIRECTORY_SEPARATOR.'first140.bin';
            demand140(realpath($file)===$file && !is_link($file) && filesize($file)===50000000000);
            $block=file_get_contents($file,false,null,0,5000000);
            demand140(strlen($block)===5000000);
        } else {
            $fp = fopen($file,'xb');
            try {
                for ($i=0;$i<10000;++$i) {
                    if ($i%100===0) demand140(disk_free_space($base)>115000000000-$i*5000000);
                    $block = substr_replace($block,pack('NN',$gb,$i),0,8);
                    demand140(fwrite($fp,$block) === 5000000);
                    $writtenBytes+=5000000;
                    if ($i%4===3) usleep(30000);
                    if ($i%1000===999) printf("Written %.0f GB\n",$writtenBytes/1e9);
                }
                demand140(fsync($fp));
            } finally { fclose($fp); }
        }
        $seed = microtime(true);
        printf("Point %d GB, new write %.1fs, free %.1f GB\n",$gb,$seed-$start,disk_free_space($base)/1e9);
        $fp=fopen($file,'rb');
        $hash=hash_init('sha256');
        try {
            for ($i=0;$i<10000;++$i) {
                $block=substr_replace($block,pack('NN',$gb,$i),0,8);
                $buf=fread($fp,5000000);
                demand140($buf===$block);
                hash_update($hash,$buf);
                $readBytes+=5000000;
                if ($i%4===3) usleep(30000);
                if ($i%1000===999) printf("Verified %.0f GB\n",$readBytes/1e9);
            }
            demand140(fread($fp,1)==='' && feof($fp));
        } finally {fclose($fp);}
        printf("PASS %d GB cumulative physical data, segment SHA256 %s checked %.1fs, elapsed %.1fs, peak %d, free %.1f GB\n",$gb,hash_final($hash),microtime(true)-$seed,microtime(true)-$started,memory_get_peak_usage(true),disk_free_space($base)/1e9);
    }
} finally {
    foreach (['50.bin','100.bin'] as $name) if (is_file("$base/$name")) demand140(unlink("$base/$name"));
    demand140(rmdir($base));
    echo "PASS fixture removed\n";
}
