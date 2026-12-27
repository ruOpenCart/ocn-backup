<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || is_dir('/sys/class/net/eth0')) exit(2);
$fixture = file_get_contents('/transfer.php');
$split = strpos($fixture, '$focused =');
if (!$split) exit(3);
file_put_contents('/tmp/seed.php',substr($fixture,0,$split));
require '/tmp/seed.php';
require_once '/package/system/library/vault.php';
foreach (['sourcekeys','targetkeys','portable','landing'] as $name) verify(mkdir('/tmp/'.$name,0700),'vault dir');
putenv('OCN_VAULT_KEYS=/tmp/sourcekeys');
putenv('OCN_VAULT_KIT=/tmp/portable');
$sourceVault = new OcnBackup\Vault($engine);
$sourceVault->run('keygen','','','',true);
$id = $first['id'];
$digest = $first['sha256'];
$sourceVault->run('seal','',$id,$digest,true);
$archive = ".vault-$id.enc";
verify(copy("/tmp/transfer-vault/$archive","/tmp/landing/$archive"),'handoff');
putenv('OCN_VAULT_KEYS=/tmp/targetkeys');
putenv('OCN_BACKUP_DIR=/tmp/landing');
target('receiving');
$targetEngine = OcnBackup\Runtime::open(getcwd(),'localhost',3306,'receiving',$targetPass,'receiving','oc_');
$targetVault = new OcnBackup\Vault($targetEngine);
$targetVault->run('restore-key','','','',true);
$validKey = file_get_contents('/tmp/targetkeys/vault.key');
file_put_contents('/tmp/targetkeys/vault.key',random_bytes(32));
try {
    $targetVault->run('open','',$id,$digest,true);
    throw new LogicException('wrong key accepted');
} catch (RuntimeException $e) {
    verify(!is_dir("/tmp/landing/$id"), 'partial publish');
}
file_put_contents('/tmp/targetkeys/vault.key',$validKey);
$targetVault->run('verify','',$id,$digest,false);
$targetVault->run('open','',$id,$digest,true);
echo "PASS encrypted handoff, independent key, wrong key rejected, verified import\n";
putenv('OCN_RESCUE_ID='.$first['id']);
putenv('OCN_RESCUE_SHA256='.$first['sha256']);
function page(array $post=[], int $status=200): string {
    static $cookie='', $csrf='';
    $opts = ['method'=>$post ? 'POST':'GET','header'=>"Cookie: $cookie\r\nContent-Type: application/x-www-form-urlencoded",
        'content'=>$post ? http_build_query($post+['csrf'=>$csrf]):'','ignore_errors'=>true,'timeout'=>60];
    $body=file_get_contents('http://127.0.0.1:8797/',false,stream_context_create(['http'=>$opts]));
    verify(str_contains($http_response_header[0]," $status "), ($post['action'] ?? 'GET').' '.$http_response_header[0].' '.substr(strip_tags($body),-370));
    foreach ($http_response_header as $line) if (preg_match('/Set-Cookie: ([^;]+)/i',$line,$m)) $cookie=$m[1];
    if (preg_match('/name="csrf" value="([a-f0-9]+)"/',$body,$m)) $csrf=$m[1];
    verify(!str_contains($body,'PRIVATE-CANARY') && !str_contains($body,getenv('OCN_TRANSFER_PASSWORD')), 'secret');
    return $body;
}
function capture(string $name, string $body): void {
    $body=preg_replace('/<input type="hidden"[^>]+>/', '', $body);
    verify(!str_contains($body,'csrf') && !preg_match('/[0-9a-f]{48}/',$body),'capture');
    file_put_contents('/capture/'.$name.'.html',$body);
}
foreach (['select','move'] as $mode) {
    target('restore'.$mode);
    $p=proc_open([PHP_BINARY,'/package/system/recover.php','rescue'],[['file','/dev/null','r'],['pipe','w'],['file','php://stderr','w']],$pipes);
    try {
        $key=trim(fgets($pipes[1]));
        verify(strlen($key)===48,'login');
        page();
        page(['action'=>'login','key'=>$key,'csrf'=>'wrong'],403);
        page(['action'=>'login','key'=>'wrong'],403);
        $body=page(['action'=>'login','key'=>$key]);
        verify(str_contains($body,'Квитанция проверена'),'receipt');
        capture('choose',$body);
        verify(str_contains(page(['action'=>'search','filter'=>'oc_product','lang'=>'en']),'Receipt verified'), 'language');
        page(['action'=>'preview','mode'=>'select','files'=>'web/../bad'],409);
        page(['action'=>'preview','mode'=>'select','tables'=>'other_customer'],409);
        $preview=['action'=>'preview','mode'=>$mode,'tables'=>'oc_product','files'=>'web/image/catalog/synthetic.png','url'=>'https://staging.example.test/'];
        $review=page($preview);
        verify(str_contains($review,'Цель свободна'),'target');
        if ($mode==='move') capture('review',$review);
        page(['action'=>'apply'],409);
        page($preview);
        $result=page(['action'=>'apply','tested'=>1]);
        verify(str_contains($result,'Данные восстановлены'),'result');
        verify(file_get_contents("/tmp/restore$mode/web/image/catalog/synthetic.png")==='image-bytes','file');
        if ($mode==='move') {
            verify(str_contains(file_get_contents('/tmp/restoremove/web/config.php'),'https://staging.example.test/'),'url');
            verify($db->query('SELECT comment FROM restoremove.oc_order')->fetch_row()[0]==='PRIVATE-CANARY','orders');
        } else verify($db->query('SHOW TABLES FROM restoreselect')->num_rows===1,'selection');
        $directories=glob('/tmp/landing/.console-*',GLOB_ONLYDIR);
        verify(count($directories)===1,'console directory');
        $admission=fopen($directories[0],'rb');
        verify(flock($admission,LOCK_SH|LOCK_NB),'hold admitted operation');
        page(['action'=>'close']);
        usleep(500000);
        verify(proc_get_status($p)['running'],'closed console must drain admitted work');
        page([],404);
        fclose($admission);
        for ($i=0;$i<50 && proc_get_status($p)['running'];$i++) usleep(100000);
        verify(!is_dir($directories[0]),'temporary session cleaned after drain');
        echo "PASS console stops new requests, drains admitted work and cleans session\n";
        echo "PASS rescue wizard $mode, login, search, receipt, path, prefix, confirmation, target, data\n";
    } finally {
        if (isset($admission) && is_resource($admission)) fclose($admission);
        fclose($pipes[1]);
        usleep(500000);
        if (proc_get_status($p)['running']) proc_terminate($p);
        proc_close($p);
    }
}
