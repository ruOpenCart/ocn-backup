<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$dir = dirname(__DIR__,2) . '/updater/ocn_updater.ocmod/';
$old = new ZipArchive();
$zip = new ZipArchive();
$path = __DIR__ . '/screens/updater5.zip';
$base = dirname(__DIR__,2).'/updater/dist/ocn_updater.ocmod.zip';
if ($old->open($base) !== true ||
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Archive');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\','/',substr($file->getPathname(),strlen($dir)));
    if ($file->isLink() || !preg_match('~^(install\.json|(?:admin|system|catalog)/[a-z0-9_/-]+\.(?:php|js|twig|json|css))$~D',$name)) throw new RuntimeException($name);
    $data = str_replace("\r\n","\n",file_get_contents($file->getPathname()));
    if (str_ends_with($name,'.php')) PhpToken::tokenize($data,TOKEN_PARSE);
    if (!$zip->addFromString($name,$data)) throw new RuntimeException($name);
}
foreach (['patch.php','licenses/LICENSE','licenses/LICENSE.ru.txt'] as $suffix) {
    $name = 'system/library/'.$suffix;
    $data = $old->getFromName($name);
    if ($suffix==='patch.php' && hash('sha256',$data)!=='6b42a52057f1700c0dc01b82bb7fa365c32539695a724e365e328cb4f46b9c98') throw new RuntimeException('Unexpected patch');
    if (!$data || !$zip->addFromString($name,$data)) throw new RuntimeException($name);
}
$old->close();
if (!$zip->close()) throw new RuntimeException('Write failed');
echo "Updater test ZIP ", hash_file('sha256',$path), PHP_EOL;
