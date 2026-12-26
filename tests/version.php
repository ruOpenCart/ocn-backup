<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('OCN_VERSION_TEST') !== 'isolated' || getcwd() !== '/var/www/html'
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || getenv('OCN_RESTORE_DATABASE') !== 'probe') exit(1);
require 'config.php';
function expectVersion(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$vault = '/var/www/vault';
$manifest = DIR_EXTENSION.'ocn_backup/install.json';
$archive = '/tmp/fixture.zip';
$read = static fn(string $file) => json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
$meta = $read($manifest);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$installation = $db->query("SELECT extension_install_id,version,status FROM oc_extension_install WHERE code='ocn_backup'")->fetch_assoc();
expectVersion($installation && $installation['status'] && $installation['version'] === $meta['version'],'Installer mismatch');
$state = [
    'install'=>$installation['extension_install_id'],
    'cron'=>$db->query("SELECT * FROM oc_cron WHERE code='ocn_backup'")->fetch_assoc(),
    'permissions'=>$db->query("SELECT user_group_id,permission FROM oc_user_group ORDER BY user_group_id")->fetch_all(),
    'schedule'=>hash_file('sha256',"$vault/.schedule.json")
];
$zip = new ZipArchive();
if ($argv[1] === 'setup') {
    expectVersion(!is_file('/tmp/release-requests') && empty($meta['ocn']['release']['repository']), 'Unexpected source');
    expectVersion($meta['version'] === '1.1.0-rc.1' && $state['cron']['status'],'Initial state');
    $points = glob("$vault/*/manifest.json");
    expectVersion(count($points) === 1, 'Expected full copy');
    file_put_contents('/tmp/before-version.json',json_encode([$state,$points[0],hash_file('sha256',$points[0])],JSON_THROW_ON_ERROR));
    $meta['ocn']['release']['repository'] = 'fixture/backup';
    file_put_contents($manifest,json_encode($meta,JSON_THROW_ON_ERROR));
    expectVersion(copy('/stable.zip',$archive),'Stable ZIP');
    // The Backup-specific installer must not accept arbitrary system paths,
    // or remove CLI entry points when replacing the whole package directory.
    if (!defined('VERSION')) define('VERSION', '4.1.0.4');
    require_once DIR_SYSTEM.'engine/model.php';
    require_once DIR_EXTENSION.'ocn_backup/admin/model/module/package_update.php';
    $installer = new ReflectionClass(\Opencart\Admin\Model\Extension\OcnBackup\Module\PackageUpdate::class);
    $stage = $installer->getMethod('stage');
    foreach (['extra'=>'Unsupported package path', 'missing'=>'Incomplete package'] as $case=>$expected) {
        $bad = "/tmp/$case.zip";
        expectVersion(copy($archive,$bad) && $zip->open($bad) === true,'Invalid test ZIP');
        expectVersion($case === 'extra' ? $zip->addFromString('system/extra.php','test') : $zip->deleteName('system/guard.php'),'Fixture edit');
        expectVersion($zip->close(),'Fixture save');
        try {
            $stage->invoke($installer->newInstanceWithoutConstructor(),$bad,"/tmp/stage-$case",'ocn_backup','1.1.0','extension/ocn_backup/module/backup');
            throw new LogicException('Incomplete or unsupported release accepted');
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== $expected) throw $e;
        }
    }
    echo "PASS unexpected system path and missing guard rejected\n";
    echo "PASS local test release prepared\n";
    exit;
}
expectVersion($argv[1] === 'audit' && $meta['version'] === '1.1.0','Unexpected release');
[$before,$point,$hash]=$read('/tmp/before-version.json');
expectVersion($before === $state && $hash === hash_file('sha256',$point),'Settings, cron, permissions or snapshot changed');
expectVersion(substr_count(file_get_contents('/tmp/release-requests'),'D') === 1,'Unexpected number of release downloads');
expectVersion(hash_file('sha256',$archive) === hash_file('sha256',DIR_STORAGE.'marketplace/ocn_backup.ocmod.zip'),'Installed archive changed');
expectVersion($zip->open($archive) === true,'Reopen release');
for ($i=0; $i<$zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    expectVersion($zip->getFromIndex($i) === file_get_contents(DIR_EXTENSION.'ocn_backup/'.$name),'Unexpected installed file '.$name);
}
$target = getenv('OCN_RESTORE_DIR');
expectVersion($read("$target/web/extension/ocn_backup/install.json")['version'] === '1.1.0-rc.1','Original release not restored');
$meta=$read($point);
require_once DIR_EXTENSION.'ocn_backup/system/library/files.php';
$files=0;
foreach (\OcnBackup\Files::entries(dirname($point),$meta['files']) as $name=>$entry) {
    expectVersion(hash_file('sha256',"$target/$name") === $entry['sha256'],'Restore hash mismatch');
    $files++;
}
expectVersion($files === $meta['files']['count'],'Incomplete restore');
$probe = new mysqli('db',getenv('OCN_RESTORE_USER'),getenv('OCN_RESTORE_PASSWORD'),'probe');
foreach ($meta['tables'] as $name=>$table) {
    expectVersion((int)$probe->query("SELECT COUNT(*) FROM probe.`$name`")->fetch_row()[0] === $table['rows'],'Row count');
}
echo 'PASS local update, installer ZIP and files, schedule, permissions, cron, restored ',count($meta['tables']),' tables, ',$files," hashes\n";
