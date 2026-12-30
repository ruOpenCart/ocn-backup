<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || !is_file('/core.tar')
    || getenv('OCN_PROBE_DIR') !== '/var/www/autotrial' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
require 'config.php';
require DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';
function ensure5(bool $ok, string $failure): void {
    if (!$ok) throw new RuntimeException($failure);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$root = getenv('OCN_PROBE_DIR');
$vault = getenv('OCN_BACKUP_DIR');
$file = "$vault/.schedule.json";
$state = json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
$mode = $argv[1];
if ($mode === 'setup') {
    $rights = json_encode(['access'=>['extension/ocn_backup/module/backup'],
        'modify'=>array_map(fn($name)=>'extension/ocn_backup/permission/'.$name,['schedule','create','delete'])],JSON_THROW_ON_ERROR);
    $stmt = $db->prepare("INSERT INTO oc_user_group SET name='Planner', permission=?");
    $stmt->execute([$rights]);
    $group = (int)$db->insert_id;
    $db->query("INSERT INTO oc_user (username, user_group_id, password, firstname, lastname, email, image, status, date_added)
        SELECT 'planner', $group, password, firstname, lastname, email, image, 1, NOW() FROM oc_user WHERE username='admin'");
    $password = $db->real_escape_string(getenv('OCN_PROBE_PASSWORD'));
    $db->query("CREATE USER 'audit5'@'%' IDENTIFIED BY '$password'");
    $db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON `ocnprobe%`.* TO 'audit5'@'%'");
    $db->query('CREATE DATABASE ocnprobeuntouched');
    $db->query('CREATE TABLE ocnprobeuntouched.sentinel (id INT)');
}
$manifests = glob("$vault/*/manifest.json");
if ($mode !== 'setup') {
    $probe = $state['probe'];
    $expected = in_array($mode,['deny','occupied'],true) ? 'failed' : 'passed';
    ensure5($probe['duration_ms'] >= ($probe['restore_ms']??0) && $probe['duration_ms']>=0, 'Timing');
    $reason=match($mode){'deny'=>'account','occupied'=>'directory',default=>null};
    echo json_encode(array_intersect_key($probe,array_flip(['state','duration_ms','storefront','reason','restore_ms']))),PHP_EOL;
    ensure5(($probe['reason']??null)===$reason && $probe['storefront']===($reason?'not_run':'disabled'),'Diagnostics');
    ensure5($probe['state'] === $expected,'Unexpected state ' . $probe['state']);
    ensure5($db->query("SHOW DATABASES LIKE 'ocnprobe%'")->fetch_all() === [['ocnprobeuntouched']], 'Schema leak');
    $db->query('SELECT * FROM ocnprobeuntouched.sentinel');
    if ($mode === 'occupied') {
        ensure5(file_get_contents("$root/foreign") === 'untouched','Existing file changed');
        unlink("$root/foreign");
    }
    ensure5(count(scandir($root))===2,'File leak');
    if ($expected==='passed') {
        $meta = json_decode(file_get_contents("$vault/{$probe['id']}/manifest.json"),true);
        ensure5($probe['tables'] === count($meta['tables']) && $probe['tables']>100 &&
            $probe['files']===$meta['files']['count'] && $probe['files']>4000,'Wrong scope');
        echo "PASS restored {$probe['tables']} tables and {$probe['files']} files, cleanup\n";
    } else {
        ensure5($state['removed']===0 && count($manifests)>=3 && in_array('probe',array_column($state['alerts'],'code'),true),'Rotation not stopped');
        ensure5($db->query("SELECT COUNT(*) FROM oc_notification WHERE title='OCN Backup'")->fetch_row()[0]>0,'Missing alert');
        echo "PASS $mode stopped retention, temporary targets clean, notification\n";
    }
    if ($mode==='first') {
        file_put_contents('/tmp/checked',$probe['id']);
    } elseif ($mode==='skip') {
        ensure5(file_get_contents('/tmp/checked')===$probe['id'] && count($manifests)===2,'Interval ignored');
        $engine = OcnBackup\Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
        $protected = false;
        try { $engine->delete($probe['id']); } catch (RuntimeException $e) { $protected = $e->getMessage()==='last'; }
        ensure5($protected,'Tested copy not protected');
        echo "PASS interval skipped, last tested point protected from rotation and manual removal\n";
        $db->query("REVOKE INSERT ON `ocnprobe%`.* FROM 'audit5'@'%'");
        $state['probe']['at'] = time()-7*86400;
    } elseif ($mode==='deny') {
        $db->query("GRANT INSERT ON `ocnprobe%`.* TO 'audit5'@'%'");
        file_put_contents("$root/foreign",'untouched');
    } elseif ($mode==='recovered') {
        ensure5(file_get_contents('/tmp/checked')!==$probe['id'],'No new success');
        $engine = OcnBackup\Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
        $job = $engine->status()['job'];
        $job['sha256'] = str_repeat('0',64);
        try { $engine->rehearse($job); } catch (Throwable) {exit("PASS forged digest refused\n");}
        throw new Exception('Untrusted job accepted');
    }
}
$db->query("UPDATE oc_cron SET date_modified=NOW()-INTERVAL 2 MINUTE WHERE code='ocn_backup'");
$state['next']=time()-1;
file_put_contents($file,json_encode($state));
