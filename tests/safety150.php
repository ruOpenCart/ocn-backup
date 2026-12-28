<?php
declare(strict_types=1);

namespace OcnBackup;

if (PHP_SAPI !== 'cli' || getenv('OCN_ENTITY_TEST') !== 'disposable' || getenv('OCN_BACKUP_DIR') !== '/vault') exit(2);
ini_set('zend.exception_ignore_args', '1');
mysqli_report(MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR);
define('DIR_CATALOG', '/tmp/web/catalog/');
define('DIR_APPLICATION', '/tmp/web/admin/');
define('DB_HOSTNAME', 'db');
define('DB_PORT', 3306);
define('DB_DATABASE', 'shop');
define('DB_USERNAME', 'root');
define('DB_PASSWORD', getenv('OCN_ENTITY_PASSWORD'));
define('DB_PREFIX', 'oc_');
const CONFIRM = 'TESTED_BACKED_UP_OFFLINE';

function expect(bool $ok, string $test): void {
    if (!$ok) throw new \RuntimeException($test);
}

// The namespace hook only schedules the fault. The engine reads the actual
// free space, uses its own live connection and executes its normal SQL dump.
function disk_free_space(string $path): float|false {
    global $fault;
    if ($fault && in_array(Snapshot::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
        $action = $fault;
        $fault = null;
        echo "capture:$action\n";
        if ($action === 'disk') {
            expect(\disk_total_space('/vault') <= 33554432, 'tmpfs limit');
            file_put_contents('/vault/pad', str_repeat('x', 20971520));
            expect(\disk_free_space($path) < 16777216, 'reserve breached');
        } elseif ($action === 'database') {
            $observer = new \mysqli('db', 'root', DB_PASSWORD);
            $sessions = $observer->query("SELECT ID FROM information_schema.PROCESSLIST WHERE DB='shop' AND USER='root'")->fetch_all();
            expect(count($sessions) === 1, 'single snapshot connection');
            $observer->query('KILL CONNECTION ' . (int)$sessions[0][0]);
        } elseif ($action === 'timeout') {
            set_time_limit(1);
            $end = hrtime(true) + 5000000000;
            while (hrtime(true) < $end) {}
            throw new \RuntimeException('PHP timer did not fire');
        }
    }
    return \disk_free_space($path);
}

function plan(): string {
    $plan = Entity::admin('category', 3, null, '');
    expect($plan['state'] === 'ready', 'preview ' . implode(',', $plan['blockers']));
    return $plan['digest'];
}

require '/module/system/library/runtime.php';
require '/module/system/library/entity.php';
$fault = $argv[1] ?? null;
if ($fault) {
    require '/module/system/guard.php';
    $digest = plan();
    try {
        Entity::admin('category', 3, $digest, CONFIRM);
    } catch (\Throwable $error) {
        if ($argv[1] === 'disk' && $error->getMessage() === 'disk') exit(10);
        if ($argv[1] === 'database' && $error instanceof \mysqli_sql_exception && in_array($error->getCode(), [2006,2013], true)) exit(11);
        throw $error;
    }
    throw new \RuntimeException('unexpected apply');
}

$db = new \mysqli('db', 'root', DB_PASSWORD);
$db->query('CREATE DATABASE shop');
$db->query('CREATE DATABASE trial');
$db->query("CREATE USER 'recover'@'%' IDENTIFIED BY '" . $db->real_escape_string(DB_PASSWORD) . "'");
$db->query("GRANT SELECT ON trial.* TO 'recover'@'%'");
$db->query("GRANT SELECT,INSERT,DELETE ON shop.* TO 'recover'@'%'");
$schema = [
    'category'=>'category_id INT PRIMARY KEY, parent_id INT',
    'category_path'=>'category_id INT PRIMARY KEY, path_id INT, level INT',
    'category_description'=>'category_id INT PRIMARY KEY, name VARCHAR(80)',
    'category_filter'=>'category_id INT PRIMARY KEY',
    'category_to_layout'=>'category_id INT PRIMARY KEY',
    'category_to_store'=>'category_id INT PRIMARY KEY',
    'seo_url'=>'seo_url_id INT PRIMARY KEY, `key` VARCHAR(20), `value` VARCHAR(20)',
    'setting'=>'store_id INT PRIMARY KEY, `key` VARCHAR(30), `value` VARCHAR(10)'
];
foreach ($schema as $table => $columns) {
    $db->query("CREATE TABLE shop.oc_$table ($columns) ENGINE=InnoDB CHARSET=utf8mb4");
    $db->query("CREATE TABLE trial.oc_$table LIKE shop.oc_$table");
}
$db->query("INSERT INTO shop.oc_setting VALUES (0,'config_maintenance','1')");
$db->query('INSERT INTO shop.oc_category VALUES (9,0)');
$db->query('INSERT INTO trial.oc_category VALUES (3,0)');
$db->query('INSERT INTO trial.oc_category_path VALUES (3,3,0)');
$db->query("INSERT INTO trial.oc_category_description VALUES (3,'Фото')");
foreach (['admin','catalog','image','system/storage'] as $dir) mkdir("/tmp/web/$dir", 0700, true);
file_put_contents('/tmp/web/index.php', '<?php // fixture');
$read = function () use ($db, $schema): array {
    $rows = [];
    foreach ($schema as $table => $_) {
        $rows[$table] = $db->query("SELECT * FROM shop.oc_$table ORDER BY 1")->fetch_all();
    }
    return $rows;
};
$initial = $read();
echo 'PHP ' . PHP_VERSION . ', DB ' . $db->server_info . "\n";
foreach (['disk'=>10,'database'=>11,'timeout'=>255] as $case => $code) {
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, $case],
        [1=>['pipe','w'], 2=>['redirect',1]], $pipes);
    $log = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($proc) === $code && str_contains($log, "capture:$case"), "$case $log");
    $job = json_decode(file_get_contents('/vault/job.json'), true, 64, JSON_THROW_ON_ERROR);
    expect($job['profile'] === 'full' && !is_dir('/vault/'.$job['id']) && $read() === $initial, "$case changed target");
    if ($case === 'timeout') {
        expect(str_contains($log, 'Maximum execution time') && $job['state'] === 'running' && $job['cursor'] === 0, $log);
    } else {
        expect($job['state'] === 'failed' && $job['error'] === $case && !is_dir('/vault/.'.$job['id']), "$case job");
    }
    if ($case === 'disk') unlink('/vault/pad');
    echo "PASS $case during capture, unchanged target\n";
}

require '/module/system/guard.php';
$engine = Runtime::open('/tmp/web', 'db', 3306, 'root', DB_PASSWORD, 'shop', 'oc_');
for ($steps = 0; $steps < 20 && $job['state'] !== 'done'; $steps++) {
    $job = $engine->step($job['id'], $job['cursor']);
}
expect($job['state'] === 'done' && $read() === $initial, 'resume snapshot only');
echo "PASS resumed snapshot without applying category\n";

$digest = plan();
$result = Entity::admin('category', 3, $digest, CONFIRM);
$applied = $read();
expect($result['state'] === 'applied' && count($applied['category']) === 2
    && $applied['category_description'] === [['3','Фото']] && $applied['category_path'] === [['3','3','0']], 'apply');
$checkpoint = $result['checkpoint'];
expect($checkpoint['id'] !== $job['id'], 'fresh checkpoint');
$receipt = $result['receipt'] + ['checkpoint'=>$checkpoint];
$path = '/vault/'.$checkpoint['id'].'/data.sql';
$sql = file_get_contents($path);
file_put_contents($path, chr(ord($sql[0]) ^ 1) . substr($sql, 1));
try {
    Entity::admin('category', 3, $digest, CONFIRM, $receipt);
    throw new \RuntimeException('undo accepted corruption');
} catch (\RuntimeException $error) {
    expect($error->getMessage() === 'snapshot' && $read() === $applied, 'corrupt SQL undo refusal');
}
echo "PASS applied category, corrupt checkpoint blocked undo\n";
file_put_contents($path, $sql);
$undo = Entity::admin('category', 3, $digest, CONFIRM, $receipt);
expect($undo['state'] === 'undone' && $read() === $initial, 'undo');
echo "PASS intact checkpoint allowed undo, original rows restored\n";
