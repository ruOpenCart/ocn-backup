<?php
declare(strict_types=1);

use OcnBackup\{Cloud,CloudQueue,CloudStore,Runtime};

if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_MODE') !== 'mock' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || !is_file('/tests/cloud_mock.php') || getcwd() !== '/var/www/html') exit(2);

umask(0077);
ini_set('zend.exception_ignore_args', '1');
require 'config.php';
foreach (['runtime','cloud_queue','cloud_store'] as $file) require_once "/ocn_backup.ocmod/system/library/$file.php";
require '/tests/cloud_mock.php';
function expectQueue(bool $condition, string $label): void {
    if (!$condition) throw new LogicException($label);
}
function deniedQueue(callable $operation, string $label): void {
    try {
        $operation();
    } catch (RuntimeException) {
        return;
    }
    throw new LogicException($label);
}
$open = static fn() => Runtime::open(getcwd(), 'db', 3306, 'root', getenv('TEST_PASSWORD'), 'opencart', 'oc_');
$engine = $open();
expectQueue(!$engine->status()['copies'], 'Clean disposable database fixture required');
$queue = new CloudQueue($engine);
$key = random_bytes(32);
$mock = new CloudMock('/remote');
$generation = 'legacy';
$pause = false;
$client = static function (string $provider) use ($mock, $key, &$generation, &$pause, $queue) {
    $transport = static function ($method,$url,$headers,$body) use ($mock, &$pause, $queue, $provider) {
        if ($pause && strlen($body) > 65536) {
            expectQueue($queue->status()['providers'][$provider]['job']['state'] === 'running', 'Read during I/O');
            deniedQueue(fn() => $queue->reset($provider, static fn()=>true), 'Reconnect during I/O');
            return [429,'',9];
        }
        return $mock($method,$url,$headers,$body);
    };
    return [$generation, new CloudStore($provider, static fn()=>'synthetic', $transport), $key];
};
$tick = static fn($provider) => $queue->process($provider, $client, $open);
$status = static fn($provider) => $queue->status()['providers'][$provider];
$state = static fn($provider) => array_column($status($provider)['points'], null, 'id');
$scheduled = static fn() => $engine->scheduled('database', static function () {});
$old = $scheduled();
$db = new mysqli(DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(int)DB_PORT);
$password = $db->real_escape_string(getenv('OCN_PROBE_PASSWORD'));
$db->query("CREATE USER 'audit5'@'%' IDENTIFIED BY '$password'");
$db->query("GRANT SELECT, INSERT, CREATE, DROP, REFERENCES ON `ocnprobe%`.* TO 'audit5'@'%'");
$manual = $engine->start('full');
while (!in_array($manual['state'], ['done','failed'], true)) $manual = $engine->step($manual['id'], $manual['cursor']);
$id = $manual['id'];
$digest = $manual['sha256'];
foreach (Cloud::PROVIDERS as $p) {
    expectQueue(!$status($p)['connected'] && !$status($p)['ready'], 'Offline before worker heartbeat');
    deniedQueue(fn() => $queue->enqueue($p,'list'), 'No worker');
    expectQueue($tick($p) === 'idle' && $status($p)['connected'] && $status($p)['ready'], 'Heartbeat');
    deniedQueue(fn() => $queue->enqueue($p,'delete',$id,$digest), 'No remote deletion API');
    deniedQueue(fn() => $queue->enqueue($p,'upload',$id,str_repeat('0',64)), 'Wrong local digest');
    $queue->enqueue($p, 'upload', $id, $digest);
    expectQueue($queue->pending($id), 'Pin');
    deniedQueue(fn() => $queue->enqueue($p,'upload',$id,$digest), 'Duplicate');
    deniedQueue(fn() => $engine->delete($id), 'Pinned local copy');
    expectQueue($tick($p) === 'done' && !$queue->pending($id), 'Manual upload');
    expectQueue($state($p)[$id]['trusted'] && !$state($p)[$id]['automatic'], 'Manual receipt');
    $queue->enqueue($p, 'download', $id);
    $inode = fileinode("/var/www/vault/$id");
    expectQueue($tick($p) === 'done' && fileinode("/var/www/vault/$id") === $inode
        && !glob('/var/www/vault/.cloud-check-*'), 'Verify without replacement');
    $setting = 'OCN_CLOUD_PROBE_DAYS_'.strtoupper($p);
    putenv($setting.'=1');
    $result = $tick($p);
    $probe = $status($p)['probe'];
    expectQueue($result==='done' && $probe['state']==='passed' && $probe['pinned']===$id
        && $probe['tables']===$engine->status()['copies'][0]['tables'] && $probe['files']===$engine->status()['copies'][0]['files'] && $probe['files']>4000 && $tick($p)==='idle', 'Probe '.json_encode($probe));
    putenv($setting);
    echo "PASS $p scheduled restore and cooldown\n";
    echo "PASS $p manual transfer, digest and local pins, scratch verification\n";
}
$control = '/var/www/vault/.cloud-mock-google.queue.json';
$expire = static function () use ($control) {
    $state = json_decode(file_get_contents($control),true,16,JSON_THROW_ON_ERROR);
    $state['probe']['next'] = 0;
    file_put_contents($control,json_encode($state,JSON_THROW_ON_ERROR));
};
putenv('OCN_CLOUD_PROBE_DAYS_GOOGLE=1');
$expire();
[, $store] = $client('google');
$badClient = static fn()=>['legacy',$store,random_bytes(32)];
expectQueue($queue->process('google',$badClient,$open)==='error'
    && $status('google')['probe']['state']==='failed' && $status('google')['probe']['pinned']===$id
    && !glob('/var/www/vault/.inspect-*') && $tick('google')==='idle','Wrong key and retry delay');
deniedQueue(fn()=>(new Cloud('google',$engine,$store,$key))->run('delete',$id,$digest,true),'Pinned remote delete');
$expire();
expectQueue($tick('google')==='done' && $status('google')['probe']['state']==='passed','Trial retry');
putenv('OCN_CLOUD_PROBE_DAYS_GOOGLE');
echo "PASS failed probe, last verified point retained, retry and cleanup\n";
$engine->delete($id);
$queue->enqueue('google', 'download', $id);
expectQueue($tick('google') === 'done' && $state('google')[$id]['local'], 'Publish downloaded point');
expectQueue(array_column($engine->status()['copies'], 'sha256', 'id')[$id] === $digest, 'Restore list');
deniedQueue(fn() => $queue->configure('google',true,1), 'Rotation must be confirmed');
$queue->configure('google',true,1,true);
expectQueue($tick('google') === 'idle', 'Do not backfill an existing automatic copy');
$foreign = bin2hex(random_bytes(16));
file_put_contents("/remote/google/ocn-$foreign.end", 'unknown');
$queue->enqueue('google','list');
expectQueue($tick('google') === 'done' && !$state('google')[$foreign]['trusted'], 'Foreign marker');
deniedQueue(fn() => $queue->enqueue('google','download',$foreign), 'Unknown digest');
$first = $scheduled()['id'];
expectQueue($tick('google') === 'done' && $state('google')[$first]['automatic'], 'Automatic receipt');
sleep(1);
$second = $scheduled()['id'];
expectQueue($tick('google') === 'done' && !isset($state('google')[$first]) && $state('google')[$second]['automatic']
    && is_file("/remote/google/ocn-$foreign.end") && is_file("/remote/google/ocn-$id.end")
    && !is_file("/remote/google/ocn-$first.end"), 'Retain manual, foreign and newest automatic');
echo "PASS import, inventory, consent, scheduling, scoped rotation\n";
$queue->enqueue('google','list');
deniedQueue(fn() => $queue->reset('google', static function () { throw new RuntimeException('exchange'); }), 'Failed reconnect');
expectQueue($status('google')['enabled'] && $status('google')['job']['pending'] === 1, 'Failed exchange preserved settings');
$generation = bin2hex(random_bytes(16));
expectQueue($tick('google') === 'idle' && !$status('google')['enabled'] && !$state('google'), 'Generation invalidation');
$queue->enqueue('google','list');
expectQueue($tick('google') === 'done' && !$state('google')[$second]['automatic'], 'Never reclaim previous automatic ownership');
$queue->reset('google', static fn()=>true);
expectQueue(!$status('google')['connected'] && !$state('google'), 'Reset');
$generation = 'legacy';
$pause = true;
$queue->enqueue('dropbox','upload',$first);
expectQueue($tick('dropbox') === 'queued' && $status('dropbox')['job']['error'] === 'paused', 'Pause and retry');
$pause = false;
// Advance only the isolated fixture's deadline instead of sleeping through a cron minute.
$file = '/var/www/vault/.cloud-mock-dropbox.queue.json';
$fixture = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
expectQueue($fixture['tasks'][0]['due'] > time(), 'Retry deadline');
$fixture['tasks'][0]['due'] = time();
file_put_contents($file, json_encode($fixture, JSON_THROW_ON_ERROR));
expectQueue($tick('dropbox') === 'done' && isset($state('dropbox')[$first]), 'Resume');
echo "PASS account isolation, failed exchange, generation switch, pause and resume\n";

$queue->enqueue('dropbox','download',$id);
$fragment = "/remote/dropbox/ocn-$id-00000000.bin";
$stream = fopen($fragment, 'r+b');
$old = fread($stream, 1);
rewind($stream);
fwrite($stream, $old ^ "\x01");
fclose($stream);
expectQueue($tick('dropbox') === 'error' && $state('dropbox')[$id]['local'] && !glob('/var/www/vault/.cloud-check-*'),
    'Tamper rejected without replacing local snapshot');
echo "PASS tamper rejection and scratch cleanup\n";

// A verified write must succeed even if the provider stops responding immediately
// after reading back its commit marker.
$queue->enqueue('yandex', 'upload', $second);
$committed = false;
$transport = static function ($method,$url,$headers,$body) use ($mock,$second,&$committed) {
    if ($committed) return [503,'',9];
    $reply = $mock($method,$url,$headers,$body);
    $marker = "/remote/yandex/ocn-$second.end";
    if (is_file($marker) && $reply[1] === file_get_contents($marker)) $committed = true;
    return $reply;
};
$store = new CloudStore('yandex', static fn()=>'synthetic', $transport);
expectQueue($queue->process('yandex', static fn()=>[$generation,$store,$key], $open) === 'done'
    && $committed && $state('yandex')[$second]['trusted'] && !$queue->pending($second)
    && Cloud::status()['providers']['yandex']['count'] === 2, 'No retry after verified marker');
echo "PASS verified marker survives immediate provider outage\n";

$queue->configure('yandex', true, 1, true);
$queue->enqueue('yandex', 'download', $second);
$offline = static fn() => $queue->process('yandex', static fn()=>null, $open);
expectQueue($queue->pending($second) && $offline() === 'error' && !$queue->pending($second)
    && !$status('yandex')['enabled'] && !$status('yandex')['connected'] && !$state('yandex')
    && $status('yandex')['job']['error'] === 'revoked', 'Revocation releases queue and settings');
$log = $queue->status()['log'];
expectQueue($offline() === 'offline' && $queue->status()['log'] === $log
    && is_file("/remote/yandex/ocn-$second.end") && is_dir("/var/www/vault/$second"), 'No repeated error or deletion');
echo "PASS removed grant releases pending copies and stops retries\n";
