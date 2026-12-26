<?php
declare(strict_types=1);
if (getcwd() !== '/var/www/html' || !is_file('/core.tar') || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
require 'config.php';
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE);
$cron = $db->query("SELECT * FROM oc_cron WHERE code='ocn_backup'")->fetch_assoc();
$file = '/var/www/vault/.schedule.json';
$data = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
if ($argv[1] === 'removed') {
    if ($cron || count(glob('/var/www/vault/*/manifest.json')) < 2) throw new Exception('Uninstall');
    exit("PASS cron removed and copies preserved\n");
}
if (!$cron || !$cron['status'] || $cron['cycle'] !== 'minute') throw new Exception('Registration');
if ($argv[1] === 'due') {
    $db->query("UPDATE oc_cron SET date_modified=NOW()-INTERVAL 2 MINUTE WHERE code='ocn_backup'");
    $data['next'] = time() - 86400 - 60;
    file_put_contents($file, json_encode($data));
    exit("PASS cron registered and due\n");
}
$files = glob('/var/www/vault/*/manifest.json');
if (count($files)!==1 || !$data['last'] || $data['kept']!==1) {
    echo json_encode($data['alerts']), PHP_EOL;
    throw new Exception('Cron did not publish');
}
$manifest = json_decode(file_get_contents($files[0]), true);
require_once DIR_EXTENSION . 'ocn_backup/system/library/files.php';
$hasConfig = false;
foreach (\OcnBackup\Files::entries(dirname($files[0]), $manifest['files']) as $path => $entry) {
    if ($path === 'web/admin/config.php') $hasConfig = true;
}
if ($manifest['opencart']!=='4.1.0.4' || !$hasConfig
    || $manifest['consistency']!=='frozen') throw new Exception('Scope');
if (!$db->query("SELECT * FROM oc_notification WHERE title='OCN Backup'")->num_rows) throw new Exception('No native notification');
echo "PASS stock cron, frozen full, native notification\n";
require DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
(new OcnBackup\Schedule(OcnBackup\Runtime::open(getcwd(), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX)))->acknowledge();
