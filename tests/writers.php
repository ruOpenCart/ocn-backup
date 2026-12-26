<?php
declare(strict_types=1);

use OcnBackup\Writers;

$guard = __DIR__ . '/../ocn_backup.ocmod/system/guard.php';
putenv('OCN_WRITERS_GUARDED=1');
require $guard;

function worker(string $code) {
    global $guard;
    return proc_open([PHP_BINARY, '-r', 'require ' . var_export($guard, true) . ';' . $code], [], $pipes);
}

$active = worker('touch("/tmp/active"); usleep(400000); touch("/tmp/finished");');
for ($i = 0; !file_exists('/tmp/active') && $i < 100; $i++) {
    usleep(10000);
}
try {
    Writers::pause(static function () {
        if (!file_exists('/tmp/finished') || proc_close(worker('touch("/tmp/late");')) !== 75 || file_exists('/tmp/late')) {
            throw new LogicException('Writer overlap');
        }
        throw new RuntimeException('Simulated failure');
    });
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'Simulated failure') {
        throw $e;
    }
}
if (proc_close($active) !== 0 || proc_close(worker('touch("/tmp/resumed");')) !== 0 || !file_exists('/tmp/resumed')) {
    throw new LogicException('Writers not resumed');
}
echo "PASS writer drain, rejected new worker, unlock on failure\n";

// A request admitted before the freeze completes its write AFTER the pre-copy.
require __DIR__ . '/../ocn_backup.ocmod/system/library/runtime.php';
mkdir('/tmp/shop/admin', 0700, true);
mkdir('/tmp/shop/system/storage', 0700, true);
file_put_contents('/tmp/shop/index.php', 'old');
$engine = \OcnBackup\Runtime::open('/tmp/shop','db',3306,'root','','source','oc_');
$job = $engine->start('full');
$writer = worker(<<<'PHP'
$gate = fopen(getenv('OCN_BACKUP_DIR').'/.admission', 'r');
touch('/tmp/ready');
for ($i=0; $i<500; ++$i) {
    if (!flock($gate, LOCK_SH | LOCK_NB)) {
        file_put_contents('/tmp/shop/index.php', 'new');
        exit(0);
    }
    flock($gate, LOCK_UN);
    usleep(10000);
}
exit(1);
PHP);
for ($i=0; $i<200 && !file_exists('/tmp/ready'); ++$i) usleep(10000);
try {
    $engine->step($job['id'], 0);
    throw new LogicException('Expected drift rejection');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'files') throw $error;
}
$vault = getenv('OCN_BACKUP_DIR');
if (proc_close($writer)!==0 || file_exists("$vault/{$job['id']}") || file_exists("$vault/.{$job['id']}")) {
    throw new LogicException('Incomplete cleanup after file drift');
}
$retry = $engine->start('full');
do {
    $retry = $engine->step($retry['id'], $retry['cursor']);
} while ($retry['state']==='verifying');
if ($retry['state']!=='done' || file_get_contents("$vault/{$retry['id']}/files/".hash('sha256','web/index.php'))!=='new') {
    throw new LogicException('Retry did not capture current content');
}
echo "PASS rejected changes during pre-copy, clean retry captured new data\n";
