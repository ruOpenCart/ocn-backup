<?php
declare(strict_types=1);
$vault = getenv('OCN_BACKUP_DIR');
$target = getenv('OCN_RESTORE_DIR');
$manifests = glob("$vault/*/manifest.json");
if (count($manifests) !== 1) {
    throw new RuntimeException('Expected one remaining baseline');
}
$meta = json_decode(file_get_contents($manifests[0]), true, 512, JSON_THROW_ON_ERROR);
if ($meta['opencart'] !== '4.1.0.4' || $meta['consistency'] !== 'frozen') {
    throw new RuntimeException('Wrong scope');
}
require_once '/var/www/html/extension/ocn_backup/system/library/files.php';
foreach (\OcnBackup\Files::entries(dirname($manifests[0]), $meta['files']) as $path => $entry) {
    $src = str_starts_with($path, 'web/') ? '/var/www/html/' . substr($path, 4) : '/var/www/html/system/' . $path;
    if (hash_file('sha256', $src) !== $entry['sha256'] || hash_file('sha256', "$target/$path") !== $entry['sha256']) {
        throw new RuntimeException('File mismatch');
    }
}
foreach (['web/index.php','web/admin/config.php','web/config.php','storage/vendor/autoload.php',
    'web/image/catalog/audit.png','storage/upload/audit.txt','web/system/library/session/db.php'] as $path) {
    if (!is_file("$target/$path")) {
        throw new RuntimeException("Missing $path");
    }
}
if (file_exists("$target/web/image/cache/excluded.txt")) {
    throw new RuntimeException('Unexpected cache');
}
$db = new mysqli('db', getenv('OCN_RESTORE_USER'), getenv('OCN_RESTORE_PASSWORD'), 'probe');
foreach ($meta['tables'] as $name => $table) {
    if ((int)$db->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] !== $table['rows']) {
        throw new RuntimeException('Unexpected count');
    }
}
echo PHP_VERSION, ' ', $db->server_info, PHP_EOL;
echo 'PASS rehearsal ', count($meta['tables']), ' tables, ', $meta['files']['count'], ' files, ',
    $meta['files']['bytes'], ' bytes, ', $meta['bytes'], ' SQL bytes', PHP_EOL;
