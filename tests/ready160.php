<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Schedule};
if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_BACKUP_DIR')!=='/var/www/vault'||!getenv('ACCEPT_CASE'))exit(2);
umask(0077);
ini_set('zend.exception_ignore_args','1');
$root='/var/www/html';
putenv("OCN_WEBROOT=$root");
putenv('OCN_CORE_VERSION=4.1.0.4');
putenv('OCN_PROBE_DIR=/tmp/readytrial');
require "$root/extension/ocn_backup/system/library/schedule.php";
require "$root/config.php";
$engine=Runtime::open($root,'db',3306,'root',getenv('TEST_PASSWORD'),'opencart','oc_');
$pw=getenv('TEST_PASSWORD').'trial160';
putenv("OCN_PROBE_PASSWORD=$pw");
putenv('OCN_PROBE_USER=readytrial');
$first=$argv[1]==='passed';
if ($first) {
    mkdir('/tmp/readytrial',0700);
    $db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
    $db->query("CREATE USER 'readytrial'@'%' IDENTIFIED BY '$pw'");
    $db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON \x60ocnprobe%\x60.* TO 'readytrial'@'%'");
} else {
    // A separate DB host cannot satisfy the offline storefront isolation policy.
    putenv('OCN_PROBE_STOREFRONT=1');
}
$schedule=new Schedule($engine);
$before=$schedule->status()['last_passed']['full']??null;
$due=time()-($first?120:0);
$schedule->configure(['enabled'=>'1','tested'=>'1','profile'=>'full','time'=>gmdate('H:i',$due),
    'daily'=>'7','weekly'=>'4','probe_days'=>'1'],$due-70);
$schedule->tick();
$state=(new Schedule($engine))->status();
$p=$state['probe'];
if ($p['state']!==$argv[1]) throw new LogicException('unexpected '.($p['reason']??$p['state']));
$last=$state['last_passed']['full'];
if ($first ? $last!==$p : ($before!==$last || $last['id']===$p['id'] || $p['reason']!=='isolation')) throw new LogicException('wrong evidence');
echo "PASS {$p['state']} {$p['storefront']}, last success {$last['tables']} tables {$last['files']} files {$last['duration_ms']} ms\n";
