<?php
declare(strict_types=1);

// Run only in the disposable replacement container after tests/cloud.php recover.
if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_MODE') !== 'mock'
    || getenv('OCN_RESTORE_DIR') !== '/var/www/rehearsal' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(2);
function checkLoss(bool $pass, string $label): void {
    if (!$pass) throw new RuntimeException($label);
}
[$id, $digest] = json_decode(file_get_contents('/kit/trusted.json'), true, 8, JSON_THROW_ON_ERROR);
checkLoss((bool)preg_match('/^[a-f0-9]{32}$/D',$id), 'Bad ID');
$dir = "/var/www/vault/$id";
$target = '/var/www/rehearsal';
$manifest = file_get_contents("$dir/manifest.json");
checkLoss(hash_equals($digest, hash('sha256', $manifest)), 'Manifest mismatch');
$files = json_decode($manifest,true,512,JSON_THROW_ON_ERROR)['files'];
$index = "$dir/files.ndjson";
checkLoss(hash_file('sha256',$index) === $files['index']['sha256'], 'Index mismatch');
$stream = fopen($index,'rb');
$count = $configs = 0;
while (($line = fgets($stream)) !== false) {
    [$name, $entry] = json_decode($line,true,8,JSON_THROW_ON_ERROR);
    $path = "$target/$name";
    checkLoss($entry['source'] === $id && realpath($path) === $path && is_file($path) && stat($path)['nlink'] === 1, 'Bad restored object');
    if (in_array($name, ['web/config.php','web/admin/config.php'],true)) {
        $text = file_get_contents($path);
        checkLoss(str_contains($text,"define('DB_HOSTNAME', 'freshdb');")
            && str_contains($text,"define('DB_DATABASE', 'restored');")
            && (fileperms($path) & 0777) === 0600, 'Unexpected regenerated configuration');
        $configs++;
    } else {
        checkLoss(hash_file('sha256',$path) === $entry['sha256'], 'Different restored file');
        $count++;
    }
}
checkLoss(feof($stream) && $configs === 2 && $count > 1000 && $count + $configs === $files['count'], 'Incomplete restore');
fclose($stream);
echo "PASS $count SHA-256 checks and $configs regenerated configurations\n";

$process = proc_open([PHP_BINARY, '-S', '127.0.0.1:8778','-t', "$target/web"],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,"$target/web");
checkLoss(is_resource($process), 'HTTP server');
try {
    $end = microtime(true) + 5;
    while (!($socket = @fsockopen('127.0.0.1',8778,$errno,$error,1))) {
        checkLoss(microtime(true) < $end, 'HTTP startup timeout');
        usleep(50000);
    }
    fclose($socket);
    foreach (['/'=>'common-home','/admin/index.php?route=common/login'=>'login_token='] as $page=>$marker) {
        $curl = curl_init("http://127.0.0.1:8778$page");
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Host: fresh']]);
        $body = curl_exec($curl);
        checkLoss(curl_getinfo($curl,CURLINFO_HTTP_CODE) === 200 && is_string($body)
            && str_contains($body,$marker) && str_contains($body,'</html>'), "HTTP smoke $page");
    }
    echo "PASS restored storefront and administrator login over HTTP\n";
} finally {
    proc_terminate($process);
    proc_close($process);
}
