<?php
declare(strict_types=1);
use OcnBackup\{Cloud,CloudStore,Runtime};

if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_MODE') !== 'mock' || getcwd() !== '/var/www/html'
    || getenv('OCN_BACKUP_DIR') !== '/var/www/vault' || !is_dir('/remote')) exit(1);
umask(0077);
$mode = $argv[1];
$clean = $mode === 'recover';
$lib = $clean ? '/ocn_backup.ocmod/system/library' : 'extension/ocn_backup/system/library';
foreach (['runtime','cloud','cloud_store'] as $script) require "$lib/$script.php";
require '/tests/cloud_mock.php';
function verifyCloud(bool $ok, string $label): void {
    if (!$ok) throw new LogicException($label);
}
function refused(Closure $work, string $code): void {
    try {
        $work();
    } catch (RuntimeException $e) {
        verifyCloud($e->getMessage() === $code, 'Expected ' . $code . ', got ' . $e->getMessage());
        return;
    }
    throw new LogicException('Missing rejection ' . $code);
}
if (!$clean) require 'config.php';
$engine = Runtime::open(getcwd(), $clean ? 'freshdb' : 'db', 3306, 'root', getenv('TEST_PASSWORD'),
    $clean ? 'restored' : 'opencart', 'oc_');
$key = file_get_contents('/var/www/secrets/cloud.key');
$mock = new CloudMock('/remote');
if ($mode === 'interrupt') {
    putenv('OCN_CORE_VERSION=4.1.0.4');
    $job = $engine->start('full');
    while (!in_array($job['state'], ['done','failed'])) {
        $job = $engine->step($job['id'], $job['cursor']);
    }
    verifyCloud($job['state'] === 'done', 'Full snapshot');
    file_put_contents('/kit/trusted.json', json_encode([$job['id'],$job['sha256']]));
}
[$id,$digest] = json_decode(file_get_contents('/kit/trusted.json'), true);
if ($clean) {
    verifyCloud(!$engine->status()['copies'] && !is_file('config.php'), 'Target not clean');
    $db = new mysqli('freshdb','root',getenv('TEST_PASSWORD'),'restored');
    verifyCloud($db->query('SHOW TABLES')->num_rows === 0, 'DB not empty');
}
foreach (Cloud::PROVIDERS as $provider) {
    $writes = $calls = 0;
    $http = static function ($method,$url,$headers,$body) use ($mock,$mode,$provider,&$writes,&$calls) {
        $calls++;
        if ($mode === 'resume' && $calls === 1) return [429,'',0];
        if ($mode === 'resume' && $calls === 2) return [503,'',0];
        if (strlen($body) > 1048576) {
            verifyCloud(!str_contains($body, getenv('TEST_PASSWORD')) && !str_contains($body, 'stage3-document'), 'Secret escaped');
            $writes++;
            if ($mode === 'interrupt') {
                if ($provider === 'google') return [403,'storageQuotaExceeded',0];
                if ($provider === 'dropbox') return [401,'',0];
                if ($writes > 1) return [0,'',0];
            }
        }
        $reply = $mock($method,$url,$headers,$body);
        if ($mode === 'resume' && $provider === 'google' && $writes === 1 && strlen($body)>1048576) return [0,'',0];
        return $reply;
    };
    $store = new CloudStore($provider, static fn () => 'synthetic', $http);
    $cloud = new Cloud($provider, $engine, $store, $key);
    if ($mode === 'interrupt') {
        $code = ['google'=>'quota','yandex'=>'paused','dropbox'=>'revoked'][$provider];
        refused(fn () => $cloud->run('upload',$id,$digest), $code);
        verifyCloud(!is_file("/remote/$provider/ocn-$id.end"), 'Premature commit');
        if ($provider==='yandex') verifyCloud(Cloud::status()['providers'][$provider]['offset']===4194304, 'Offset');
        echo "PASS $provider $code\n";
    } elseif ($mode === 'resume') {
        $result = $cloud->run('resume',$id,$digest);
        verifyCloud($result['count']===1 && $result['offset']===$result['bytes'] && $result['bytes']>40000000, 'Receipt');
        verifyCloud($writes === intdiv($result['bytes'],4194304) - ($provider==='yandex'?1:0) + (int)($result['bytes']%4194304>1048576), 'Retry duplicated part');
        echo "PASS $provider resume, 429, 503, readback ", $result['bytes'], " bytes\n";
    } else {
        verifyCloud($cloud->run('list')===[$id], 'Remote list');
        $file = "/remote/$provider/ocn-$id-00000000.bin";
        $original = file_get_contents($file);
        $bad = $original;
        $bad[13] = $bad[13] ^ "\x01";
        file_put_contents($file, $bad);
        try {
            refused(fn () => $cloud->run('download',$id,$digest), 'error');
            verifyCloud(!is_dir("/var/www/vault/$id"), 'Corruption published');
        } finally {
            file_put_contents($file, $original);
        }
        // Each provider imports into its own initially empty directory.
        $cloud->run('download',$id,$digest);
        verifyCloud($engine->status()['copies'][0]['sha256']===$digest, 'Imported digest');
        refused(fn () => $cloud->run('delete',$id,$digest), 'error');
        $cloud->run('delete',$id,$digest,true);
        verifyCloud(!$cloud->run('list') && !$store->inventory(), 'Orphaned remote');
        echo "PASS $provider list, tamper, download, delete\n";
        if ($provider!=='dropbox') verifyCloud(rename("/var/www/vault/$id","/var/www/vault/.checked-$provider"), 'Isolate');
    }
}
if ($clean) {
    $manifest = json_decode(file_get_contents("/var/www/vault/$id/manifest.json"), true);
    putenv('OCN_DB_DATABASE=restored');
    putenv('OCN_DB_USER=root');
    putenv('OCN_DB_HOST=freshdb');
    putenv('OCN_DB_PASSWORD=' . getenv('TEST_PASSWORD'));
    putenv('OCN_PREFIX=oc_');
    putenv('OCN_URL=http://fresh/');
    $process = proc_open([PHP_BINARY, '/ocn_backup.ocmod/system/cloud.php','rehearse',$id,$digest,'--tested'],
        [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $data = json_decode(stream_get_contents($pipes[1]), true);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verifyCloud(proc_close($process) === 0 && $data['catalog'], 'Smoke failure ' . substr(trim($error), -25));
    foreach ($manifest['tables'] as $table=>$meta) {
        if (in_array($table, ['oc_session','oc_customer_online','oc_customer_activity','oc_cart','oc_api_session'],true)) continue;
        verifyCloud((int)$db->query("SELECT COUNT(*) FROM `$table`")->fetch_row()[0]===$meta['rows'], 'Wrong count');
    }
    $dir = '/var/www/rehearsal';
    verifyCloud(file_get_contents("$dir/storage/upload/audit.txt")==='stage3-document'
        && file_get_contents("$dir/web/image/catalog/audit.png")==='stage3-original'
        && is_file("$dir/web/admin/index.php"), 'Files missing');
    echo 'PASS fresh host catalog smoke, restored ', $data['tables'], ' tables and ', $data['files'], " files\n";
}
