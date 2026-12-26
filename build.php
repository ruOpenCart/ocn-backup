<?php
declare(strict_types=1);

use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

$base = __DIR__ . '/ocn_backup.ocmod';
require $base . '/system/library/kit/package.php';
$package = Package::current();
if ($package->code() !== 'ocn_backup' || !$package->version()) {
    throw new RuntimeException('Invalid package');
}
$lock = json_decode(file_get_contents($base . '/system/library/kit/kit.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($lock['files'] as $path => $hash) {
    if (hash_file('sha256', "$base/$path") !== $hash) {
        throw new RuntimeException("Kit mismatch $path");
    }
}
require __DIR__ . '/prepare-update.php';
$zip = new ZipArchive();
$folder = match ($argv[1] ?? '') {
    '--preview' => '/tests/screens/',
    '--candidate' => '/tests/screens/' . $package->version() . '/',
    '' => '/',
    default => throw new InvalidArgumentException('Unknown build option')
};
$output = __DIR__ . $folder . 'ocn_backup.ocmod.zip';
if (!is_dir(dirname($output)) && !mkdir(dirname($output), 0700, true)) {
    throw new RuntimeException('Cannot create preview directory');
}
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot open ZIP');
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
    if ($file->isLink() || !$zip->addFile($file->getPathname(), $path)) {
        throw new RuntimeException("Invalid file $path");
    }
}
if (!$zip->close() || $zip->open($output, ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('ZIP failed');
}
foreach (['install.json','system/backup.php','system/library/licenses/LICENSE','system/library/licenses/LICENSE.ru.txt'] as $path) {
    if ($zip->getFromName($path) !== file_get_contents("$base/$path")) {
        throw new RuntimeException("Invalid ZIP entry $path");
    }
}
$hash = hash_file('sha256', $output);
if (file_put_contents($output . '.sha256', $hash . '  ' . basename($output) . "\n") === false) {
    throw new RuntimeException('Cannot write ZIP checksum');
}
echo $package->version(), ' ', $hash, PHP_EOL;
