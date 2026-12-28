<?php
declare(strict_types=1);

use OcnBackup\{FileProgress,Files};

if (!isset($first) || getenv('RESUME150') !== '1' || getcwd() !== '/var/www/html') exit(2);
$meter = new FileProgress(1);
verify($meter->sample(0)['eta_seconds'] === null && $meter->sample(1,'failed')['percent'] < 100,'Zero speed, failure');
target('resume150');
$path = 'web/image/catalog/resume.bin';
$dest = '/tmp/resume150/'.$path;
$request = $first + ['mode'=>'select','files'=>[$path],'resume'=>true];
$plan = runCli('plan',$request);
$apply = $request + ['confirm'=>$plan['confirm'],'tested'=>true];
$proc = proc_open([PHP_BINARY,'/package/system/backup.php','transfer','apply'],
    [['pipe','r'],['file','/dev/null','w'],['pipe','w']],$pipes);
try {
    fwrite($pipes[0],json_encode($apply,JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    while (($line = fgets($pipes[2])) !== false) {
        $sample = json_decode($line,true);
        if (($sample['bytes_done'] ?? 0) !== 1048576) continue;
        proc_terminate($proc,9);
        break;
    }
} finally {
    fclose($pipes[2]);
    proc_close($proc);
}
$size = filesize($dest);
verify($size >= 1048576 && $size < 16777216 && $sample['bytes_per_second'] > 0,'Interrupted');
putenv('OCN_TRANSFER_DIR=/tmp/release');
runCli('apply',$apply,false);
putenv('OCN_TRANSFER_DIR=/tmp/resume150');
file_put_contents('/tmp/resume150/other','other');
runCli('apply',$apply,false);
verify(file_get_contents('/tmp/resume150/other') === 'other','Foreign object');
unlink('/tmp/resume150/other');
$handle = fopen($dest,'r+b');
fwrite($handle,'X');
runCli('apply',$apply,false);
rewind($handle);
verify(fread($handle,1) === 'X','Tamper preserved');
rewind($handle);
fwrite($handle,'R');
fclose($handle);
verify(runCli('plan',$request)['verified_bytes'] === $size,'Prefix checked');
$result = runCli('apply',$apply);
verify($result['reused_bytes'] === $size && hash_file('sha256',$dest) === hash_file('sha256','image/catalog/resume.bin')
    && Files::restoreProgress(getenv('OCN_BACKUP_DIR'))['percent'] === 100,'Verified');
runCli('apply',$apply,false);
echo "PASS resume, interrupted prefix, changed target, extra file, tamper, hash, repeated apply\n";
