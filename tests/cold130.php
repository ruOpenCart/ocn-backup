<?php
declare(strict_types=1);

use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || is_dir('/sys/class/net/eth0') || !is_dir('/points') || !is_dir('/kit')
    || !in_array(getenv('COLD_PHASE'), ['save','restore'], true)) exit(2);
umask(0077);
function ensureCold(bool $ok, string $reason): void {
    if (!$ok) throw new LogicException($reason);
}
function commandCold(array $command, string $input = '', bool $expect = true): string {
    $proc = proc_open($command, [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    fwrite($pipes[0],$input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    foreach (['TEST_PASSWORD','OCN_TRANSFER_PASSWORD'] as $key) {
        if (getenv($key)) ensureCold(!str_contains($output.$error,getenv($key)),'credential leak');
    }
    if (($status === 0) !== $expect) {
        preg_match('/"error":"([a-z_]+)"/',$error,$reason);
        throw new LogicException('Unexpected exit '.$status.' from '.$command[0].' '.($reason[1] ?? ''));
    }
    return $output;
}
function captureCold(string $parent = ''): array {
    global $engine;
    $job = $engine->start('full', [], ['gzip'=>true,'parent'=>$parent]);
    while (!in_array($job['state'],['done','failed'],true)) $job=$engine->step($job['id'],$job['cursor']);
    ensureCold($job['state']==='done', 'snapshot');
    commandCold(['cp','-a','/tmp/transfer-vault/'.$job['id'],'/points/']);
    return $job;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$password = getenv('TEST_PASSWORD');
if (getenv('COLD_PHASE') === 'save') {
    ensureCold(getcwd()==='/var/www/html' && getenv('OCN_BACKUP_DIR')==='/tmp/transfer-vault'
        && is_file('/preview.zip') && hash_file('sha256','/preview.zip')===getenv('COLD_SHA'), 'fixture');
    require '/package/system/guard.php';
    require '/package/system/library/runtime.php';
    chmod('/kit',0700);
    chmod('/points',0700);
    $kit = json_decode(commandCold([PHP_BINARY,'/package/system/backup.php','transfer','pack',getenv('COLD_SHA'),'--tested']),true,16,JSON_THROW_ON_ERROR);
    $db = new mysqli('localhost','root',$password,'opencart');
    $engine = Runtime::open(getcwd(),'localhost',3306,'root',$password,'opencart','oc_');
    file_put_contents('image/catalog/retained.png','IMAGE-ORIGINAL');
    $full = captureCold();
    $db->query("SET SESSION sql_mode=''");
    $db->query("INSERT INTO oc_order SET order_id=107, comment='ORDER-AFTER-FULL'");
    file_put_contents('system/storage/upload/sample.bin',"DOCUMENT\0AFTER-FULL");
    file_put_contents('image/catalog/new.png','IMAGE-NEW');
    $point = captureCold($full['id']);
    echo 'RECEIPT '.$kit['manifest_sha256'].':'.$point['id'].':'.$point['sha256']."\n";
    exit;
}

ensureCold(getcwd()==='/kit' && getenv('OCN_BACKUP_DIR')==='/tmp/vault' && getenv('OCN_TRANSFER_DIR')==='/tmp/target'
    && !file_exists('/preview.zip') && !is_dir('/package') && !file_exists('/core.tar')
    && count(scandir('/var/www/html'))===2, 'source present');
[$trusted,$id,$digest] = explode(':',getenv('COLD_AUTH'));
// Authenticate the manifest before executing any PHP from the kit.
ensureCold(hash_equals($trusted,hash_file('sha256','SHA256SUMS')), 'kit receipt');
commandCold(['sha256sum','--strict','-c','SHA256SUMS']);
$names = ['SHA256SUMS'];
foreach (file('SHA256SUMS',FILE_IGNORE_NEW_LINES) as $line) $names[]=substr($line,66);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('/kit',FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST) as $entry) {
    ensureCold(!$entry->isLink() && ($entry->isDir() || ($entry->isFile() && $entry->getPerms() & 0400
        && in_array(substr($entry->getPathname(),5),$names,true))), 'kit file');
}
echo "PASS offline kit verified before execution\n";
$db = new mysqli('localhost','root',$password);
ensureCold($db->query("SHOW DATABASES LIKE 'opencart'")->num_rows===0, 'source DB present');
$credential = bin2hex(random_bytes(18));
$db->query("CREATE DATABASE recovery CHARACTER SET utf8mb4");
$db->query("CREATE USER 'recovery'@'localhost' IDENTIFIED BY '$credential'");
$db->query("GRANT CREATE,SELECT,INSERT,UPDATE,DELETE,REFERENCES ON recovery.* TO 'recovery'@'localhost'");
$db->select_db('recovery');
putenv("OCN_TRANSFER_PASSWORD=$credential");
foreach (['layout/admin','layout/system/storage','vault','target'] as $dir) mkdir('/tmp/'.$dir,0700,true);
$zip = "/points/$id/manifest.json";
ensureCold(hash_equals($digest,hash_file('sha256',$zip)), 'point receipt');
$manifest = json_decode(file_get_contents($zip),true,512,JSON_THROW_ON_ERROR);
$parent = $manifest['files']['parent'];
ensureCold(is_string($parent) && preg_match('/^[a-f0-9]{32}$/D',$parent)===1, 'chain');
$url='http://127.0.0.1:49174/';
$cli=[PHP_BINARY,'system/backup.php','transfer','wizard'];
$request="move\n$id\n$digest\n$url\n";
commandCold(['cp','-a',"/points/$id",'/tmp/vault/']);
commandCold($cli,$request."APPLY\n",false);
commandCold(['cp','-a',"/points/$parent",'/tmp/vault/']);
commandCold($cli,$request."CANCEL\n",false);
ensureCold(count(scandir('/tmp/target'))===2 && !$db->query('SHOW TABLES')->num_rows,'unexpected mutation');
echo "PASS missing parent and cancelled wizard left empty targets\n";
$result=json_decode(commandCold($cli,$request."APPLY\n"),true,16,JSON_THROW_ON_ERROR);
ensureCold($result['state']==='rehearsed' && $result['catalog'] && $result['admin_form'] && $result['orders']===1
    && !$result['switched'], 'restore');
$tables=$db->query('SHOW TABLES')->num_rows;
ensureCold($tables===count($manifest['tables']) && $tables>150
    && $db->query('SELECT comment FROM oc_order WHERE order_id=107')->fetch_row()[0]==='ORDER-AFTER-FULL', 'database');
$verified = $configs = $inherited = 0;
foreach (file("/points/$id/files.ndjson",FILE_IGNORE_NEW_LINES) as $line) {
    [$path,$item] = json_decode($line,true,8,JSON_THROW_ON_ERROR);
    if (!$item) continue;
    $file = "/tmp/target/$path";
    if (in_array($path,['web/config.php','web/admin/config.php'],true)) {
        $data=file_get_contents($file);
        ensureCold(str_contains($data,$credential) && str_contains($data,$url) && (fileperms($file)&0777)===0600,'config');
        $configs++;
    } else {
        ensureCold(hash_equals($item['sha256'],hash_file('sha256',$file)),'file mismatch '.$path);
        if ($item['source']===$parent) $inherited++;
        $verified++;
    }
}
ensureCold($configs===2 && $verified+$configs===$manifest['files']['count'] && $verified>3000 && $inherited>0
    && file_get_contents('/tmp/target/web/image/catalog/retained.png')==='IMAGE-ORIGINAL'
    && file_get_contents('/tmp/target/web/image/catalog/new.png')==='IMAGE-NEW'
    && file_get_contents('/tmp/target/storage/upload/sample.bin')==="DOCUMENT\0AFTER-FULL",'recovery set');
echo "PASS $tables tables, restored order and documents, $verified SHA-256 matches ($inherited inherited), $configs new configs\n";
$server = proc_open([PHP_BINARY,'-S','127.0.0.1:49174','-t','/tmp/target/web'],
    [['file','/dev/null','r'],['file','/dev/null','w'],['file','/dev/null','w']], $pipes, '/tmp/target/web', []);
try {
    $until = time()+15;
    while (!($socket=@fsockopen('127.0.0.1',49174))) {
        ensureCold(time()<$until && proc_get_status($server)['running'],'loopback');
        usleep(50000);
    }
    fclose($socket);
    foreach (['','admin/'] as $route) {
        $curl = curl_init($url.$route);
        curl_setopt_array($curl,[CURLOPT_TIMEOUT=>45, CURLOPT_RETURNTRANSFER=>true]);
        $html=curl_exec($curl);
        ensureCold(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200 && str_contains($html,'</html>')
            && !str_contains($html,$credential) && ($route==='' ? str_contains($html,'id="common-home"')
                : str_contains($html,'name="username"') && str_contains($html,'name="password"')), 'HTTP '.$route);
    }
    echo "PASS HTTP 200 restored storefront and admin login form on loopback\n";
} finally {
    proc_terminate($server);
    proc_close($server);
}
