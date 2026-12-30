<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('OCN_RESTORE_DATABASE') !== 'probe') exit(1);
$vault = getenv('OCN_BACKUP_DIR');
$target = getenv('OCN_RESTORE_DIR');
$manifests = glob("$vault/*/manifest.json");
if (count($manifests) !== 1) {
    throw new RuntimeException('Expected the original snapshot');
}
$read = static fn(string $path): array => json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$meta = $read($manifests[0]);
$from = getenv('UPGRADE_FROM');
$to=getenv('UPGRADE_TO') ?: '1.0.0';
if (!in_array($from,['1.6.0','1.5.0','1.0.0-beta.5','1.0.0-rc.1','1.0.0-rc.2'],true)
    || $meta['opencart'] !== '4.1.0.4' || $meta['consistency'] !== 'frozen' || $meta['package'] !== $from
    || $read("$target/web/extension/ocn_backup/install.json")['version'] !== $from
    || $read('/var/www/html/extension/ocn_backup/install.json')['version'] !== $to) {
    throw new RuntimeException('Unexpected package or snapshot version');
}
require '/var/www/html/extension/ocn_backup/system/library/files.php';
foreach (\OcnBackup\Files::entries(dirname($manifests[0]),$meta['files']) as $path => $entry) {
    if (hash_file('sha256', "$target/$path") !== $entry['sha256']) {
        throw new RuntimeException('File mismatch');
    }
}
$db = new mysqli('db', getenv('OCN_RESTORE_USER'), getenv('OCN_RESTORE_PASSWORD'), 'probe');
foreach ($meta['tables'] as $name => $table) {
    if ((int)$db->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] !== $table['rows']) {
        throw new RuntimeException('Unexpected count');
    }
}
echo 'PASS ', PHP_VERSION,' ', $db->server_info, " restored $from files, live $to, ",
    count($meta['tables']), ' row counts, ', $meta['files']['count'], ' SHA-256 checks', PHP_EOL;
