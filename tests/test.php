<?php
declare(strict_types=1);

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function backupCli(bool $success, string ...$args): string {
    $command = 'php ocn_backup.ocmod/system/backup.php ' . implode(' ', array_map('escapeshellarg', $args));
    exec($command . ' 2>&1', $lines, $status);
    $output = implode("\n", $lines);
    check(($status === 0) === $success, "Unexpected CLI exit $status for $args[0]: $output");
    return $output;
}

function snapshot(mysqli $db, string $schema): array {
    $db->select_db($schema);
    $tables = [];
    foreach ($db->query('SHOW TABLES')->fetch_all() as [$table]) {
        // MySQL 8.4 spells out the inherited charset after replaying SHOW CREATE.
        $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch_row()[1];
        $tables[$table] = [
            str_replace(' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', ' COLLATE utf8mb4_unicode_ci', $ddl),
            $db->query("SELECT * FROM `$table` ORDER BY id")->fetch_all(),
            $db->query("SHOW FULL COLUMNS FROM `$table`")->fetch_all()
        ];
    }
    ksort($tables);
    return $tables;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('db', 'root', '');
$db->set_charset('utf8mb4');
echo "PHP ", PHP_VERSION, " / DB ", $db->server_info, "\n";
foreach (['source', 'target', 'probe'] as $schema) {
    $db->query("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}
$db->select_db('source');
$db->query("CREATE TABLE oc_item (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(128) NOT NULL,
    payload BLOB,
    amount DECIMAL(14,2),
    KEY by_title (title)
) ENGINE=InnoDB AUTO_INCREMENT=15");
$db->query("CREATE TABLE oc_empty (id INT PRIMARY KEY) ENGINE=InnoDB");
$db->query("CREATE TABLE other_item (id INT PRIMARY KEY) ENGINE=InnoDB");
$db->query("INSERT INTO other_item VALUES (1)");
$stmt = $db->prepare('INSERT INTO oc_item (title, payload, amount) VALUES (?, ?, ?)');
$stmt->bind_param('sss', $title, $payload, $amount);
foreach ([
    ["Строка 🛒 \n'\\;\r\n", implode('', array_map('chr', range(0, 255))), '-42.50'],
    ['', '', '0.00'],
    ['NULL', null, null]
] as [$title, $payload, $amount]) {
    $stmt->execute();
}

$before = snapshot($db, 'source');
$expected = $before;
unset($expected['other_item']);
$vault = getenv('OCN_BACKUP_DIR');
check(mkdir($vault, 0700), 'Cannot create vault');
backupCli(false, 'create', 'source', '');
backupCli(false, 'create', 'source', 'absent_');
$lock = fopen("$vault/.lock", 'c');
check(flock($lock, LOCK_EX), 'Test lock failed');
backupCli(false, 'create', 'source', 'oc_');
fclose($lock);
$copy = json_decode(backupCli(true, 'create', 'source', 'oc_'), true, 512, JSON_THROW_ON_ERROR);
$id = $copy['id'];
$hash = $copy['sha256'];
check((bool)preg_match('/^[a-zA-Z0-9_-]+$/D', $id), 'Bad ID');
check((bool)preg_match('/^[a-f0-9]{64}$/D', $hash), 'Bad digest');

backupCli(false, 'restore', 'target', $id, str_repeat('0', 64));
backupCli(false, 'restore', 'target', "../vault/$id", $hash);
foreach (['manifest.json','data.sql'] as $artifact) {
    check(link("$vault/$id/$artifact", "$vault/alias"), 'Cannot create test link');
    backupCli(false, 'restore', 'target', $id, $hash);
    check(snapshot($db, 'target') === [], 'Linked artifact should fail before import');
    unlink("$vault/alias");
}
echo "PASS hardlink rejection before import\n";
symlink("$vault/$id", "$vault/" . str_repeat('a', 32));
backupCli(false, 'restore', 'target', str_repeat('a', 32), $hash);
check(snapshot($db, 'target') === [], 'Wrong digest wrote to target');
backupCli(true, 'restore', 'target', $id, $hash);
$actual = snapshot($db, 'target');
if ($actual !== $expected) {
    foreach ([$expected, $actual] as $state) {
        foreach ($state as [$ddl, $data]) {
            echo $ddl, "\n", hash('sha256', serialize($data)), "\n";
        }
    }
    throw new RuntimeException('DDL, prefix or data mismatch');
}
$db->query('INSERT INTO target.oc_empty VALUES (99)');
$changed = snapshot($db, 'target');
backupCli(false, 'restore', 'target', $id, $hash);
check(snapshot($db, 'target') === $changed, 'Modified occupied target');

check(file_put_contents("$vault/$id/data.sql", "\n-- corrupt\n", FILE_APPEND) !== false, 'Cannot corrupt dump');
backupCli(false, 'restore', 'probe', $id, $hash);
check(snapshot($db, 'probe') === [], 'Corrupt dump wrote to probe');
check(snapshot($db, 'source') === $before, 'Changed source');
backupCli(false, 'start', 'source', 'oc_', 'full');
backupCli(false, 'start', 'source', 'oc_', 'custom', 'other_item');
$job = json_decode(backupCli(true, 'start', 'source', 'oc_', 'custom', 'oc_empty'), true);
backupCli(false, 'start', 'source', 'oc_');
$step = ['step', 'source', 'oc_', $job['id']];
$staged = json_decode(backupCli(true, ...[...$step, '0']), true);
check($staged['state'] === 'verifying' && $staged['total'] === 1, 'Bad stage');
check(!is_dir("$vault/{$job['id']}"), 'Published before verification');
check(json_decode(backupCli(true, ...[...$step, '0']), true) === $staged, 'Unsafe replay');
$file = "$vault/.{$job['id']}/data.sql";
$handle = fopen($file, 'r+b');
fwrite($handle, '!');
fclose($handle);
backupCli(false, ...[...$step, '1']);
$status = json_decode(backupCli(true, 'status', 'source', 'oc_'), true);
check($status['job']['error'] === 'verify' && !file_exists($file), 'Failed stage not cleaned');
echo "PASS: duplicate job, replay, custom, staged corruption, cleanup\n";
$attempt = json_decode(backupCli(true,'start','source','oc_','custom','oc_empty'),true);
$stage = "$vault/.{$attempt['id']}";
mkdir($stage,0700);
check(symlink("$vault/absent", "$stage/manifest.json"),'Fixture link');
backupCli(false,'step','source','oc_',$attempt['id'],'0');
check(!file_exists("$vault/absent") && is_link("$stage/manifest.json")
    && !file_exists("$vault/{$attempt['id']}"), 'Unexpected write or publish');
unlink("$stage/manifest.json");
rmdir($stage);
echo "PASS dangling manifest rejected, no publication\n";
echo "PASS: DDL, rows, prefix, bad digest, occupied target, corrupt SQL, unchanged source\n";
require __DIR__ . '/sql.php';
