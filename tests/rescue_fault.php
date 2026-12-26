<?php
declare(strict_types=1);

// Fixture only. The isolated Compose project owns this vault, both SQL schemas and both releases.
use OcnBackup\Recovery;
use OcnBackup\Runtime;

if (PHP_SAPI !== 'cli' || getenv('OCN_CURRENT') !== '/srv/current' || getenv('OCN_DB_HOST') !== 'db'
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || getenv('OCN_RESTORE_DATABASE') !== 'probe'
    || !is_file('/tests/core.tar') || !is_dir('/handoff') || disk_total_space('/var/www/vault') !== 192.0 * 1048576) {
    exit(2);
}
define('OCN_RESCUE_LOCAL', true);
require '/opt/backup/system/guard.php';
require '/opt/backup/system/library/recovery.php';
umask(0077);
function ensureTest(bool $ok): void {
    if (!$ok) {
        throw new LogicException('Unexpected fault result');
    }
}
$journal = '/var/www/vault/.rescue.json';
$read = fn() => json_decode(file_get_contents($journal), true, 64, JSON_THROW_ON_ERROR);
$initial = $read();
$point = $argv[2] ?? '';
$mode = $argv[3] ?? '';
$args = ['accept'=>'1', 'confirm'=>'1', 'tested'=>'1'];
if ($argv[1] === 'validate') {
    $api = new Recovery();
    foreach ([['confirm'=>'0'] + $args, ['accept'=>'0'] + $args, ['tested'=>'0'] + $args] as $bad) {
        try {
            $api->run('activate', $bad);
            throw new LogicException('Missing confirmation');
        } catch (RuntimeException $error) {
            ensureTest($error->getMessage() === 'confirmation');
        }
    }
    $db = new mysqli('db','root',getenv('OCN_DB_PASSWORD'),'opencart');
    $db->query("UPDATE oc_order SET total=12 WHERE order_id=402");
    try {
        $api->run('activate', $args);
        throw new LogicException('Order drift ignored');
    } catch (RuntimeException $error) {
        ensureTest($error->getMessage() === 'orders');
    }
    $db->query("UPDATE oc_order SET total=10 WHERE order_id=402");
    echo "PASS missing confirmation, stale order review\n";
    exit;
}
if ($argv[1] === 'inject') {
    copy($journal, '/handoff/journal');
    $reached = false;
    $fault = function (string $stage) use ($point, $mode, $read, &$reached) {
        if ($stage !== $point) {
            return;
        }
        $reached = true;
        if ($mode === 'interrupt') {
            exit(86); // terminate without running the switch's catch/finally
        }
        if ($mode === 'disk') {
            $out = fopen('/var/www/vault/fixture-fill', 'xb');
            $chunk = str_repeat('x', 1048576);
            while (disk_free_space('/var/www/vault') > 4194304) {
                ensureTest(fwrite($out, $chunk) === strlen($chunk));
            }
            fclose($out);
        } elseif ($mode === 'corrupt') {
            $state = $read();
            $dir = $state['checkpointId'] ?? $state['id'];
            $path = "/var/www/vault/$dir/data.sql";
            $stream = fopen($path, 'r+b');
            $byte = fread($stream, 1);
            rewind($stream);
            fwrite($stream, '!');
            fclose($stream);
            register_shutdown_function(static function () use ($path,$byte) {
                $stream = fopen($path,'r+b');
                fwrite($stream,$byte);
                fclose($stream);
            });
        } elseif ($mode === 'mysql') {
            touch('/handoff/stop');
            for ($i=0; $i<300; $i++) {
                $socket = @fsockopen('db', 3306, $errno, $error, 1);
                if (!$socket) {
                    return;
                }
                fclose($socket);
                usleep(100000);
            }
            throw new LogicException('MySQL remained available');
        }
    };
    try {
        (new Recovery($fault))->run($point === 'rehearse' ? 'rehearse' : 'activate', $args);
        throw new LogicException('Fault ignored');
    } catch (Throwable $error) {
        if (!$reached || !match ($mode) {
            'mysql' => $error instanceof mysqli_sql_exception,
            'disk' => $error->getMessage() === 'disk',
            'corrupt' => $error->getMessage() === 'integrity',
            default => false
        }) {
            echo 'Unexpected ',get_class($error),' ', basename($error->getFile()),':',$error->getLine(),PHP_EOL;
            exit(3);
        }
        if ($mode === 'mysql') {
            touch('/handoff/detected');
        }
    }
    exit;
}
ensureTest($argv[1] === 'check');
if ($mode === 'disk') {
    unlink('/var/www/vault/fixture-fill');
}
if ($mode === 'mysql') {
    unlink('/handoff/stop');
    unlink('/handoff/detected');
}
if ($initial['phase'] === 'switching') {
    ensureTest($mode === 'interrupt' && is_file('/var/www/vault/.maintenance'));
    $http = get_headers('http://shop/');
    ensureTest(str_contains($http[0], '503'));
    (new Recovery())->run('recover');
}
clearstatcache(true);
ensureTest(realpath('/srv/current') === '/srv/initial' && !file_exists('/var/www/vault/.maintenance'));
$db = new mysqli('db','root',getenv('OCN_DB_PASSWORD'),'opencart');
ensureTest((int)$db->query('SELECT COUNT(*) FROM oc_order WHERE order_id IN (401,402)')->fetch_row()[0] === 2);
ensureTest(file_get_contents('/srv/current/storage/upload/audit.txt') === 'order-402');
ensureTest(str_contains(file_get_contents('http://shop/'), 'common-home'));
// Reset only the fixture journal between independent injections on the same tested target.
rename('/handoff/journal', $journal);
if (isset($initial['checkpointId'])) {
    Runtime::open('/srv/initial/web','db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_')->delete($initial['checkpointId']);
}
echo "PASS $point $mode original active, both orders intact\n";
