<?php
declare(strict_types=1);
use OcnUpdater\{Activity,Components};
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!in_array(getenv('UPGRADE_FROM'),['1.5.0','1.6.0'],true)) exit(2);
ini_set('zend.exception_ignore_args','1');
function checkRc(bool $ok,string $label):void {if (!$ok)throw new LogicException($label);}
require '/var/www/html/config.php';
require DIR_SYSTEM.'library/db.php';
require DIR_SYSTEM.'library/db/mysqli.php';
checkRc(hash_file('sha256','/opt/updater.zip')==='95c1f2ecdbebee8249f5a48ddf01e9b75224d42b341e13ab2d0217ab391087bf','updater ZIP');
$zip=new ZipArchive();
checkRc($zip->open('/opt/updater.zip')===true && $zip->extractTo('/tmp/updater'),'extract');
require '/tmp/updater/system/library/components.php';
$db=new \Opencart\System\Library\DB('mysqli','db','root',getenv('TEST_PASSWORD'),DB_DATABASE,'3306');
$svc=new Components($db);
$svc->install();
(new Activity($db))->install();
// Simulate a cached newer release. No network, no changes to the Updater allowlist.
$report=json_encode(['version'=>getenv('UPGRADE_TO'),'sha256'=>hash_file('sha256','/opt/beta.zip')]);
$db->query("REPLACE INTO oc_ocn_releases SET code='ocn_backup',checked=UTC_TIMESTAMP(),report='".$db->escape($report)."'");
$row=array_column($svc->listing(),null,'code')['ocn_backup'];
checkRc($row['current']===getenv('UPGRADE_FROM') && $row['state']==='manual' && !$row['can_update'] && !$row['can_restore'],'manual');
foreach (['preview','update','restore'] as $op) {
    try {$svc->$op('ocn_backup',$row['revision']);}
    catch (RuntimeException $e) {if ($e->getMessage()==='changed') continue;throw $e;}
    throw new LogicException("Unexpected $op");
}
checkRc(!$db->query("SELECT code FROM oc_ocn_snapshots WHERE code='ocn_backup'")->rows,'unexpected snapshot');
$db->query("DELETE FROM oc_ocn_releases WHERE code='ocn_backup'");
echo "PASS Updater 1.4.0 manual policy, preview, update and restore refused\n";
