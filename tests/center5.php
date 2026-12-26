<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !in_array(getenv('ACCEPT_CASE'), ['re1', 're2'], true)) exit(1);
if ($argv[1] === 'setup') {
    if (getenv('ACCEPT_CASE') === 're2') {
        // Exercise the actual bundled code on a matching RE2. Overlay only for older fixtures.
        $zip = new ZipArchive();
        if ($zip->open('/opt/updater5.zip') !== true) exit(1);
        $version = json_decode($zip->getFromName('install.json'), true, 512, JSON_THROW_ON_ERROR)['version'];
        $bundled = json_decode(file_get_contents('extension/ocn_updater/install.json'),true,512,JSON_THROW_ON_ERROR);
        if ($bundled['version'] === $version) {
            for ($i=0; $i<$zip->numFiles; $i++) {
                $path = 'extension/ocn_updater/'.$zip->getNameIndex($i);
                if (file_get_contents($path)!==$zip->getFromIndex($i)) throw new RuntimeException('Bundled package mismatch');
            }
            touch('/tmp/verified-native');
            exit;
        }
        if (!$zip->extractTo('extension/ocn_updater')) exit(1);
        $db = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
        $stmt = $db->prepare("UPDATE oc_extension_install SET version=? WHERE code='ocn_updater'");
        $stmt->bind_param('s', $version);
        $stmt->execute();
    }
    exit;
}
$manifests = glob(getenv('OCN_BACKUP_DIR') . '/*/manifest.json');
$live = file_get_contents('/var/www/html/system/startup.php');
if (!str_contains($live, '4.1.0.4.RE2')) throw new RuntimeException('Wrong live core');
if (getenv('ACCEPT_CASE') === 're2') {
    if (is_file('/tmp/verified-native')) echo "PASS native RE2 Updater matches tested ZIP byte for byte\n";
    if ($manifests) throw new RuntimeException('Unexpected snapshot');
    echo "PASS RE2 unchanged, no snapshot\n";
    exit;
}
$target = getenv('OCN_RESTORE_DIR');
if (!str_contains(file_get_contents("$target/web/system/startup.php"), '4.1.0.4.RE1')) {
    throw new RuntimeException('Expected the pre-patch RE1 in trial restore');
}
require_once '/var/www/html/extension/ocn_backup/system/library/files.php';
$found = 0;
foreach ($manifests as $manifest) {
    $meta = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
    if ($meta['consistency'] !== 'frozen') continue;
    $found++;
    foreach (\OcnBackup\Files::entries(dirname($manifest), $meta['files']) as $path => $entry) {
        if (hash_file('sha256', "$target/$path") !== $entry['sha256']) throw new RuntimeException('Bad file');
    }
    $db = new mysqli('db', getenv('OCN_RESTORE_USER'), getenv('OCN_RESTORE_PASSWORD'), 'probe');
    foreach ($meta['tables'] as $name => $table) {
        if ((int)$db->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] !== $table['rows']) {
            throw new RuntimeException('Unexpected count');
        }
    }
    $admin = $db->query("SELECT version FROM oc_extension_install WHERE code='ocn_admin'")->fetch_row();
    if ($admin[0] !== '1.0.0') throw new RuntimeException('Wrong pre-patch Admin version');
}
if ($found !== 1) throw new RuntimeException('Missing or duplicate snapshot');
echo "PASS RE1 recovered to probe, all file hashes, table counts and original Admin version, live RE2\n";
