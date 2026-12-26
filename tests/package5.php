<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
function checkPackage(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

function uiKeys(string $base, string $lang): array {
    $_ = [];
    require "$base/admin/language/$lang/module/backup.php";
    $keys = array_keys(json_decode($_['backup_ui'],true,32,JSON_THROW_ON_ERROR));
    sort($keys);
    return $keys;
}

$backup = dirname(__DIR__);
$updater = $argv[1] ?? dirname($backup).'/updater';
checkPackage(is_file($updater.'/ocn_updater.ocmod/install.json'), 'Missing Updater reference');
$base = $backup.'/ocn_backup.ocmod';
$ru = uiKeys($base,'ru-ru');
checkPackage($ru===uiKeys($base,'en-gb'),'UI language mismatch');
echo 'PASS matching RU and EN keys ',count($ru),PHP_EOL;
$jobs = [[$base,$backup.'/ocn_backup.ocmod.zip'],[$updater.'/ocn_updater.ocmod',__DIR__.'/screens/updater5.zip']];
foreach ($jobs as [$root,$path]) {
    $zip = new ZipArchive();
    checkPackage($zip->open($path, ZipArchive::CHECKCONS)===true,'ZIP integrity');
    $expected = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $file) {
        checkPackage($file->isFile() && !$file->isLink(),'Unexpected source');
        $name = str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
        checkPackage((bool)preg_match('~^(?:install\.json|(?:admin|catalog|system)/[a-zA-Z0-9_/-]+\.(?:css|php|twig|json|js))$~D',$name),$name);
        $source = file_get_contents($file->getPathname());
        $expected[$name] = hash('sha256',$root===$base ? $source : str_replace("\r\n","\n",$source));
    }
    if ($root!==$base) {
        $expected['system/library/patch.php'] = '6b42a52057f1700c0dc01b82bb7fa365c32539695a724e365e328cb4f46b9c98';
        foreach (['LICENSE','LICENSE.ru.txt'] as $license) {
            $expected["system/library/licenses/$license"] = hash_file('sha256',"$updater/$license");
        }
    }
    for ($i=0; $i<$zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        checkPackage(isset($expected[$name]),'Duplicate or unexpected member');
        checkPackage($zip->getExternalAttributesIndex($i,$os,$attrs) && (($attrs>>16)&0170000)!==0120000,'Symbolic link');
        $data = $zip->getFromIndex($i);
        checkPackage(hash('sha256',$data)===$expected[$name],$name);
        if (str_ends_with($name,'.php')) PhpToken::tokenize($data,TOKEN_PARSE);
        unset($expected[$name]);
    }
    checkPackage(!$expected,'Missing members');
    echo 'PASS ',basename($path),' ',$zip->numFiles,' members, PHP syntax, SHA-256 ',hash_file('sha256',$path),PHP_EOL;
    $zip->close();
}
