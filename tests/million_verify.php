<?php
declare(strict_types=1);

use OcnBackup\Files;
use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || getenv('OCN_LARGE_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/srv/large-vault') exit(2);
$start = microtime(true);
$module = '/opt/backup/system/library';
foreach (['files','file_index','image_pack','engine','snapshot'] as $source) {
    $live = hash_file('sha256',"$module/$source.php");
    $capture = hash_file('sha256',"/tmp/candidate/system/library/$source.php");
    echo "$source $live ",($capture === $live ? 'same' : 'changed'),PHP_EOL;
}
[$id,$digest] = json_decode(file_get_contents('/handoff/meta'),true,8,JSON_THROW_ON_ERROR);
if (!preg_match('/^[a-f0-9]{32}$/D',$id)) exit(2);
$root = '/srv/initial/web';
$vault = '/srv/large-vault';
require_once "$module/runtime.php";
if (($argv[1] ?? '') === 'files') {
    require_once "$module/files.php";
    $manifest = file_get_contents("$vault/$id/manifest.json");
    if (!hash_equals($digest,hash('sha256',$manifest))) throw new RuntimeException('Manifest mismatch');
    $files = json_decode($manifest,true,512,JSON_THROW_ON_ERROR)['files'];
    $reader = new Files($root,'/srv/initial/storage',"$root/admin",$vault);
    $reader->verify($id,$files,false);
    printf("PASS live verify %d files in %.2fs, %.1f MiB\n",$files['count'],microtime(true)-$start,memory_get_peak_usage(true)/1048576);
} elseif (($argv[1] ?? '') === 'audit') {
    $engine = Runtime::open($root,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
    $stamp = $engine->pointStamp($id,$digest);
    $verified = $engine->verifyUpdate($id,$digest);
    if (!$verified['verified'] || $verified['id']!==$id || $verified['profile']!=='full'
        || $verified['opencart']!=='4.1.0.4' || $stamp==='' || $engine->pointStamp($id,$digest)!==$stamp) {
        throw new RuntimeException('Live update verification failed');
    }
    printf("PASS verifyUpdate and stable pointStamp in %.2fs, %.1f MiB\n",microtime(true)-$start,memory_get_peak_usage(true)/1048576);
} else exit(2);
