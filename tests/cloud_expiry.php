<?php
declare(strict_types=1);

// Run as www-data in a fresh tests/shop.yaml + tests/cloud.yaml project (internal network).
use OcnBackup\{CloudHttp,CloudOAuth,CloudQueue,CloudStore,Runtime,Schedule};

if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_MODE') !== 'mock' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || getenv('OCN_CLOUD_DIR') !== '/var/www/secrets' || getcwd() !== '/var/www/html') exit(2);
umask(0077);
ini_set('zend.exception_ignore_args', '1');
require 'config.php';
foreach (['schedule','cloud_queue','cloud_http','cloud_oauth','cloud_store'] as $file) {
    require_once "/ocn_backup.ocmod/system/library/$file.php";
}
require '/tests/cloud_mock.php';
function assertExpiry(bool $ok, string $message): void {
    if (!$ok) throw new LogicException($message);
}
$open = static fn() => Runtime::open(getcwd(), 'db', 3306, 'root', getenv('TEST_PASSWORD'), 'opencart', 'oc_');
$engine = $open();
$db = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
$db->set_charset('utf8mb4');
$alerts = static fn() => $db->query("SELECT title,text FROM oc_notification WHERE status=0 AND title LIKE 'OCN Backup%'")->fetch_all(MYSQLI_ASSOC);
$directory = getenv('OCN_CLOUD_DIR');
assertExpiry(!$engine->status()['copies'] && !glob("$directory/google*.json") && !glob('/remote/google/*'), 'Clean test required');
$queue = new CloudQueue($engine);
$schedule = new Schedule($engine);
$key = random_bytes(32);
$mock = new CloudMock('/remote');
$config = ['client_id'=>bin2hex(random_bytes(8)), 'client_secret'=>bin2hex(random_bytes(16)),
    'redirect_uri'=>'http://localhost:4387/callback'];
file_put_contents("$directory/google.json", json_encode($config, JSON_THROW_ON_ERROR));
$session = "$directory/google.oauth.json";
$grant = bin2hex(random_bytes(32));
$httpStatus = 200;
$calls = 0;
$parse = new ReflectionMethod(CloudHttp::class, 'oauthResult');
$post = static function ($url,$headers,$form) use (&$httpStatus,&$calls,$parse,$grant) {
    $refresh = $form['grant_type'] === 'refresh_token';
    if ($refresh) {
        $calls++;
        assertExpiry($form['refresh_token'] === $grant, 'Correct refresh token');
    }
    $body = $httpStatus === 200 ? ['access_token'=>'synthetic','expires_in'=>3600]
        : ['error'=>'invalid_grant','error_description'=>$grant];
    if (!$refresh && $httpStatus === 200) $body['refresh_token'] = $grant;
    return $parse->invoke(null, $httpStatus, json_encode($body, JSON_THROW_ON_ERROR));
};
$oauth = new CloudOAuth('google', $directory, $post);
$connect = static function (bool $again) use ($oauth) {
    parse_str(parse_url($oauth->authorize($again), PHP_URL_QUERY), $params);
    $oauth->exchange(bin2hex(random_bytes(8)), $params['state'], $again);
};
$connect(false);
$expire = static function () use ($session) {
    $data = json_decode(file_get_contents($session), true, 8, JSON_THROW_ON_ERROR);
    $data['renew_at'] = time() - 1;
    $data['access_token'] = 'expired';
    file_put_contents($session, json_encode($data, JSON_THROW_ON_ERROR));
};
$client = static function () use ($directory,$post,$mock,$key) {
    $worker = new CloudOAuth('google', $directory, $post);
    return [$worker->generation(), new CloudStore('google', $worker->token(...), $mock(...)), $key, $worker->needsReconnect(...)];
};
$tick = static fn() => $queue->process('google', $client, $open);
$status = static fn() => $queue->status()['providers']['google'];
assertExpiry($tick() === 'idle' && !$calls, 'No network on idle');
$expire();
$queue->enqueue('google','list');
assertExpiry($tick() === 'done' && $calls === 1 && !$oauth->needsReconnect(), 'Expired access renewed');
$queue->enqueue('google','list');
assertExpiry($tick() === 'done' && $calls === 1, 'Reuse valid access');
echo "PASS expired access, refresh and token reuse\n";

$queue->configure('google', true, 1, true);
$next = $schedule->configure(['enabled'=>'1','profile'=>'database','time'=>'00:00','tested'=>'1',
    'daily'=>'2','weekly'=>'0'])['next'];
$day = static function () use ($engine,$schedule,&$next) {
    $before = $engine->automatic('database');
    $schedule->tick($next - 1);
    assertExpiry($engine->automatic('database') === $before, 'No early point');
    $result = $schedule->tick($next);
    $schedule->tick($next);
    $after = array_diff_key($engine->automatic('database'), $before);
    assertExpiry(count($after) === 1 && $result['last'] === $next && $result['next'] === $next + 86400, 'One point per slot');
    $next = $result['next'];
    return array_key_first($after);
};
$first = $day();
assertExpiry($tick() === 'done' && is_file("/remote/google/ocn-$first.end"), 'First scheduled upload');
$second = $day();
$expire();
foreach ([0,429,503] as $attempt=>$httpStatus) {
    assertExpiry($tick() === 'queued' && $status()['job']['error'] === 'paused' && $status()['connected']
        && !$status()['reauthorize'] && $queue->pending($second) && is_file("/remote/google/ocn-$first.end")
        && !is_file("/remote/google/ocn-$second.end"), 'Transient fault does not revoke, publish or rotate');
    $file = '/var/www/vault/.cloud-mock-google.queue.json';
    $fixture = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    $delay = $fixture['tasks'][0]['due'] - $fixture['job']['at'];
    assertExpiry(abs($delay - 60 * (1 << $attempt)) <= 1, 'Bounded backoff');
    $fixture['tasks'][0]['due'] = 0;
    file_put_contents($file, json_encode($fixture, JSON_THROW_ON_ERROR));
}
$httpStatus = 200;
assertExpiry($tick() === 'done' && is_file("/remote/google/ocn-$second.end") && !is_file("/remote/google/ocn-$first.end")
    && $status()['points'][0]['automatic'], 'Retried scheduled upload and rotation');
echo "PASS schedule, timeout/429/503 retries, no premature rotation, keep newest\n";
assertExpiry(!$alerts(), 'No alert during bounded retries');
$third = $day();
$expire();
$httpStatus = 400;
assertExpiry($tick() === 'error' && $status()['job']['error'] === 'revoked' && !$status()['connected']
    && $status()['reauthorize'] && !$queue->pending($third) && $oauth->connected() && $oauth->needsReconnect(),
    'Invalid grant requires reconnect, releases old pins');
assertExpiry(is_file("/remote/google/ocn-$second.end") && !is_file("/remote/google/ocn-$third.end")
    && is_dir("/var/www/vault/$third") && !is_dir("/var/www/vault/$first"), 'Keep cloud and rotate local independently');
$before = $calls;
$log = $queue->status()['log'];
assertExpiry($tick() === 'offline' && $calls === $before && $queue->status()['log'] === $log,
    'No retries or duplicate alerts on invalid grant');
assertExpiry(!str_contains(json_encode($queue->status(), JSON_THROW_ON_ERROR), $grant), 'No credentials in status');
$messages = $alerts();
assertExpiry(count($messages) === 1 && str_contains($messages[0]['title'], 'Google Drive')
    && !str_contains($messages[0]['text'], $grant), 'One safe cloud notification');
$engine->notifyFailure('upload', 'revoked', 'google');
assertExpiry(count($alerts()) === 1, 'Deduplicate unread failure');
$db->query("UPDATE oc_notification SET status=1 WHERE title LIKE 'OCN Backup%'");
$engine->notifyFailure('upload', 'revoked', 'google');
assertExpiry(count($alerts()) === 1, 'Notify again after reading');
foreach ([true,false] as $ru) {
    $sample = OcnBackup\BackupAlert::message('create', 'disk', '', $ru);
    assertExpiry(str_contains($sample[1], $ru ? 'место' : 'space'), 'Localized disk hint');
    assertExpiry(!str_contains(implode('', OcnBackup\BackupAlert::message($grant, $grant, $grant, $ru)), $grant), 'Allowlist only');
}
echo "PASS safe bilingual notifications, retries, deduplication and read status\n";
$httpStatus = 200;
$queue->reset('google', static fn() => $connect(true));
assertExpiry($tick() === 'idle' && $status()['connected'] && !$status()['reauthorize'] && !$status()['enabled']
    && !$status()['points'] && !is_file("/remote/google/ocn-$third.end"), 'Reconnected without resubmitting');
echo "PASS invalid_grant, local retention, account isolation and reconnect\n";
$manual = $engine->start('database');
$manual = $engine->step($manual['id'], 0);
$stage = '/var/www/vault/.' . $manual['id'] . '/data.sql';
assertExpiry(is_file($stage), 'Dedicated staged database');
file_put_contents($stage, 'test corruption', FILE_APPEND);
try {
    $engine->step($manual['id'], $manual['cursor']);
    throw new LogicException('Corruption was accepted');
} catch (RuntimeException) {
    assertExpiry($engine->status()['job']['state'] === 'failed' && count($alerts()) === 2, 'Manual failure alert');
}
echo "PASS manual backup integrity failure and native notification\n";
