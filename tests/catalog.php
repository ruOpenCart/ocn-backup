<?php
declare(strict_types=1);
use OcnBackup\SnapshotCatalog as Catalog;
require_once __DIR__ . '/../ocn_backup.ocmod/system/library/snapshot.php';
require_once __DIR__ . '/../ocn_backup.ocmod/system/library/control_file.php';
require_once __DIR__ . '/../ocn_backup.ocmod/system/library/catalog.php';

function expectCatalog(bool $pass): void {
    if (!$pass) throw new LogicException('Catalog assertion failed');
}
$release = json_decode(file_get_contents(__DIR__.'/../ocn_backup.ocmod/install.json'),true,32,JSON_THROW_ON_ERROR);
foreach ($release['ocn_schema']['from'] as $from) {
    expectCatalog(\OcnBackup\Snapshot::compatible($from,$release['version']));
}
expectCatalog(!\OcnBackup\Snapshot::compatible('1.2.0-beta.1','1.2.0-alpha.1'));
expectCatalog(\OcnBackup\Snapshot::compatible('1.2.0-beta.1','1.2.0-rc.1'));
expectCatalog(!\OcnBackup\Snapshot::compatible('1.2.0-rc.2','1.2.0-rc.1'));
expectCatalog(!\OcnBackup\Snapshot::compatible('1.2.0-beta.2','1.2.0-beta.1'));
echo "PASS declared reader versions and downgrade rejection\n";
$at = strtotime('2024-02-29 12:00:00 UTC');
$sample = static fn(int $day, int $size)=>['at'=>$at+$day*86400,'bytes'=>$size];
$history = [$sample(-50,100), $sample(-2,500), $sample(-1,900), $sample(0,1400)];
$report = Catalog::report($history, $at, 700, 1001, 2000);
expectCatalog(count($report['samples']) === 3 && $report['days'] === 11.0 && $report['rate'] === 100.0);
foreach ([0,400,500] as $size) expectCatalog(Catalog::report($history,$at,$size,500,2000)['days'] === null);
expectCatalog(Catalog::report([],$at,999,200,2000)['rate'] === null);
echo "PASS leap day, rotation, net growth and insufficient history\n";

$a = ['oc_t'=>['ddl'=>'1','data'=>'a','count'=>2,'ordered'=>true]];
$b = ['oc_t'=>['ddl'=>'2','data'=>'b','count'=>2,'ordered'=>true]];
$kinds = static fn(array $x,array $y,bool $full=true)=>Catalog::compare($x,$y,$full,$full)['changes'][0]['kinds'] ?? [];
expectCatalog($kinds($a,$a)===[] && $kinds($a,$b)===['schema','data']);
expectCatalog($kinds($a,[])===['removed'] && $kinds([],$a)===['added'] && $kinds([],$a,false)===['unknown']);
$b['oc_t']['ordered']=false;
expectCatalog($kinds($a,$b)===['schema','unordered']);
$b['oc_t']['data']=$b['oc_t']['ddl']=null;
expectCatalog($kinds($a,$b)===['no_schema','no_data']);
echo "PASS table scope, schema, data with identical counts and unordered rows\n";

$dir = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'bkcompare-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
try {
    $ddl="CREATE TABLE `oc_t` (v BLOB);\n";
    $sql=$ddl."INSERT INTO `oc_t` VALUES (NULL);\nINSERT INTO `oc_t` VALUES (X'".str_repeat('FF',150000)."');\n";
    $meta=['prefix'=>'oc_','tables'=>['oc_t'=>['rows'=>2,'ddl_bytes'=>strlen($ddl)]],
        'bytes'=>strlen($sql),'sql_sha256'=>hash('sha256',$sql)];
    file_put_contents("$dir/data.sql",$sql);
    $rows=Catalog::inspect($dir,$meta,'oc_');
    expectCatalog($rows['oc_t']['count']===2 && !$rows['oc_t']['ordered']);
    foreach (['foreign','corrupt','truncated'] as $case) {
        if ($case==='corrupt') file_put_contents("$dir/data.sql",str_replace('FF','AB',$sql));
        if ($case==='truncated') file_put_contents("$dir/data.sql",substr($sql,0,-1));
        try {
            Catalog::inspect($dir,$meta,$case==='foreign'?'other_':'oc_');
            throw new LogicException('Accepted '.$case);
        } catch (RuntimeException $expected) {}
    }
    echo "PASS bounded BLOB reader, NULL, foreign prefix, corruption, truncation\n";
} finally {
    if (is_file("$dir/data.sql")) unlink("$dir/data.sql");
    // Windows may defer removal of a recently closed file.
    for ($retry=0; $retry<10; ++$retry) {
        if (@rmdir($dir)) break;
        usleep(50000);
    }
    if ($retry===10) throw new RuntimeException('Catalog fixture cleanup failed');
}
