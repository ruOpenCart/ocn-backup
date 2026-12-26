<?php
declare(strict_types=1);

// Offline rehearsal on a fresh shop only. No install into the live catalog.
if (PHP_SAPI !== 'cli' || getenv('OCN_WEBROOT') !== '/srv/initial/web' || getenv('OCN_DB_HOST') !== 'db') exit(1);
function ensure(bool $valid): void {
    if (!$valid) throw new RuntimeException('Unexpected test result');
}
$zip = new ZipArchive();
ensure($zip->open('/opt/current.zip') === true);
$manifest = json_decode($zip->getFromName('install.json'), true, 32, JSON_THROW_ON_ERROR);
ensure($manifest['version'] === '1.0.0');
ensure($zip->extractTo('/tmp/rc2'));
$zip->close();
ensure($zip->open('/opt/center.zip') === true && $zip->extractTo('/tmp/center'));
$center = json_decode($zip->getFromName('install.json'), true, 32, JSON_THROW_ON_ERROR);
$zip->close();
require '/tmp/center/system/library/schema.php';
require '/tmp/center/system/library/github.php';
require '/tmp/center/system/library/updater.php';
ensure(\OcnUpdater\Schema::rules('ocn_backup','1.0.0-beta.5',$manifest) === []);
ensure(\OcnUpdater\Schema::rules('ocn_backup','1.0.0-rc.1',$manifest) === []);
ensure(\OcnUpdater\Schema::rules('ocn_backup','1.0.0-rc.2',$manifest) === []);
$registered = in_array('ocn_backup', (new \OcnUpdater\Github())->codes(), true);
echo 'PASS schema, center ', $center['version'], ', registered=', (int)$registered, PHP_EOL;
require '/srv/current/web/admin/config.php';
require DIR_SYSTEM . 'library/db.php';
require DIR_SYSTEM . 'library/db/mysqli.php';
define('VERSION','4.1.0.4');
ensure((bool)preg_match("/define\('OCN_RE_VERSION', '([^']+)'\)/", file_get_contents(DIR_SYSTEM.'startup.php'), $match));
define('OCN_RE_VERSION',$match[1]);
$db = new \Opencart\System\Library\DB(DB_DRIVER,DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PORT);
$updater = new \OcnUpdater\Updater($db);
$updater->install();
function revision(array $report): string {
    return hash('sha256', serialize([
        $report['current'], $report['target'], $report['state'], $report['files'], $report['components'],
        $report['backup'], $report['can_apply'], $report['can_rollback'], array_column($report['checks'], 'ok')
    ]));
}
function callPoint(string $mode, string $revision, ?array $receipt=null, bool $ok=true): array {
    $proc = proc_open([PHP_BINARY, '/tmp/rc2/system/update.php', $mode, $revision], [['pipe','r'],['pipe','w'],['pipe','w']], $pipes);
    if ($receipt) fwrite($pipes[0], json_encode($receipt, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    ensure($status === ($ok ? 0 : 1));
    if (!$ok) {
        ensure($out === '' && trim($err) === 'OCN Backup: update point unavailable');
        return [];
    }
    ensure($err === '' && strlen($out) < 1024);
    return json_decode($out, true, 8, JSON_THROW_ON_ERROR);
}
$report = $updater->inspect();
echo 'Inspect ', $report['current'], ' state=', $report['state'], ' can_apply=', (int)$report['can_apply'], PHP_EOL;
$revision = revision($report);
$proof = callPoint('prepare', $revision);
ensure($proof['verified'] === true && $proof['profile'] === 'full' && $proof['revision'] === $revision);
ensure(callPoint('check', revision($updater->inspect()), $proof) === $proof);
callPoint('check', str_repeat('0',64), $proof, false);
callPoint('check', $revision, ['sha256'=>str_repeat('0',64)] + $proof, false);
callPoint('check', $revision, ['store'=>str_repeat('0',64)] + $proof, false);
$dir = getenv('OCN_BACKUP_DIR').'/'.$proof['id'];
ensure(is_file("$dir/files.ndjson"));
require '/tmp/rc2/system/library/runtime.php';
$engine = \OcnBackup\Runtime::open(dirname(DIR_APPLICATION),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$stamp = $engine->pointStamp($proof['id'],$proof['sha256']);
$sql = fopen("$dir/data.sql",'r+b');
$first = fread($sql,1);
rewind($sql);
fwrite($sql,chr(ord($first)^1));
fflush($sql);
ensure($stamp !== $engine->pointStamp($proof['id'],$proof['sha256']));
rewind($sql);
fwrite($sql,$first);
fclose($sql);
echo "PASS final confirmation detects SQL change after worker verification\n";
$original = file_get_contents("$dir/manifest.json");
$jobPath = getenv('OCN_BACKUP_DIR').'/job.json';
$job = file_get_contents($jobPath);
// Move only this synthetic receipt's completion time. Keep the stored digest
// and the job in sync so that the rejection exercises the time window.
foreach ([-3601, 300] as $offset) {
    $metadata = json_decode($original,true,512,JSON_THROW_ON_ERROR);
    $metadata['completed'] = gmdate('c', time()+$offset);
    $raw = json_encode($metadata,JSON_THROW_ON_ERROR);
    $hash = hash('sha256',$raw);
    file_put_contents("$dir/manifest.json",$raw);
    file_put_contents($jobPath,str_replace($proof['sha256'],$hash,$job));
    callPoint('check',$revision,['sha256'=>$hash]+$proof,false);
}
file_put_contents("$dir/manifest.json",$original);
file_put_contents($jobPath,$job);
ensure(callPoint('check',$revision,$proof) === $proof);
echo "PASS expired and future timestamps refused, valid receipt still accepted\n";
file_put_contents("$dir/files.ndjson", "\n", FILE_APPEND);
callPoint('check', $revision, $proof, false);
echo "PASS full snapshot, revision, recheck, invalid revision/store/digest/index rejected\n";
