<?php
declare(strict_types=1);
use OcnBackup\{History, HistoryAuto};
use Opencart\System\Engine\{Action, Event, Registry};

if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || getenv('OCN_NOTIFY_TEST') !== 'isolated'
    || getenv('OCN_HISTORY_AUTO') !== '1' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault') exit(1);
umask(0077);
require 'admin/config.php';
foreach (['registry','event','action','controller'] as $file) require DIR_SYSTEM."engine/$file.php";
require DIR_EXTENSION.'ocn_backup/admin/controller/module/backup.php';
require DIR_EXTENSION.'ocn_backup/system/library/history_auto.php';
function checkHistory(bool $ok, string $label): void {
    if (!$ok) throw new LogicException($label);
}
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$hooks = $db->query("SELECT * FROM oc_event WHERE code='ocn_backup_history_auto'")->fetch_all(MYSQLI_ASSOC);
$vault = getenv('OCN_BACKUP_DIR');
$history = new History(getcwd(),getcwd().'/admin',$vault);
$revisions = static fn()=>$history->status()['revisions'];
$demo = 'extension/historydemo/catalog/controller/demo.php';
$rev = $revisions();
if ($argv[1] === 'removed') {
    checkHistory(!$hooks,'Events remain');
    checkHistory($rev[0]['event']['operation'] === 'uninstall' && $rev[0]['event']['stage'] === 'after','Uninstall event');
    checkHistory(!is_file($demo) && $rev[0]['deleted']>0,'No deletion');
    echo "PASS uninstall notification and hook cleanup\n";
    exit;
}
checkHistory(count($hooks)===8,'Event registration');
checkHistory(count($rev)===2,'Expected two distinct snapshots, got '.count($rev));
checkHistory($rev[1]['event']['operation']==='install' && $rev[1]['event']['stage']==='before'
    && $rev[1]['event']['code']==='historydemo' && $rev[0]['event']['stage']==='failed'
    && array_column($rev[0]['events'],'stage')===['failed','before','after'],'Installer metadata');
checkHistory(array_column($history->changes($rev[0]['id'],$rev[1]['id'])['changes'],'path')===[$demo], 'Unsafe path or missed change');
echo "PASS before, after, unchanged duplicate, failed install and credentials excluded\n";

// Replay the Kit model route with OpenCart's actual event dispatcher and a synthetic file change.
$registry = new Registry();
$registry->set('fallback_controller_extension_ocn_backup_module_backup',
    new \Opencart\Admin\Controller\Extension\OcnBackup\Module\Backup($registry));
$registry->set('user', new class {
    public function isLogged(): bool {return true;}
    public function hasPermission($a,$b): bool {return true;}
});
$event = new Event($registry);
foreach ($hooks as $hook) $event->register(substr($hook['trigger'],6),new Action($hook['action']));
$route='extension/historydemo/kit/update.apply';
$event->trigger("model/$route/before",[$route,[]]);
file_put_contents($demo,'<?php echo 2;');
$event->trigger("model/$route/after",[$route,[],null]);
$rev=$revisions();
checkHistory(count($rev)===3 && $rev[0]['event']['operation']==='update' && $rev[0]['event']['stage']==='after'
    && $rev[1]['event']['stage']==='before','Kit update');
$diff=$history->diff($rev[0]['id'],$rev[1]['id'],$demo);
checkHistory(array_column($diff['lines'],'type')===['remove','add'],'No diff');
$event->trigger("model/$route/before",[$route,[]]);
$endpoint='extension/historydemo/kit/version.endpoint';
$event->trigger("model/$endpoint/after",[$endpoint,[],null]);
checkHistory($revisions()[0]['event']['stage']==='failed','Missing update failure');
echo "PASS Kit dispatcher simulation, update diff and failure\n";
$old=$revisions();
$lock=fopen("$vault/.lock",'c');
checkHistory(flock($lock,LOCK_EX|LOCK_NB),'Lock');
HistoryAuto::record('update','after','historydemo');
fclose($lock);
putenv('OCN_HISTORY_AUTO=0');
HistoryAuto::record('update','before','historydemo');
checkHistory($old===$revisions(),'Busy or disabled hook wrote a revision');
echo "PASS disabled or busy history cannot interrupt setup\n";
