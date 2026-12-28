<?php
declare(strict_types=1);

require '/package/system/library/transfer.php';
if (PHP_SAPI !== 'cli' || !getenv('SQL_PASS') || is_dir('/sys/class/net/eth0')
    || getenv('OCN_TRANSFER_DATABASE') !== 'trial') exit(2);
umask(0077);
mysqli_report(MYSQLI_REPORT_STRICT|MYSQLI_REPORT_ERROR);
$socket = '/var/run/mysqld/mysqld.sock';
$db = new mysqli('localhost','root',getenv('SQL_PASS'),'opencart',3306,$socket);
$db->set_charset('utf8mb4');
$pass = hash('sha256',getenv('SQL_PASS'));
putenv("OCN_TRANSFER_PASSWORD=$pass");

function check(bool $value,string $message): void {
    if (!$value) throw new LogicException($message);
}
function cli(string $action,array $request,string $error='',?callable $interrupt=null): array {
    $proc = proc_open([PHP_BINARY,'-d','mysqli.default_socket=/var/run/mysqld/mysqld.sock',
        '/package/system/backup.php','transfer',$action],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    fwrite($pipes[0],json_encode($request));
    fclose($pipes[0]);
    if ($interrupt) $interrupt();
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $rc = proc_close($proc);
    check(!str_contains($out.$err,getenv('OCN_TRANSFER_PASSWORD')),'secret');
    check($error ? $rc === 1 && str_contains($err,'"error":"'.$error.'"') : !$rc,
        "$action expected $error ".substr($err,-120));
    return $error ? [] : json_decode($out,true,8,JSON_THROW_ON_ERROR);
}
if ($argv[1] === 'interrupt') {
    foreach (['vault','target','web/admin','web/system/storage'] as $dir) mkdir("/tmp/$dir",0700,true);
    $db->query("CREATE DATABASE trial");
    $db->query("CREATE USER 'trial'@'localhost' IDENTIFIED BY '$pass'");
    $db->query("GRANT CREATE,SELECT,INSERT ON trial.* TO 'trial'@'localhost'");
    $db->query('CREATE TABLE oc_a (id INT PRIMARY KEY, v BLOB) ENGINE=InnoDB');
    $db->query("INSERT INTO oc_a VALUES(1,NULL),(2,X'00ff')");
    $db->query('CREATE TABLE oc_b (id INT PRIMARY KEY, v VARCHAR(20)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->query("INSERT INTO oc_b VALUES(1,'тест📦')");
    for ($i=1;$i<65536;$i*=2) $db->query("INSERT INTO oc_b SELECT id+$i,v FROM oc_b");
    $version = json_decode(file_get_contents('/package/install.json'),true)['version'];
    $snapshot = new OcnBackup\Snapshot($db,'/tmp/vault',$version);
    $id = bin2hex(random_bytes(16));
    $sha256 = $snapshot->stage(['id'=>$id,'prefix'=>'oc_','profile'=>'database','total'=>2,
        'engines'=>['oc_a'=>'InnoDB','oc_b'=>'InnoDB'],'consistency'=>'innodb-data-only'],static function(){});
    rename("/tmp/vault/.$id","/tmp/vault/$id");
    $request = compact('id','sha256') + ['mode'=>'select','tables'=>['oc_a','oc_b'],'resume'=>true];
    $plan = cli('plan',$request);
    check($plan['verified_tables'] === 0,'initial');
    $request += ['confirm'=>$plan['confirm'],'tested'=>true];
    file_put_contents('/tmp/request',json_encode($request));
    cli('apply',$request,'database',static function() use ($db) {
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        for ($i=0;$i<500;++$i) {
            if ($db->query("SHOW TABLES FROM trial LIKE 'oc_b'")->num_rows
                && $db->query('SELECT 1 FROM trial.oc_b LIMIT 1')->num_rows) {
                $db->query('SHUTDOWN');
                return;
            }
            usleep(10000);
        }
        throw new RuntimeException('no in-flight rows');
    });
    echo "Interrupted during INSERT\n";
} else {
    $request = json_decode(file_get_contents('/tmp/request'),true);
    check(!$db->query('SELECT 1 FROM trial.oc_b LIMIT 1')->num_rows,'rollback');
    check(cli('plan',$request)['verified_tables'] === 1,'resume');
    $db->query("UPDATE trial.oc_a SET v=X'ff00' WHERE id=2");
    cli('apply',$request,'integrity');
    $db->query("UPDATE trial.oc_a SET v=X'00ff' WHERE id=2");
    $db->query('CREATE TABLE trial.extra (id INT)');
    cli('apply',$request,'database_occupied');
    $db->query('DROP TABLE trial.extra');
    check(cli('apply',$request)['reused_tables'] === 1,'reuse');
    check((int)$db->query('SELECT COUNT(*) FROM trial.oc_b')->fetch_row()[0] === 65536,'count');
    cli('apply',$request,'database_occupied');
    echo "PASS rollback, digest, foreign table, resume, replay, 65538 rows\n";
}
