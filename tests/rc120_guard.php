<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

const WEB = '/tmp/guard-shop';
const VAULT = '/tmp/guard-vault';
const PHOTO = WEB.'/image/catalog/same.jpg';
const SOCKET = '/var/run/mysqld/mysqld.sock';

if (PHP_SAPI !== 'cli' || getcwd() !== '/fixture' || getenv('OCN_BACKUP_DIR') !== VAULT
    || getenv('OCN_WEBROOT') !== WEB || !getenv('GUARD_PASS') || !is_file('/package/system/guard.php')
    || is_dir('/sys/class/net/eth0')) exit(2);

umask(0077);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
function checkGuard(bool $ok, string $message): void {
    if (!$ok) throw new \LogicException($message);
}

// The first INSERT fails while the unbuffered result still has unread rows.
// This function shadows PHP's writer only inside this disposable test process.
function fwrite($stream, string $data, ?int $size = null): int|false {
    if (!empty($GLOBALS['guardFault']) && str_starts_with($data, 'INSERT INTO ')) {
        $GLOBALS['guardFault'] = false;
        throw new \RuntimeException('disk');
    }
    return \fwrite($stream, $data, $size);
}

class GuardDatabase extends mysqli {
    public ?\Closure $afterSelect = null;
    public int $locks = 0;
    public int $unlocks = 0;
    public int $rollbacks = 0;
    public int $commits = 0;

    public function __construct(string $database = 'guardshop') {
        parent::__construct('localhost','root',getenv('GUARD_PASS'),$database,3306,SOCKET);
        $this->set_charset('utf8mb4');
        $this->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
        $result = parent::query($query, $result_mode);
        if (str_starts_with($query,'LOCK TABLES ')) $this->locks++;
        if ($query === 'UNLOCK TABLES') $this->unlocks++;
        if ($query === 'ROLLBACK') $this->rollbacks++;
        if ($query === 'COMMIT') $this->commits++;
        if ($this->afterSelect && $result_mode === MYSQLI_USE_RESULT && str_starts_with($query,'SELECT * FROM ')) {
            $work = $this->afterSelect;
            $this->afterSelect = null;
            $work($query);
        }
        return $result;
    }

    public function rollback(int $flags = 0, ?string $name = null): bool {
        $ok = parent::rollback($flags, $name);
        if ($ok) $this->rollbacks++;
        return $ok;
    }

    public function commit(int $flags = 0, ?string $name = null): bool {
        $ok = parent::commit($flags, $name);
        if ($ok) $this->commits++;
        return $ok;
    }
}

function runWriter(string $operation): int {
    $worker = proc_open([PHP_BINARY,'-d','zend.exception_ignore_args=1',__FILE__,$operation],[], $pipes);
    checkGuard(is_resource($worker),'Start PHP writer');
    return proc_close($worker);
}

if (isset($argv[1])) {
    require '/package/system/guard.php';
    if ($argv[1] === 'admission') exit(0);
    checkGuard($argv[1] === 'write','Unknown worker');
    $db = new GuardDatabase();
    $db->query('SET SESSION lock_wait_timeout=2, innodb_lock_wait_timeout=2');
    $oldTime = filemtime(PHOTO);
    $db->begin_transaction();
    $db->query("UPDATE oc_order SET label='new' WHERE id=1");
    $db->query("INSERT INTO oc_order (parent,label) VALUES(1,'new')");
    checkGuard(file_put_contents(PHOTO,'new') === 3 && touch(PHOTO,$oldTime),'Same-size replacement');
    $db->commit();
    // An attempted concurrent DDL must wait on the metadata locks, even though
    // the reader has not yet started fetching this second relation.
    try {
        $db->query("ALTER TABLE oc_order COMMENT='should wait'");
        throw new \LogicException('DDL not held by snapshot');
    } catch (mysqli_sql_exception $error) {
        checkGuard($error->getCode() === 1205, 'Expected metadata lock timeout');
    }
    exit(0);
}

foreach ([VAULT, WEB.'/admin', WEB.'/system/storage', WEB.'/image/catalog'] as $directory) {
    checkGuard(mkdir($directory,0700,true), 'New fixture directory');
}
require '/package/system/guard.php';
require '/package/system/library/runtime.php';

function guardEngine(GuardDatabase $db): Engine {
    return new Engine($db,VAULT,Package::current()->version(),'oc_',[WEB,WEB.'/system/storage',WEB.'/admin']);
}

function finishGuard(Engine $engine, array $job): array {
    do {
        $job = $engine->step($job['id'],$job['cursor']);
    } while (!in_array($job['state'],['done','failed'],true));
    checkGuard($job['state']==='done' && $job['consistency']==='frozen','Frozen snapshot');
    return $job;
}

function verifyGuard(GuardDatabase $source, array $job, string $schema, string $label, int $rows): void {
    $source->query("CREATE DATABASE $schema CHARACTER SET utf8mb4");
    $db = new GuardDatabase($schema);
    $dir = '/tmp/'.$schema;
    checkGuard(mkdir($dir,0700),'New restore target');
    putenv("OCN_RESTORE_DIR=$dir");
    guardEngine($db)->restore($job['id'],$job['sha256']);
    $orders = $db->query('SELECT label FROM oc_order ORDER BY id')->fetch_all();
    checkGuard($orders === array_fill(0,$rows,[$label])
        && file_get_contents("$dir/web/image/catalog/same.jpg") === $label, 'Database/file cut mismatch');
    checkGuard((int)$db->query('SELECT COUNT(*) FROM oc_batch')->fetch_row()[0] === 5000, 'Large table incomplete');
    checkGuard((int)$db->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME='oc_order'")->fetch_row()[0] === $rows+1, 'AUTO_INCREMENT from wrong point');
}

$db = new GuardDatabase();
echo 'Fixture ', $db->server_info, ' PHP ', PHP_VERSION, PHP_EOL;
$db->query('CREATE TABLE oc_batch (id INT PRIMARY KEY, payload VARBINARY(512)) ENGINE=InnoDB');
$db->query('CREATE TABLE oc_order (id INT AUTO_INCREMENT PRIMARY KEY, parent INT, label VARCHAR(32), FOREIGN KEY(parent) REFERENCES oc_batch(id)) ENGINE=InnoDB');
$db->query('CREATE TABLE oc_setting (store_id INT, '.chr(96).'key'.chr(96).' VARCHAR(64), value VARCHAR(64)) ENGINE=InnoDB');
$db->query('CREATE TABLE oc_notification (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255), text TEXT, status INT, date_added DATETIME) ENGINE=InnoDB');
for ($first=1; $first<=5000; $first+=500) {
    $rows = array_map(static fn($id) => "($id,REPEAT('x',512))", range($first,$first+499));
    $db->query('INSERT INTO oc_batch VALUES '.implode(',',$rows));
}
$db->query("INSERT INTO oc_order(parent,label) VALUES (1,'old')");
file_put_contents(PHOTO, 'old');
$mtime = filemtime(PHOTO);
$engine = guardEngine($db);
$before = $engine->start('full', [], ['gzip'=>true,'analysis'=>'json']);
$db->afterSelect = static function (string $sql) use ($before,$mtime) {
    checkGuard(str_contains($sql,'oc_batch'), 'Expected the parent relation first');
    $dir = VAULT.'/.'.$before['id'];
    checkGuard(!is_file("$dir/manifest.json") && !is_dir(VAULT.'/'.$before['id']), 'Unexpected publication');
    checkGuard(runWriter('write') === 0,'Writer did not finish before SQL dump');
    clearstatcache();
    checkGuard(filemtime(PHOTO)===$mtime && file_get_contents(PHOTO)==='new'
        && (new GuardDatabase())->query('SELECT label FROM oc_order ORDER BY id')->fetch_all()===[['new'],['new']]
        && !is_file("$dir/manifest.json"), 'Writer not committed during dump');
};
$before = finishGuard($engine,$before);
checkGuard(!$db->afterSelect && !$db->locks && $db->commits===1,'InnoDB reader transaction');
verifyGuard($db,$before,'beforecut','old',1);
echo "PASS guarded writer committed before SQL completed, pending DDL blocked, old order/file and AUTO_INCREMENT restored\n";
$after = finishGuard($engine,$engine->start('full',[],['parent'=>$before['id']]));
verifyGuard($db,$after,'aftercut','new',2);
echo "PASS next snapshot restored concurrent insert, changed row and same-size same-mtime image\n";

$failed = $engine->start('full');
$GLOBALS['guardFault'] = true;
try {
    $engine->step($failed['id'],0);
    throw new \LogicException('Expected synthetic disk failure');
} catch (\RuntimeException $e) {
    checkGuard($e->getMessage()==='disk','Unexpected fault during unbuffered fetch: '.get_class($e).' #'.$e->getCode());
}
checkGuard(!$GLOBALS['guardFault'] && $db->rollbacks===1 && (int)$db->query('SELECT 1')->fetch_row()[0]===1
    && !is_dir(VAULT.'/.'.$failed['id']) && !is_dir(VAULT.'/'.$failed['id'])
    && count($engine->status()['copies'])===2 && runWriter('admission')===0,'Rollback, cleanup or re-entry failed');
$ddl = new GuardDatabase();
$ddl->query('SET SESSION lock_wait_timeout=2');
$ddl->query("ALTER TABLE oc_order COMMENT='released'");
$retry = finishGuard($engine,$engine->start('full'));
verifyGuard($db,$retry,'retried','new',2);
echo "PASS rollback on stream fault, released metadata and writer locks, no publication, same-connection retry\n";

$db->query('CREATE TABLE oc_legacy (id INT PRIMARY KEY) ENGINE=MyISAM');
$db->query('INSERT INTO oc_legacy VALUES(42)');
$db->afterSelect = static function () use ($db) {
    checkGuard($db->locks===1 && !$db->unlocks && runWriter('admission')===75,'Mixed engine did not keep both locks');
};
$mixed = finishGuard($engine,$engine->start('full'));
checkGuard(!$db->afterSelect && $db->unlocks===1 && runWriter('admission')===0,'Mixed engine release');
verifyGuard($db,$mixed,'mixedcut','new',2);
checkGuard((int)$db->query('SELECT id FROM mixedcut.oc_legacy')->fetch_row()[0]===42,'MyISAM data');
echo "PASS MyISAM fallback, writer rejected during SQL and admitted after unlock, restored mixed snapshot\n";
$failed = $engine->start('full');
$GLOBALS['guardFault'] = true;
try {
    $engine->step($failed['id'],0);
    throw new \LogicException('Expected synthetic mixed-engine disk failure');
} catch (\RuntimeException $error) {
    checkGuard($error->getMessage()==='disk','Mixed-engine cleanup masked the fault');
}
checkGuard(!$GLOBALS['guardFault'] && $db->locks===2 && $db->unlocks===2
    && !is_dir(VAULT.'/.'.$failed['id']) && !is_dir(VAULT.'/'.$failed['id'])
    && runWriter('admission')===0,'Lost mixed-engine lock on failure');
$ddl->query('UPDATE oc_legacy SET id=43');
checkGuard((int)$db->query('SELECT id FROM oc_legacy')->fetch_row()[0]===43,'Write after failure');
echo "PASS mixed-engine exception releases SQL and application locks\n";
