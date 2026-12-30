<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!in_array(getenv('UPGRADE_FROM'),['1.5.0','1.6.0'],true)) exit(2);
$root='/var/www/html';
$module="$root/extension/ocn_backup";
function ensureBeta(bool $ok,string $label):void {if (!$ok)throw new LogicException($label);}
$version=fn($dir)=>json_decode(file_get_contents("$dir/install.json"),true)['version'];
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$archive="$root/system/storage/marketplace/ocn_backup.ocmod.zip";
if (($argv[1]??'')==='rollback') {
    ensureBeta($version($module)===getenv('UPGRADE_TO') && $version("$root/.previous")===getenv('UPGRADE_FROM'),'rollback source');
    ensureBeta(rename($module,"$root/.tested") && rename("$root/.previous",$module),'rollback');
    ensureBeta(copy('/tmp/original.zip',$archive),'original archive');
    $db->query("UPDATE oc_extension_install SET version='".getenv('UPGRADE_FROM')."' WHERE code='ocn_backup'");
    ensureBeta($db->affected_rows===1,'rollback registry');
    exit;
}
ensureBeta($version($module)===getenv('UPGRADE_FROM') && copy($archive,'/tmp/original.zip'),'source version');
$theme="$root/extension/ocn_theme_ai_simple";
if (is_file("$theme/install.json")) echo "AI Simple ",$version($theme),"\n";
$z=new ZipArchive();
$stage="$root/extension/.candidate";
ensureBeta($z->open('/opt/beta.zip')===true && $z->extractTo($stage),'stage');
$z->close();
ensureBeta($version($stage)===getenv('UPGRADE_TO'),'candidate');
ensureBeta(rename($module,"$root/.previous") && rename($stage,$module),'switch');
$db->query("UPDATE oc_extension_install SET version='".getenv('UPGRADE_TO')."' WHERE code='ocn_backup'");
ensureBeta($db->affected_rows===1,'version registry');
ensureBeta(copy('/opt/beta.zip',"$root/system/storage/marketplace/ocn_backup.ocmod.zip"),'installer');
echo "PASS in-place package replacement\n";
