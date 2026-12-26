<?php
declare(strict_types=1);

use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || getenv('OCN_LARGE_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/srv/large-vault') exit(2);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$password = getenv('OCN_DB_PASSWORD');
$db = new mysqli('db', 'root', $password, 'opencart');
$db->set_charset('utf8mb4');
$root = '/srv/initial/web';
$vault = '/srv/large-vault';
$start = microtime(true);
$mode = $argv[1];
if (in_array($mode, ['seed','gallery'], true)) {
    if (disk_free_space('/srv') < 5000000000) throw new RuntimeException('Need 5GB');
    $db->query("SET SESSION sql_mode=''");
    $db->query("CREATE TABLE seq (n int primary key)");
    $db->query("INSERT INTO seq VALUES (1)");
    for ($i=1; $i<100000; $i*=2) $db->query("INSERT INTO seq SELECT n+$i FROM seq WHERE n+$i<=100000");
    $db->query("INSERT INTO oc_product (product_id,model,price,quantity,status,date_added,date_modified)
        SELECT 100000+n, CONCAT('Demo-',n),n/100,10,1,NOW(),NOW() FROM seq");
    $db->query("INSERT INTO oc_product_description (product_id,language_id,name,description)
        SELECT 100000+n,1,CONCAT('Товар ',n),REPEAT(CONCAT('Demo ',n,' '),48) FROM seq");
    $db->query("INSERT INTO oc_order (order_id,order_status_id,store_name,currency_code,total,date_added,date_modified)
        SELECT 100000+n,1,'Demo','USD',n/100,NOW(),NOW() FROM seq WHERE n<=50000");
    $db->query('DROP TABLE seq');
    $data = random_bytes(32768);
    $images = "$root/image/catalog/load";
    mkdir($images,0700);
    $png = static fn($type,$body) => pack('N',strlen($body)).$type.$body.pack('N',crc32($type.$body));
    $header = "\x89PNG\r\n\x1a\n".$png('IHDR',pack('NNCCCCC',32,32,8,2,0,0,0));
    $pixels = '';
    for ($y=0; $y<32; $y++) $pixels .= "\0".random_bytes(96);
    $count = $mode==='gallery' ? 100000 : 20000;
    for ($i=0; $i<$count; $i++) {
        if (!($i%500)) mkdir("$images/".intdiv($i,500),0700);
        $prefix = "$images/".intdiv($i,500)."/$i";
        if ($mode === 'gallery') {
            $bytes = $header.$png('IDAT',gzcompress(pack('N',$i).substr($pixels,4),0)).$png('IEND','');
            if (file_put_contents("$prefix.png",$bytes)!==strlen($bytes)) throw new RuntimeException();
        } elseif (file_put_contents("$prefix.jpg", pack('N',$i).$data) !== 32772) throw new RuntimeException();
    }
    echo PHP_VERSION,' ', $db->server_info, ' seed OK', PHP_EOL;
    exit;
}
$module = in_array($mode,['alpha8','beta1'],true) ? "/opt/$mode" : '/opt/backup';
require "$module/system/library/runtime.php";
if ($mode !== 'restore') {
    $engine = Runtime::open($root,'db',3306,'root',$password,'opencart','oc_');
    $job = $engine->start('full', [], ['gzip'=>$mode !== 'alpha8']);
    do {
        $job = $engine->step($job['id'],$job['cursor']);
        if ($job['cursor']===1) printf("capture %.2fs\n",microtime(true)-$start);
    } while ($job['state']==='verifying');
    if ($job['state']!=='done') throw new RuntimeException('Incomplete snapshot');
    file_put_contents('/handoff/meta',json_encode([$job['id'],$job['sha256']]));
    echo 'bytes ', $job['bytes'],' steps ', $job['cursor'],PHP_EOL;
} else {
    [$id,$hash]=json_decode(file_get_contents('/handoff/meta'),true);
    $engine = Runtime::open($root,'db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe','oc_');
    $out = $engine->restore($id,$hash);
    foreach (['product'=>100000,'product_description'=>100000,'order'=>50000] as $name=>$count) {
        $column = $name==='order'?'order_id':'product_id';
        if ((int)$db->query("SELECT COUNT(*) FROM probe.oc_$name WHERE $column>100000")->fetch_row()[0]!==$count) throw new RuntimeException('Mismatch');
    }
    echo 'tables ',count($out['tables']),' files ',$out['files'],PHP_EOL;
}
printf("%s %.2fs peak %.1f MiB\n",$mode,microtime(true)-$start,memory_get_peak_usage(true)/1048576);
