<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('OCN_LARGE_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/srv/large-vault') exit(2);
$dir = '/srv/initial/web/image/catalog/load';
$start = microtime(true);
if ($argv[1] === 'extend') {
    $version = json_decode(file_get_contents('/tmp/candidate/install.json'), true, 32, JSON_THROW_ON_ERROR)['version'];
    echo "Candidate $version\n";
    $png = static fn($type,$body) => pack('N',strlen($body)).$type.$body.pack('N',crc32($type.$body));
    $base = file_get_contents("$dir/0/0.png");
    $pixels = gzuncompress(substr($base,41,-16));
    if (strlen($base)!==3172 || strlen($pixels)!==3104) throw new RuntimeException('Unexpected PNG');
    for ($i=100000; $i<1000000; $i++) {
        if ($i%100000 === 0) {
            if (disk_free_space('/srv') < 13000000000) throw new RuntimeException('Need free space');
            printf("seed %d at %.1fs\n",$i,microtime(true)-$start);
        }
        $bucket = $dir.'/'.intdiv($i,500);
        if (!($i%500)) mkdir($bucket,0700);
        $bytes = substr($base,0,33).$png('IDAT',gzcompress(pack('N',$i).substr($pixels,4),0)).$png('IEND','');
        if (file_put_contents("$bucket/$i.png",$bytes)!==3172) throw new RuntimeException('Seed failed');
    }
    echo "PASS million seeded\n";
    exit;
}
if ($argv[1] !== 'audit') exit(2);
require '/tests/million_audit.php';
require '/tests/million_verify.php';
