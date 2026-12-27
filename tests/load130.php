<?php
declare(strict_types=1);
use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || getenv('OCN_LARGE_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/srv/large-vault'
    || getenv('OCN_DB_HOST') !== 'db' || getenv('OCN_DB_DATABASE') !== 'opencart' || getenv('OCN_RESTORE_DATABASE') !== 'probe') exit(2);
require '/opt/backup/system/library/runtime.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$password = getenv('OCN_DB_PASSWORD');
$mode = $argv[1] ?? '';
umask(0077);
if ($mode === 'seed' || $mode === 'compare') {
    $db = new mysqli('db','root',$password,'opencart');
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION time_zone='+00:00'");
    if ($mode === 'seed') {
        $db->query('CREATE TABLE oc_load130 (id INT PRIMARY KEY, label VARCHAR(80), payload BLOB NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $db->query("INSERT INTO oc_load130 SELECT product_id,CONCAT('Пример 📦 ',product_id),
            IF(product_id%10=0,NULL,REPEAT(UNHEX(SHA2(product_id,256)),128)) FROM oc_product WHERE product_id BETWEEN 100001 AND 120000");
        echo "PASS 20000 supplemental rows with UTF-8, BLOB and NULL\n";
        exit;
    }
    $count = 0;
    foreach (['product'=>'product_id','product_description'=>'product_id,language_id','order'=>'order_id','load130'=>'id'] as $name=>$order) {
        $sets = [];
        foreach (['opencart','probe'] as $schema) {
            $hash = hash_init('sha256');
            $rows = 0;
            $result = $db->query("SELECT * FROM $schema.oc_$name ORDER BY $order",MYSQLI_USE_RESULT);
            while ($row = $result->fetch_row()) {
                hash_update($hash,serialize($row));
                $rows++;
            }
            $result->free();
            $sets[] = [$rows, hash_final($hash)];
        }
        if ($sets[0] !== $sets[1] || !$rows) throw new RuntimeException("DB mismatch: $name");
        $count += $rows;
    }
    if ($count < 270000 || (int)$db->query('SELECT COUNT(*) FROM probe.oc_load130 WHERE payload IS NULL')->fetch_row()[0] !== 2000) {
        throw new RuntimeException('Incomplete DB fixture');
    }
    echo "PASS $count complete rows compared across 4 tables, 2000 NULL values\n";
    exit;
}
if ($mode !== 'race' || !in_array($argv[2] ?? '', ['1','2','3','4'],true)) exit(2);
$engine = Runtime::open('/srv/initial/web','db',3306,'root',$password,'opencart','oc_');
touch('/handoff/ready'.$argv[2]);
$end = time()+60;
while (count(glob('/handoff/ready[1-4]')) !== 4) {
    if (time() >= $end) throw new RuntimeException('Start barrier timeout');
    usleep(2000);
}
$start = hrtime(true);
try {
    $job = $engine->start('full', [], ['gzip'=>true]);
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'busy') throw $e;
    touch('/handoff/busy'.$argv[2]);
    exit;
}
do {
    $job = $engine->step($job['id'],$job['cursor']);
    if ($job['cursor']===1) printf("Capture %.2fs\n",(hrtime(true)-$start)/1e9);
} while ($job['state']==='verifying');
if ($job['state']!=='done' || count(glob('/handoff/busy[1-4]')) !== 3) throw new RuntimeException('Concurrent starts');
$points = glob('/srv/large-vault/*/manifest.json');
if (count($points)!==1 || dirname($points[0])!=='/srv/large-vault/'.$job['id']) throw new RuntimeException('Point count');
$manifest = json_decode(file_get_contents($points[0]),true,512,JSON_THROW_ON_ERROR);
$rows = array_sum(array_column($manifest['tables'],'rows'));
if ($rows < 270000 || $manifest['bytes'] <= 128*1048576 || $manifest['files']['count']<100000) throw new RuntimeException('Insufficient load');
file_put_contents('/handoff/meta',json_encode([$job['id'],$job['sha256']],JSON_THROW_ON_ERROR));
printf("PASS %s; 4 concurrent requests, 1 point, 3 busy; %d rows; SQL %d bytes (%d gzip); %d files %d bytes; %d steps; %.2fs; PHP peak %.1f MiB\n",
    $manifest['package'],$rows,$manifest['bytes'],filesize(dirname($points[0]).'/data.sql.gz'),$manifest['files']['count'],
    $manifest['files']['bytes'],$job['cursor'],(hrtime(true)-$start)/1e9,memory_get_peak_usage(true)/1048576);
