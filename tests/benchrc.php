<?php
declare(strict_types=1);

// Independent reader for the 100,000 image fixture, without loading the Backup runtime.
$start = microtime(true);
if (PHP_SAPI !== 'cli' || getenv('OCN_LARGE_TEST') !== 'isolated' || getenv('OCN_BACKUP_DIR') !== '/srv/large-vault') exit(2);
[$id, $digest] = json_decode(file_get_contents('/handoff/meta'), true, 8, JSON_THROW_ON_ERROR);
if (!preg_match('/^[a-f0-9]{32}$/D',$id)) exit(2);
$dir = "/srv/large-vault/$id";
$raw = file_get_contents("$dir/manifest.json");
$meta = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
$files = $meta['files'];
$path = "$dir/files.ndjson";
if (isset($files['entries']) || !hash_equals($digest, hash('sha256',$raw))
    || $files['index']['bytes'] !== filesize($path)
    || !hash_equals($files['index']['sha256'], hash_file('sha256',$path))) {
    throw new RuntimeException('Index mismatch');
}
$stream = fopen($path,'rb');
$bitmap = str_repeat("\0",100000);
$count = $images = $bytes = 0;
while (($line = fgets($stream,65537)) !== false) {
    [$name,$entry] = json_decode($line,true,8,JSON_THROW_ON_ERROR);
    if ($entry['source'] !== $id) throw new RuntimeException('Unexpected parent');
    $count++;
    $pathOnDisk = '/srv/rehearsal/'.$name;
    if (is_link($pathOnDisk) || !is_file($pathOnDisk) || filesize($pathOnDisk)!==$entry['bytes']) {
        throw new RuntimeException('Missing or invalid restored object');
    }
    if ($entry['bytes'] === 3172) {
        $data = file_get_contents($pathOnDisk);
        $restored = hash('sha256',$data);
    } else {
        $restored = hash_file('sha256',$pathOnDisk);
    }
    if (!hash_equals($entry['sha256'],$restored)) throw new RuntimeException('Restored hash mismatch');
    $bytes += $entry['bytes'];
    if (preg_match('~^web/image/catalog/load/(\d+)/(\d+)\.png$~D',$name,$match)) {
        $n = (int)$match[2];
        if ($n >= 100000 || intdiv($n,500) !== (int)$match[1] || $bitmap[$n] !== "\0"
            || $entry['group'] !== 'images' || $entry['bytes'] !== 3172) {
            throw new RuntimeException('Invalid gallery row');
        }
        $bitmap[$n] = "\1";
        $images++;
        $pixels = gzuncompress(substr($data,41,-16));
        if (strlen($pixels)!==3104 || substr($pixels,0,4)!==pack('N',$n)
            || substr($data,0,8)!=="\x89PNG\r\n\x1a\n"
            || substr($data,16,8)!==pack('NN',32,32)
            || substr($data,-16,4)!==pack('N',crc32(substr($data,37,-16)))) {
            throw new RuntimeException('Unexpected PNG encoding or ID');
        }
        if (!($images%100000)) echo "verified $images PNG\n";
    }
}
if (!feof($stream) || $images !== 100000 || $count !== $files['count'] || $bytes !== $files['bytes']) {
    throw new RuntimeException('Incomplete index');
}
fclose($stream);
printf("PASS index %d entries, %d distinct PNG, manifest %d B, index %d B, PHP peak %.1f MiB\n",
    $count,$images,strlen($raw),filesize($path),memory_get_peak_usage(true)/1048576);
printf("PASS %d restored hashes, PNG IDs and IDAT checks, %.2fs\n",$count,microtime(true)-$start);
