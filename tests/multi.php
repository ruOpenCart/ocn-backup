<?php
declare(strict_types=1);

use OcnBackup\Runtime;

function verifyMulti(bool $ok, string $where): void {
    if (!$ok) throw new RuntimeException($where);
}

$mode = $argv[2] ?? '';
$gib = (int)($argv[1] ?? 0);
verifyMulti(in_array($gib,[2,4],true),'Invalid size');
$vault = getenv('OCN_BACKUP_DIR');
if (PHP_SAPI !== 'cli' || PHP_INT_SIZE < 8 || getenv('OCN_MULTI_FIXTURE') !== 'isolated'
    || getenv('OCN_WEBROOT') !== '/srv/initial/web' || getenv('OCN_STORAGE') !== '/srv/initial/storage'
    || getenv('OCN_RESTORE_DIR') !== '/srv/rehearsal' || getenv('OCN_RESTORE_DATABASE') !== 'probe'
    || $vault !== ($mode === 'low' ? '/var/www/vault' : '/srv/multi-vault')) exit(2);
require '/opt/backup/system/library/runtime.php';
umask(0077);
$path = 'storage/upload/multi.bin';
$src = "/srv/initial/$path";
$bytes = $gib*1073741824 + 37;
$target = '/srv/rehearsal';
$root = getenv('OCN_DB_PASSWORD');
$start = hrtime(true);
$open = static fn() => Runtime::open('/srv/initial/web','db',3306,'root',$root,'opencart','oc_');
switch ($mode) {
    case 'low':
        // Inject a new document after the estimate. Only the disposable 192 MiB vault is constrained.
        $free = disk_free_space($vault);
        verifyMulti($free > 0 && $free <= 192*1048576, 'Expected tmpfs');
        $engine = $open();
        $job = $engine->start('full');
        $file = fopen($src, 'xb');
        verifyMulti($file !== false && ftruncate($file, 192*1048576), 'Test file');
        fclose($file);
        try {
            $engine->step($job['id'], 0);
            throw new LogicException('Unexpected success');
        } catch (RuntimeException $error) {
            verifyMulti($error->getMessage()==='disk', 'Expected disk refusal');
        }
        $state = $engine->status();
        verifyMulti($state['job']['error']==='disk' && !$state['copies']
            && !file_exists("$vault/.{$job['id']}") && !file_exists("$vault/{$job['id']}"), 'Incomplete cleanup');
        verifyMulti(unlink($src), 'Fixture cleanup');
        break;
    case 'seed':
        $free = disk_free_space('/srv');
        printf("PHP %s DB %s free %.2f GiB\n", PHP_VERSION, (new mysqli('db','root',$root))->server_info, $free/1073741824);
        verifyMulti($free > (4*$gib+2)*1073741824, 'Insufficient fixture space');
        $file = fopen($src, 'xb');
        $hash = hash_init('sha256');
        // Physically write every block, including a suffix beyond the 2 or 4 GiB boundary.
        for ($i=0; $i<$gib*1024; $i++) {
            $chunk = pack('N',$i).random_bytes(1048572);
            verifyMulti(fwrite($file, $chunk) === 1048576, 'Partial block');
            hash_update($hash, $chunk);
        }
        $tail = random_bytes(37);
        hash_update($hash, $tail);
        verifyMulti(fwrite($file, $tail)===37 && fsync($file) && fclose($file), 'Partial tail');
        verifyMulti(filesize($src)===$bytes && file_put_contents('/handoff/hash',hash_final($hash))===64, 'Source size or hash');
        break;
    case 'backup':
        $engine = $open();
        $job = $engine->start('full', [], ['gzip'=>true]);
        do {
            $job = $engine->step($job['id'],$job['cursor']);
        } while ($job['state']==='verifying');
        verifyMulti($job['state']==='done' && $job['bytes'] > $bytes && $job['consistency']==='frozen', 'Full backup');
        $meta = json_encode([$job['id'],$job['sha256']], JSON_THROW_ON_ERROR);
        verifyMulti(file_put_contents('/handoff/meta',$meta)===strlen($meta), 'Cannot persist metadata');
        printf("bytes %d steps %d\n",$job['bytes'],$job['cursor']);
        break;
    case 'restore':
        [$id,$digest] = json_decode(file_get_contents('/handoff/meta'),true,8,JSON_THROW_ON_ERROR);
        $engine = Runtime::open('/srv/initial/web','db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe','oc_');
        $out = $engine->restore($id,$digest);
        printf("tables %d files %d\n",count($out['tables']),$out['files']);
        break;
    case 'audit':
        [$id,$digest] = json_decode(file_get_contents('/handoff/meta'),true,8,JSON_THROW_ON_ERROR);
        $hash = file_get_contents('/handoff/hash');
        foreach ([$src,"$vault/$id/files/".hash('sha256',$path),"$target/$path"] as $name) {
            verifyMulti(filesize($name)===$bytes && hash_file('sha256',$name)===$hash, 'File audit');
        }
        $db = new mysqli('db','trial',getenv('OCN_RESTORE_PASSWORD'),'probe');
        verifyMulti((int)$db->query('SELECT COUNT(*) FROM oc_order WHERE order_id=401')->fetch_row()[0]===1, 'Restored order');
        echo "source, stored and restored SHA-256 $hash ($bytes bytes), order 401\n";
        break;
    default:
        exit(2);
}
printf("PASS %s %.2fs peak %.1f MiB\n",$mode,(hrtime(true)-$start)/1e9,memory_get_peak_usage(true)/1048576);
