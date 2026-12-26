<?php
declare(strict_types=1);

use OcnBackup\Runtime;
use OcnBackup\Schedule;

// Disposable tests/shop.yaml only. Do not run this against a persistent vault.
if (PHP_SAPI !== 'cli' || getcwd() !== '/var/www/html' || getenv('OCN_BACKUP_DIR') !== '/var/www/vault'
    || !is_file('/opt/audit.php') || !is_file('/core.tar')) {
    exit(1);
}
require 'config.php';
require_once DIR_EXTENSION . 'ocn_backup/system/library/schedule.php';

function verifyMonth(bool $ok, string $reason): void {
    if (!$ok) {
        throw new LogicException($reason);
    }
}

function expectProtected(OcnBackup\Engine $engine, string $id): void {
    try {
        $engine->delete($id);
    } catch (RuntimeException $e) {
        verifyMonth($e->getMessage() === 'last' && is_file("/var/www/vault/$id/data.sql"), 'Last copy was not protected');
        return;
    }
    throw new LogicException('Deletion of last scheduled point succeeded');
}

function expectedPoints(array $history): array {
    // The newest successful point per UTC date and ISO week may be the same point.
    $days = $weeks = [];
    foreach ($history as $id => $when) {
        $days[gmdate('Y-m-d', $when)] = $id;
        $weeks[gmdate('o-W', $when)] = $id;
    }
    $ids = array_unique([...array_values(array_slice($days, -7)), ...array_values(array_slice($weeks, -4))]);
    sort($ids);
    return $ids;
}

verifyMonth(DB_HOSTNAME === 'db' && DB_DATABASE === 'opencart' && DB_PREFIX === 'oc_', 'Not the shop fixture');
$engine = Runtime::open(getcwd(), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
$notices = [];
$schedule = new Schedule($engine, static function (string $code, int $count) use (&$notices): void {
    $notices[] = [$code, $count];
});
$db = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int)DB_PORT);
$full = $engine->automatic('full');
verifyMonth(count($full) === 1 && !$engine->automatic('database'), 'Expected one full scheduled baseline only');
$fullId = array_key_first($full);
expectProtected($engine, $fullId);

$day = 86400;
$hour = 3 * 3600;
$last = intdiv(time() - $hour, $day) * $day + $hour;
$first = $last - 30 * $day;
$schedule->configure([
    'enabled' => '1', 'profile' => 'database', 'daily' => '7', 'weekly' => '4',
    'time' => '03:00', 'tested' => '1'
], $first - 60);
$schedule->tick($first - 1);
verifyMonth(!$engine->automatic('database') && $schedule->status($first - 1)['next'] === $first, 'Early launch');

$history = [];
for ($n = 0; $n <= 30; $n++) {
    if ($n === 18 || $n === 19) {
        continue; // The cron worker is offline for two days.
    }
    $now = $first + $n * $day;
    $before = $engine->automatic('database');
    if ($n === 20) {
        $late = $schedule->status($now - 1)['alerts'][0] ?? [];
        verifyMonth(($late['code'] ?? null) === 'late' && $late['count'] === 2, 'Missing pre-run delay notice');
    }
    if ($n === 21) {
        $manual = $engine->start('database');
        $schedule->tick($now);
        $schedule->tick($now + 15);
        $busy = $schedule->status($now);
        verifyMonth($engine->automatic('database') === $before && $busy['next'] === $now
            && in_array('busy', array_column($busy['alerts'], 'code'), true), 'Busy slot consumed');
        do {
            $manual = $engine->step($manual['id'], $manual['cursor']);
        } while ($manual['state'] !== 'done' && $manual['state'] !== 'failed');
        verifyMonth($manual['state'] === 'done', 'Manual job lost');
        $now += 30;
    }
    if ($n === 24) {
        $db->query('CREATE VIEW oc_month_failure AS SELECT 1 AS id');
        try {
            $schedule->tick($now);
        } finally {
            $db->query('DROP VIEW oc_month_failure');
        }
        $schedule->tick($now + 30);
        $failed = $schedule->status($now + 30);
        verifyMonth($engine->automatic('database') === $before && $failed['next'] === $now + $day
            && in_array('failed', array_column($failed['alerts'], 'code'), true), 'Failed slot retried or not reported');
        continue;
    }
    if ($n === 29) {
        // Flip one byte without changing the original length, then undo it in place.
        $path = $engine->download($manual['id']);
        $stream = fopen($path, 'r+b');
        $byte = fread($stream, 1);
        verifyMonth(strlen($byte) === 1, 'Empty manual dump');
        try {
            rewind($stream);
            verifyMonth(fwrite($stream, $byte ^ "\x01") === 1 && fflush($stream), 'Could not corrupt test dump');
            $schedule->tick($now);
            verifyMonth(in_array('rotation', array_column($schedule->status($now)['alerts'], 'code'), true),
                'Corruption did not block rotation');
            foreach ($before as $id => $timestamp) {
                verifyMonth(is_file("/var/www/vault/$id/data.sql"), 'Rotation removed data despite corruption');
            }
        } finally {
            rewind($stream);
            verifyMonth(fwrite($stream, $byte) === 1 && fclose($stream), 'Could not repair fixture dump');
        }
        $engine->download($manual['id']);
    } else {
        $schedule->tick($now);
    }

    $after = $engine->automatic('database');
    $added = array_diff_key($after, $before);
    verifyMonth(count($added) === 1, "Expected one scheduled point on day $n");
    $id = array_key_first($added);
    verifyMonth($added[$id] === $now, 'Wrong launch timestamp');
    $history[$id] = $now;
    if (!$n) {
        expectProtected($engine, $id);
    }
    if ($n === 20) {
        $alerts = array_column($schedule->status($now)['alerts'], null, 'code');
        verifyMonth(($alerts['missed']['count'] ?? 0) === 2, 'Missed days were not counted');
    }
    $schedule->tick($now);
    verifyMonth($after === $engine->automatic('database'), "Duplicate run on day $n");
    if ($n !== 29) {
        $actual = array_keys($after);
        sort($actual);
        verifyMonth($actual === expectedPoints($history), "Unexpected UTC retention on day $n");
    }
}

$state = $schedule->status($last);
verifyMonth(count($history) === 28 && $state['next'] === $last + $day
    && $state['last'] === $last && $state['kept'] === count($after), 'Month accounting failed');
verifyMonth($notices === [['missed', 2], ['busy', 1], ['failed', 1], ['rotation', 1]], 'Unexpected notifications');
verifyMonth($full === $engine->automatic('full'), 'Full scheduled point changed');
$engine->download($fullId);
$engine->download($manual['id']);
foreach ($history as $id => $when) {
    verifyMonth(is_dir("/var/www/vault/$id") === isset($after[$id]), 'Retention index and disk disagree');
}
echo 'PASS 31 UTC days, 28 scheduled database copies, ', count($after), ' retained, ',
    count($history) - count($after), ' removed, full and manual preserved, alerts: ',
    implode(', ', array_column($state['alerts'], 'code')), PHP_EOL;

$fullDigest = hash_file('sha256', "/var/www/vault/$fullId/manifest.json");
verifyMonth($engine->verifyUpdate($fullId, $fullDigest)['verified'], 'Update point validation');
try {
    $engine->verifyUpdate($fullId, str_repeat('0', 64));
    throw new LogicException('Wrong digest accepted');
} catch (RuntimeException $error) {
    verifyMonth($error->getMessage() === 'snapshot', 'Unexpected verification error');
}
$child = $engine->start('custom', ['oc_product'], ['groups' => ['images'], 'parent' => $fullId]);
while (!in_array($child['state'], ['done','failed'], true)) {
    $child = $engine->step($child['id'], $child['cursor']);
}
verifyMonth($child['state'] === 'done', 'Image delta');
$stamp = time() + 1;
$second = $engine->scheduled('full', static function () {}, $stamp);
$repeat = $engine->scheduled('full', static function () {}, $stamp);
verifyMonth($repeat['id'] === $second['id'], 'Replayed full slot');
$rotation = $engine->rotate($engine->automatic('full'), 1, 0);
verifyMonth(!$rotation['removed'] && count($rotation['kept']) === 2, 'Image parent lost');
$engine->download($child['id']);
echo "PASS update eligibility, digest rejection, repeated slot and protected image parent\n";

$target = Runtime::open(getcwd(), DB_HOSTNAME, (int)DB_PORT, getenv('OCN_RESTORE_USER'),
    getenv('OCN_RESTORE_PASSWORD'), getenv('OCN_RESTORE_DATABASE'), DB_PREFIX);
$latest = array_key_last($after);
$result = $target->restore($latest, hash_file('sha256', "/var/www/vault/$latest/manifest.json"));
$probe = new mysqli(DB_HOSTNAME, getenv('OCN_RESTORE_USER'), getenv('OCN_RESTORE_PASSWORD'), 'probe');
foreach ($result['tables'] as $name => $table) {
    verifyMonth((int)$probe->query("SELECT COUNT(*) FROM `$name`")->fetch_row()[0] === $table['rows'], 'Restore row count');
}
echo 'PASS restored latest retained point, ', count($result['tables']), " tables\n";
