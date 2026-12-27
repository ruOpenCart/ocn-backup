<?php
declare(strict_types=1);

use OcnBackup\Runtime;
if (PHP_SAPI !== 'cli' || getenv('OCN_DRILL_TEST') !== 'disposable' || getcwd() !== '/var/www/html'
    || !is_file('/preview.zip') || is_dir('/sys/class/net/eth0') || getenv('OCN_BACKUP_DIR') !== '/tmp/transfer-vault') exit(2);
umask(0077);
require '/package/system/guard.php';
require '/package/system/library/runtime.php';

function check130(bool $ok, string $reason): void {
    if (!$ok) throw new LogicException($reason);
}
function cli130(array $args, array $input = [], bool $ok = true, string $tool = '/package', string $reason = ''): array {
    $process = proc_open([PHP_BINARY,$tool.'/system/backup.php',...$args], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    fwrite($pipes[0],json_encode($input,JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    foreach (['TEST_PASSWORD','OCN_TRANSFER_PASSWORD','OCN_CLONE_PASSWORD'] as $key) {
        if (getenv($key)) check130(!str_contains($out.$error,getenv($key)),'secret');
    }
    if ($ok && $exit) throw new LogicException('Unexpected fail '.implode(' ', $args).' '.$error);
    if (!$ok) {
        check130($exit !== 0,'Unexpected success '.$args[1]);
        if ($reason) check130(str_contains($error, '"'.$reason.'"'), 'Wrong rejection '.$reason.' '.$error);
        return [];
    }
    return json_decode($out,true,32,JSON_THROW_ON_ERROR);
}
function point130(): array {
    global $engine;
    $job = $engine->start('full');
    while (!in_array($job['state'],['done','failed'],true)) $job = $engine->step($job['id'],$job['cursor']);
    check130($job['state']==='done','snapshot');
    return ['id'=>$job['id'],'sha256'=>$job['sha256']];
}

$kit = '/tmp/offline';
mkdir($kit,0700);
putenv("OCN_RESCUE_DIR=$kit");
putenv('OCN_RESCUE_ZIP=/preview.zip');
$sha = hash_file('sha256','/preview.zip');
cli130(['transfer','pack',$sha],[],false);
cli130(['transfer','pack',str_repeat('0',64),'--tested'],[],false);
$report = cli130(['transfer','pack',$sha,'--tested']);
check130($report['state']==='verified' && $report['files'] > 20,'pack');
$check = ['transfer','check-kit',$report['manifest_sha256']];
check130(cli130($check) === $report,'kit');
cli130(['transfer','pack',$sha,'--tested'],[],false);
file_put_contents("$kit/extra.txt",'added');
cli130($check,[],false);
unlink("$kit/extra.txt");
$data = file_get_contents("$kit/system/backup.php");
file_put_contents("$kit/system/backup.php",'broken');
cli130($check,[],false);
file_put_contents("$kit/system/backup.php",$data);
symlink('/preview.zip',"$kit/unexpected");
cli130($check,[],false);
unlink("$kit/unexpected");
check130(cli130($check) === $report,'kit');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($kit,FilesystemIterator::SKIP_DOTS)) as $file) {
    check130(!str_contains(file_get_contents((string)$file),getenv('TEST_PASSWORD'))
        && !preg_match('~/(?:config\.php|[^/]*\.(?:key|env|log|sql|pem|zip))$~iD',(string)$file), 'kit secrets');
}
echo "PASS release ZIP $sha, autonomous CLI kit, bad hash, missing consent, extra file, corruption, symlink\n";
$password = getenv('TEST_PASSWORD');
$db = new mysqli('localhost','root',$password,'opencart');
$engine = Runtime::open(getcwd(),'localhost',3306,'root',$password,'opencart','oc_');
$entry = file_get_contents('index.php');
file_put_contents('index.php','<?php exit(1);');
$broken = point130();
file_put_contents('index.php',$entry);
$seed = point130();
putenv('OCN_CLONE_SEED_ID='.$seed['id']);
putenv('OCN_CLONE_SEED_SHA256='.$seed['sha256']);
file_put_contents('index.php',"<?php file_put_contents('/tmp/source-ran','bad');exit;");
file_put_contents('system/storage/upload/private.txt','PRIVATE-CANARY');
$point = point130();
$input = $point + ['mode'=>'clone','url'=>'http://127.0.0.1:49172/'];
$account = bin2hex(random_bytes(18));
$db->query("CREATE DATABASE ocndrilluntouched");
$db->query("CREATE TABLE ocndrilluntouched.sentinel (id INT)");
$db->query("CREATE USER 'drilltest'@'localhost' IDENTIFIED BY '$account'");
$db->query("GRANT CREATE, DROP, SELECT, INSERT, UPDATE, DELETE, REFERENCES ON `ocndrill%`.* TO 'drilltest'@'localhost'");
putenv('OCN_TRANSFER_USER=drilltest');
putenv("OCN_TRANSFER_PASSWORD=$account");
putenv('OCN_CLONE_PASSWORD='.bin2hex(random_bytes(18)));
mkdir('/tmp/layout/admin',0700,true);
mkdir('/tmp/layout/system/storage',0700,true);
mkdir('/tmp/no-keys',0700);
putenv('OCN_VAULT_KEYS=/tmp/no-keys');
putenv('OCN_WEBROOT=/tmp/layout');
putenv('OCN_DB_HOST=localhost');
putenv('OCN_DB_USER=root');
putenv('OCN_DB_PASSWORD='.$password);
cli130(['vault','open',$point['id'],$point['sha256'],'--tested'],[],false,$kit,'key');
putenv('OCN_DB_PASSWORD');
putenv('OCN_DB_USER');
$run = ['transfer','drill','--tested'];
cli130(['transfer','drill'],$input,false,$kit);
putenv('OCN_TRANSFER_HOST=127.0.0.1');
cli130($run,$input,false,$kit,'isolation');
putenv('OCN_TRANSFER_HOST=localhost');
cli130($run,$input + ['other'=>true],false,$kit);
cli130($run,array_replace($input,$seed),false,$kit,'clone_schema');
file_put_contents('/tmp/release/keep','keep');
cli130($run,$input,false,$kit);
check130(file_get_contents('/tmp/release/keep')==='keep','unrelated file');
unlink('/tmp/release/keep');
putenv('OCN_CLONE_SEED_ID='.$broken['id']);
putenv('OCN_CLONE_SEED_SHA256='.$broken['sha256']);
cli130($run,$input,false,$kit,'clone_catalog');
check130(count(scandir('/tmp/release'))===2
    && $db->query("SHOW DATABASES LIKE 'ocndrill%'")->fetch_all() === [['ocndrilluntouched']], 'cleanup after failure');
putenv('OCN_CLONE_SEED_ID='.$seed['id']);
putenv('OCN_CLONE_SEED_SHA256='.$seed['sha256']);
echo "PASS refused missing key, incompatible seed and unavailable isolation; cleaned up failed startup\n";
$variant = getenv('TRANSFER_VARIANT');
$scheduled = ['transfer','scheduled-drill','--tested'];
putenv('OCN_TRANSFER_HOST=127.0.0.1');
cli130($scheduled,$input,false,$kit,'isolation');
putenv('OCN_TRANSFER_HOST=localhost');
$result = cli130($scheduled,$input,true,$kit);
check130(cli130($scheduled,$input,true,$kit)['state']==='skipped','interval');
cli130($scheduled,$input + ['other'=>true],false,$kit,'drill_request');
check130(cli130($scheduled,$input,true,$kit)['state']==='passed','retry valid job');
putenv('OCN_CLONE_SEED_SHA256='.str_repeat('0',64));
cli130($scheduled,$input,false,$kit,'trust');
putenv('OCN_CLONE_SEED_SHA256='.$seed['sha256']);
echo "PASS changed job and reference invalidate interval\n";
echo "PASS scheduled failure, recovery and duplicate suppression\n";
check130($result['state']==='passed' && $result['catalog'] && $result['admin_form'] && $result['cleanup']
    && $result['product_search']==='passed' && $result['variant'] === $variant && $result['restore']
    && $result['files'] > 3000 && $result['tables'] > 150,'drill');
check130(!file_exists('/tmp/source-ran') && count(scandir('/tmp/release'))===2
    && $db->query("SHOW DATABASES LIKE 'ocndrill%'")->fetch_all() === [['ocndrilluntouched']], 'drill cleanup');
$db->query('SELECT * FROM ocndrilluntouched.sentinel');
passthru('php /monitor140.php',$monitorExit);
check130($monitorExit===0,'monitor');
echo "PASS $variant real import ".$result['tables']." tables, ".$result['files']." files, offline seed storefront, synthetic products, admin login form, source untouched, cleanup\n";
