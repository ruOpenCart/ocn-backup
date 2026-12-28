<?php
declare(strict_types=1);
use OcnBackup\Snapshot;

if (PHP_SAPI !== 'cli') exit(1);
$base = __DIR__.'/../ocn_backup.ocmod';
require $base.'/system/library/snapshot.php';
function verifyPreview(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$mode = $argv[1] ?? '';
$path = match ($mode) {
    '--release' => __DIR__.'/../ocn_backup.ocmod.zip',
    '--candidate' => __DIR__.'/screens/1.5.0-rc.1/ocn_backup.ocmod.zip',
    '' => __DIR__.'/screens/ocn_backup.ocmod.zip',
    default => throw new InvalidArgumentException('Unknown package selection')
};
$sha = hash_file('sha256',$path);
verifyPreview(trim(file_get_contents("$path.sha256")) === "$sha  ocn_backup.ocmod.zip", 'Checksum');
$market = __DIR__.'/screens/1.3.0/ocn_backup.ocmod.zip';
if ($mode !== '--release') {
    verifyPreview(hash_file('sha256',$market) === 'dfcc0aaf137dcacac3fb7fc6fc9a0660dab123c7fee71e071996a30fcecaf3f4','Baseline 1.3.0 changed');
}
$zip = new ZipArchive;
verifyPreview($zip->open($path, ZipArchive::CHECKCONS)===true, 'Invalid archive');
$expected = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\','/',substr($file->getPathname(),strlen($base)+1));
    verifyPreview(!$file->isLink() && $file->isFile() && !preg_match('~(?:^|/)(?:\.|tests/|config\.php$)|\.(?:env|key|pem|log|bak|sql|zip)$~i',$name),'Unexpected file '.$name);
    $expected[$name]=hash_file('sha256',$file->getPathname());
}
for ($i=0;$i<$zip->numFiles;++$i) {
    $name = $zip->getNameIndex($i);
    $raw = $zip->getFromIndex($i);
    verifyPreview(isset($expected[$name]) && is_string($raw) && hash('sha256',$raw)===$expected[$name], 'Mismatch or duplicate '.$name);
    unset($expected[$name]);
}
verifyPreview(!$expected,'Incomplete package');
$meta=json_decode($zip->getFromName('install.json'),true,32,JSON_THROW_ON_ERROR);
verifyPreview($meta['code']==='ocn_backup' && $meta['version']==='1.5.0-rc.1','Unexpected candidate');
foreach (['1.1.0','1.2.0-alpha.1','1.2.0-beta.1','1.2.0-rc.1','1.2.0','1.3.0-alpha.1','1.3.0-beta.1','1.3.0-rc.1','1.3.0','1.4.0-alpha.1','1.4.0-beta.1','1.4.0-rc.1','1.4.0','1.4.1','1.5.0-alpha.1','1.5.0-beta.1'] as $from) {
    verifyPreview(in_array($from,$meta['ocn_schema']['from'],true) && Snapshot::compatible($from,$meta['version']),'Unsupported source '.$from);
    verifyPreview(!Snapshot::compatible($meta['version'],$from),'Downgrade accepted');
}
verifyPreview(!Snapshot::compatible('1.5.0-rc.2',$meta['version']),'Future writer');
printf("PASS %s %d files, SHA-256 %s, upgrade paths and package contents verified\n",$meta['version'],$zip->numFiles,$sha);
$zip->close();
