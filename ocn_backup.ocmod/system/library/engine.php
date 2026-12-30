<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/snapshot.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/control_file.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/retention.php';
require_once __DIR__ . '/recycle.php';
require_once __DIR__ . '/probe.php';
require_once __DIR__ . '/backup_alert.php';

require_once __DIR__ . '/background.php';
require_once __DIR__ . '/restore_history.php';
require_once __DIR__ . '/file_restore.php';

final class Engine {
    use Background, FileRestore;
    use Retention;
    use Recycle;
    use Probe;

    private const RESERVE = 16777216;
    private Snapshot $snapshot;

    public function __construct(private mysqli $db, private string $vault, private string $version, private string $prefix, private array $roots = []) {
        $this->requireTrue(realpath($vault) === $vault && is_dir($vault) && !(fileperms($vault) & 0077));
        $this->snapshot = new Snapshot($db, $vault, $version);
    }

    public function notifyFailure(string $action, string $reason, string $provider = ''): void {
        BackupAlert::send($this->db, $this->prefix, $action, $reason, $provider);
    }

    private static function limitOption(string $key, int $max): int {
        $raw = getenv($key);
        if ($raw === false || $raw === '') return 0;
        if (!preg_match('/^(0|[1-9][0-9]{0,3})$/D', $raw) || (int)$raw > $max) {
            throw new RuntimeException('config');
        }
        return (int)$raw;
    }

    private function effective(string $key,int $max,string $field): int {
        require_once __DIR__.'/destinations.php';
        $value=Destinations::limits($this->vault)[$field];
        $this->requireTrue(is_int($value) && $value>=0 && $value<=$max,'config');
        return max($value,self::limitOption($key,$max));
    }

    public function health(): array {
        $free = disk_free_space($this->vault);
        try {
            $days = $this->effective('OCN_MIN_HOLD_DAYS',365,'hold');
            $pause = $this->effective('OCN_WORKER_PAUSE_MS',2000,'pause');
        } catch (RuntimeException) {
            $days = $pause = null;
        }
        return [
            'config'=>$days !== null,
            'writable'=>is_writable($this->vault),
            'space'=>$free !== false && $free > self::RESERVE,
            'guard'=>$this->guarded(),
            'sodium'=>extension_loaded('sodium'),
            'curl'=>extension_loaded('curl'),
            'zip'=>class_exists(\ZipArchive::class),
            'hold_days'=>$days,
            'pause_ms'=>$pause
        ];
    }

    private function requireTrue(bool $ok, string $code = 'snapshot'): void {
        if (!$ok) {
            throw new RuntimeException($code);
        }
    }

    private function validateId(string $id): void {
        $this->requireTrue((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
    }

    private function locked(callable $work): mixed {
        $path = "$this->vault/.lock";
        $lock = ControlFile::open($path, 'c');
        try {
            $this->requireTrue(flock($lock, LOCK_EX | LOCK_NB), 'busy');
            return $work();
        } finally {
            fclose($lock);
        }
    }

    // Hold the locks through the entire version recheck and file switch.
    public function whileIdle(callable $update): void {
        require_once __DIR__ . '/cloud.php';
        $this->locked(function () use ($update) {
            $names = ['.vault', '.dispatch', '.destinations', '.schedule', '.update-point.json', '.console', '.rescue'];
            foreach (['mock', 'live'] as $mode) {
                foreach (Cloud::PROVIDERS as $provider) {
                    $names[] = ".cloud-$mode-$provider";
                    $names[] = ".cloud-$mode-$provider.queue";
                }
            }
            $locks = [];
            try {
                foreach ($names as $name) {
                    $lock = ControlFile::open("$this->vault/$name.lock", 'c');
                    $locks[] = $lock;
                    $this->requireTrue(flock($lock, LOCK_EX | LOCK_NB), 'busy');
                }
                $job = $this->load('job.json');
                $this->requireTrue($job === null || in_array($job['state'] ?? '', ['done','failed'], true), 'busy');
                $point = $this->load('.update-point.json');
                $this->requireTrue(!(($point['state'] ?? '') === 'queued' && $point['created'] > time()-3600)
                    && !(($point['state'] ?? '') === 'ready' && strtotime($point['receipt']['expires']) > time()), 'busy');
                $rescue = $this->load('.rescue.json');
                $this->requireTrue(!file_exists("$this->vault/.maintenance")
                    && ($rescue['phase'] ?? '') !== 'switching', 'busy');
                $update();
            } finally {
                foreach ($locks as $held) fclose($held);
            }
        });
    }

    // Readers see a complete state even while an unbuffered query owns the connection.
    private function save(string $file, array $data): void {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $tmp = "$this->vault/.$file.tmp";
        if (is_file($tmp)) {
            $this->requireTrue(unlink($tmp));
        }
        $stream = fopen($tmp, 'xb');
        try {
            $this->requireTrue(fwrite($stream, $json) === strlen($json) && fsync($stream), 'disk');
        } finally {
            fclose($stream);
        }
        $this->requireTrue(rename($tmp, "$this->vault/$file"), 'disk');
    }

    private function load(string $file): ?array {
        $path = "$this->vault/$file";
        $this->requireTrue(!is_link($path));
        if (!is_file($path)) {
            return null;
        }
        $this->requireTrue(Snapshot::regularFile($path));
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function log(string $id, string $action, string $result = 'ok'): void {
        $log = $this->load('log.json') ?? [];
        array_unshift($log, compact('id', 'action', 'result') + ['time' => gmdate('c')]);
        $this->save('log.json', array_slice($log, 0, 100));
    }

    private function files(): Files {
        return new Files($this->roots[0], $this->roots[1], $this->roots[2], $this->vault);
    }

    private function options(string $profile, array $input): array {
        $code = ['core', 'extensions', 'themes', 'languages', 'configs'];
        $full = [...$code, 'documents', 'images'];
        $groups = match ($profile) {
            'full' => $full,
            'update' => $code,
            'custom' => array_values(array_unique($input['groups'] ?? [])),
            default => []
        };
        $this->requireTrue(!array_diff($groups, [...$full, 'logs']));
        $parent = $input['parent'] ?? '';
        if ($parent !== '') {
            $this->validateId($parent);
            $this->requireTrue((bool)array_intersect($groups, array_keys($this->metadata($parent)['files']['groups'] ?? [])));
        }
        $structure = (bool)($input['structure'] ?? true);
        $data = (bool)($input['data'] ?? true);
        $gzip = (bool)($input['gzip'] ?? false);
        $analysis = $input['analysis'] ?? 'none';
        $this->requireTrue(in_array($analysis, ['none','csv','json'], true));
        return compact('groups', 'parent', 'structure', 'data', 'gzip', 'analysis');
    }

    private function guarded(): bool {
        return class_exists(Writers::class, false) && Writers::active($this->vault);
    }

    public function preview(string $profile, array $selection = [], array $input = []): array {
        $this->requireTrue(in_array($profile, ['database', 'custom', 'update', 'full'], true));
        $this->requireTrue((bool)preg_match('/^[a-zA-Z0-9_]+$/D', $this->prefix));
        $tables = [];
        $bytes = $count = 0;
        $consistency = 'innodb-data-only';
        $supported = true;
        foreach ($this->db->query('SHOW TABLE STATUS') as $row) {
            $name = $row['Name'];
            if (!str_starts_with($name, $this->prefix)) {
                continue;
            }
            $engine = $row['Engine'] ?? 'VIEW';
            $selected = $profile !== 'custom' || in_array($name, $selection, true);
            $size = (int)$row['Data_length'];
            $suffix = substr($name, strlen($this->prefix));
            $group = match (true) {
                (bool)preg_match('/^(order|return|subscription|voucher|coupon)(_|$)/', $suffix) => 'orders',
                (bool)preg_match('/^(product|category|attribute|option|filter|manufacturer|review|download)(_|$)/', $suffix) => 'catalog',
                (bool)preg_match('/^(customer|address|cart|affiliate)(_|$)/', $suffix) => 'customers',
                default => 'other'
            };
            $tables[] = compact('name', 'engine', 'selected', 'group') + ['bytes' => $size];
            if ($selected) {
                $count++;
                $bytes += $size;
                if ($engine !== 'InnoDB') {
                    $consistency = 'partial';
                }
                if (!in_array($engine, ['MyISAM', 'InnoDB'], true) || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                    $supported = false;
                }
            }
        }
        $options = $this->options($profile, $input);
        $guarded = $this->guarded();
        $files = ['count' => 0, 'bytes' => 0, 'groups' => []];
        if ($options['groups']) {
            if ($guarded) {
                $files = $this->files()->preview($options['groups']);
            }
            $consistency = $guarded ? 'frozen' : 'partial';
        }
        $free = disk_free_space($this->vault);
        $required = $bytes * (2 + (int)$options['gzip'] * 2 + ($options['analysis'] !== 'none' ? 3 : 0));
        $required += $files['bytes'] + self::RESERVE;
        $bytes += $files['bytes'];
        $runnable = $supported && $count && $free > $required && (!$options['groups'] || $guarded)
            && ($profile !== 'custom' || count($selection) === $count)
            && ($options['data'] || $options['structure']) && ($options['data'] || $options['analysis'] === 'none')
            && (!in_array($profile, ['full','update'], true) || ($options['data'] && $options['structure']));
        return compact('profile', 'tables', 'bytes', 'free', 'consistency', 'runnable', 'files', 'guarded') + $options;
    }

    private function checkpoint(array &$job): array {
        $job['heartbeat'] = gmdate('c');
        $this->save('job.json', $job);
        return $job;
    }

    private function source(): string {
        $identity = $this->db->query('SELECT DATABASE(), @@hostname, @@port')->fetch_row();
        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public function start(string $profile, array $selection = [], array $input = []): array {
        try {
            return $this->begin($profile, $selection, $input, null);
        } catch (Throwable $error) {
            if ($error instanceof \mysqli_sql_exception || in_array($error->getMessage(), ['disk','I/O'], true)) {
                $this->notifyFailure('create', $error instanceof \mysqli_sql_exception ? 'database' : $error->getMessage());
            }
            throw $error;
        }
    }

    public function startPoint(string $ticket): array {
        $this->validateId($ticket);
        return $this->begin('full', [], [], null, $ticket);
    }

    private function begin(string $profile, array $selection, array $input, ?int $automatic, ?string $ticket = null, bool $background = false, ?string $safety = null): array {
        return $this->locked(function () use ($profile, $selection, $input, $automatic, $ticket, $background, $safety) {
            $previous = $this->load('job.json');
            if ($ticket !== null && ($previous['point_ticket'] ?? null) === $ticket) {
                $this->requireTrue($previous['prefix'] === $this->prefix && $previous['source'] === $this->source());
                return $previous;
            }
            if ($automatic !== null && ($previous['automatic'] ?? null) === $automatic
                && $previous['profile'] === $profile && $previous['state'] !== 'failed') {
                $this->requireTrue($previous['prefix'] === $this->prefix && $previous['source'] === $this->source());
                if ($previous['state'] === 'done') {
                    $entry = $this->load('.automatic.json')[$previous['id']] ?? null;
                    $this->requireTrue($entry && $entry['timestamp'] === $automatic);
                    $this->verifiedPoint($previous['id'], $entry);
                }
                return $previous;
            }
            $this->requireTrue(!$previous || in_array($previous['state'], ['done', 'failed'], true), 'busy');
            if ($automatic!==null && $profile==='full') {
                $input['parent']=$this->automaticParent($input['chain_span']??1);
            }
            $plan = $this->preview($profile, $selection, $input);
            $this->requireTrue($plan['runnable']);
            $engines = [];
            foreach ($plan['tables'] as $table) {
                if ($table['selected']) {
                    $engines[$table['name']] = $table['engine'];
                }
            }
            $id = bin2hex(random_bytes(16));
            $job = compact('id', 'profile', 'engines') + $this->options($profile, $input) + [
                'skipRows' => [$this->prefix . 'session'],
                'core' => defined('VERSION') ? VERSION : (getenv('OCN_CORE_VERSION') ?: 'unknown'),
                'prefix' => $this->prefix, 'source' => $this->source(), 'consistency' => $plan['consistency'],
                'cursor' => 0, 'state' => 'pending', 'processed' => 0, 'total' => count($engines),
                'bytes' => 0, 'verified' => 0
            ];
            if ($job['parent']!=='') {
                $base=$this->metadata($job['parent']);
                $this->requireTrue($base['prefix']===$this->prefix && Snapshot::compatible($base['package'],$this->version));
                $job['parent_digest']=$base['sha256'];
            }
            if ($ticket !== null) {
                $job['point_ticket'] = $ticket;
                $job['files_total'] = $plan['files']['count'] ?? 0;
            }
            if ($automatic !== null) {
                $job['automatic'] = $automatic;
                if ($job['consistency'] === 'partial') {
                    $job['consistency'] = 'frozen';
                }
            }
            if ($background) {
                if ($safety !== null) {
                    $this->requireTrue($profile === 'full' && $job['consistency'] === 'frozen');
                    $job['safety'] = $safety;
                }
                $job['background'] = true;
                $job['binding'] = $this->binding();
                $job['files_total'] = $plan['files']['count'] ?? 0;
            }
            $this->log($id, 'start');
            return $this->checkpoint($job);
        });
    }

    private function clearStage(string $id, bool $retainObjects = false, bool $retainSql = false): void {
        $stage = "$this->vault/.$id";
        clearstatcache(true);
        $this->requireTrue(!is_link($stage));
        if (is_dir($stage)) {
            $this->requireTrue(realpath($stage) === $stage);
            if (!$retainObjects && is_dir("$stage/files")) {
                $this->files()->remove($id);
            }
            foreach (['data.sql', 'manifest.json', 'files.ndjson', 'data.sql.gz', 'analysis.csv', 'analysis.json'] as $file) {
                if ($retainSql && $file === 'data.sql') continue;
                $path = "$stage/$file";
                $this->requireTrue(!is_link($path));
                if (file_exists($path)) {
                    $this->requireTrue(Snapshot::regularFile($path) && unlink($path));
                }
            }
            if (!$retainObjects && !$retainSql) $this->requireTrue(rmdir($stage));
        }
    }

    private function metadata(string $id, bool $staged = false): array {
        $dir = $this->vault . '/' . ($staged ? '.' : '') . $id;
        foreach (['manifest.json', 'data.sql'] as $file) {
            $this->requireTrue(Snapshot::regularFile("$dir/$file"));
        }
        $raw = file_get_contents("$dir/manifest.json");
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->requireTrue($meta['format'] === 1 && $meta['id'] === $id && $meta['bytes'] === filesize("$dir/data.sql"));
        $meta['sha256'] = hash('sha256', $raw);
        return $meta;
    }

    // The limited INSERT account cannot prove the absence of hidden triggers.
    // Check the store connection separately while the restore session pins the tables.
    public function assertEntityTriggers(array $tables): void {
        $schema = $this->db->query('SELECT DATABASE()')->fetch_row()[0];
        $this->requireTrue((bool)preg_match('/^[A-Za-z0-9_]+$/D', $schema), 'metadata');
        $visible = false;
        foreach ($this->db->query('SHOW GRANTS')->fetch_all() as [$grant]) {
            $this->requireTrue(!preg_match('/^REVOKE /i', $grant), 'metadata');
            if (!preg_match('/^GRANT ([A-Z_ ,]+) ON (\*\.\*|`[a-zA-Z0-9_]+`\.\*) TO /i', $grant, $m)) continue;
            if ($m[2] !== '*.*' && $m[2] !== "`$schema`.*") continue;
            if ($m[1] === 'ALL PRIVILEGES' || in_array('TRIGGER', array_map('trim', explode(',', $m[1])), true)) {
                $visible = true;
            }
        }
        $this->requireTrue($visible, 'metadata');
        foreach ($this->db->query('SHOW TRIGGERS') as $trigger) {
            $this->requireTrue(!in_array($trigger['Table'], $tables, true), 'trigger');
        }
    }

    // Called under whileIdle's vault lock. Never trust a client-supplied path.
    public function assertTestedPoint(string $id,string $digest): void {
        $trial=$this->load('.last-restore.json');
        $this->requireTrue(($trial['state']??'')==='passed' && $trial['id']===$id
            && hash_equals($trial['sha256'],$digest) && $trial['at']<=time() && $trial['at']>=time()-86400);
        $this->assertSafetyCopy($id,$digest);
    }

    public function assertSafetyCopy(string $id, string $digest): void {
        $this->validateId($id);
        $meta = $this->metadata($id);
        $this->requireTrue(isset($this->holds()[$id]) && hash_equals($digest, $meta['sha256'])
            && $meta['prefix'] === $this->prefix && $meta['profile'] === 'full' && $meta['consistency'] === 'frozen'
            && hash_equals($meta['sql_sha256'], hash_file('sha256', "$this->vault/$id/data.sql")));
        $this->files()->verify($id, $meta['files'], false);
    }

    public function step(string $id, int $cursor, ?string $ticket = null): array {
        return $this->advance($id, $cursor, $ticket, false);
    }

    private function advance(string $id, int $cursor, ?string $ticket, bool $background): array {
        $this->validateId($id);
        return $this->locked(function () use ($id, $cursor, $ticket, $background) {
            $job = $this->load('job.json');
            $this->requireTrue(!empty($job['background']) === $background);
            if ($background) {
                $this->requireTrue($job['binding'] === $this->binding());
            }
            $this->requireTrue($job && $job['id'] === $id && $job['prefix'] === $this->prefix
                && ($job['point_ticket'] ?? null) === $ticket
                && $cursor >= 0 && $cursor <= $job['cursor']);
            if ($cursor < $job['cursor'] || in_array($job['state'], ['done', 'failed'], true)) {
                return $job;
            }
            $this->requireTrue($job['source'] === $this->source());
            try {
                if ($cursor === 0) {
                    // After an interrupted transaction no row cursor is trustworthy.
                    $restart = $job['state'] === 'running';
                    $resume = $background && $restart ? ($job['sql_progress']['confirmed_bytes'] ?? $job['resume_sql'] ?? 0) : 0;
                    $this->clearStage($id, !empty($job['groups']) && $restart, $resume > 0);
                    unset($job['sql_progress']);
                    if ($resume > 0) $job['resume_sql'] = $resume;
                    unset($job['files_processed'], $job['reused_bytes'], $job['file_progress']);
                    $job['state'] = 'running';
                    $progress = function (int $processed, int $bytes, ?array $range = null) use (&$job) {
                        if ($range !== null) {
                            $job['sql_progress'] = $range;
                            unset($job['resume_sql']);
                        }
                        $this->requireTrue(disk_free_space($this->vault) > self::RESERVE, 'disk');
                        $job['processed'] = $processed;
                        $job['bytes'] = $bytes;
                        $this->checkpoint($job);
                    };
                    $progress(0, 0);
                    $job['sha256'] = $this->capture($job, $progress, function (int $count, int $reused, array $current = []) use (&$job) {
                        $job['file_progress'] = $current;
                        $job['files_processed'] = $count;
                        $job['reused_bytes'] = $reused;
                        $this->checkpoint($job);
                    });
                    $job['state'] = 'verifying';
                } else {
                    $this->verifyBlock($job);
                }
            } catch (Throwable $error) {
                $job['state'] = 'failed';
                $job['error'] = match (true) {
                    $error->getMessage() === 'disk' => 'disk',
                    $error instanceof \mysqli_sql_exception => 'database',
                    $cursor > 0 => 'verify',
                    default => 'snapshot'
                };
                if (!isset($job['automatic'])) $this->notifyFailure('create', $job['error']);
                try {
                    $this->clearStage($id);
                } finally {
                    $this->checkpoint($job);
                    $this->log($id, 'create', 'error');
                }
                throw $error;
            }
            $job['cursor']++;
            $this->checkpoint($job);
            if ($job['state'] === 'done') {
                if ($background) $this->recordUsage();
                $this->log($id, 'create');
                require_once __DIR__ . '/notify.php';
                Notify::signal('completed', 'ok');
            }
            return $job;
        });
    }

    // Files::capture verifies the file chain. Check the SQL and sidecars too,
    // including a parent that changed while the worker was waiting.
    private function verifyAncestors(string $id, string $expected): void {
        $seen=[];
        $index=$this->load('.automatic.json')??[];
        while ($id!=='') {
            $this->validateId($id);
            $this->requireTrue(!isset($seen[$id]) && count($seen)<127);
            $seen[$id]=true;
            $meta=$this->metadata($id);
            $dir=$this->vault.'/'.$id;
            $this->requireTrue($meta['prefix']===$this->prefix && hash_equals($expected,$meta['sha256'])
                && (!isset($index[$id]) || hash_equals($index[$id]['sha256'],$meta['sha256']))
                && hash_equals($meta['sql_sha256'],hash_file('sha256',"$dir/data.sql")));
            Snapshot::verifyExtras($dir,$meta);
            $id=$meta['files']['parent']??'';
            $expected=$meta['files']['parent_sha256']??'';
        }
    }

    private function capture(array $job, callable $progress, callable $fileProgress): string {
        if (!$job['groups']) {
            if (isset($job['automatic']) && $job['consistency'] === 'frozen') {
                $job['locked'] = true;
                return $this->snapshot->stage($job, $progress, fn(callable $dump) => $this->readLocked($job, $dump));
            }
            return $this->snapshot->stage($job, $progress);
        }
        $this->requireTrue($this->guarded());
        // Recheck all file hashes before pinning the database view. The optional
        // quiet scan must be repeated under the barrier after any admission.
        $files = $this->files();
        $stage = "$this->vault/.{$job['id']}";
        $this->requireTrue((is_dir($stage) || mkdir($stage,0700)) && realpath($stage) === $stage && !(fileperms($stage) & 0077));
        if ($job['parent']!=='') $this->verifyAncestors($job['parent'],$job['parent_digest']);
        $job['file_manifest'] = $files->capture($job['id'], $job['groups'], $job['parent'], $fileProgress);
        if ($job['parent']!=='') $this->requireTrue(hash_equals($job['parent_digest'],$job['file_manifest']['parent_sha256']));
        if ($job['engines'] && !array_diff($job['engines'], ['InnoDB'])) {
            $this->db->query('SET SESSION lock_wait_timeout=15');
            return $this->snapshot->stage($job, $progress, null, static fn(callable $pin) =>
                method_exists(Writers::class, 'pin') && $job['file_manifest']['count'] >= 10000
                    ? Writers::pin(static fn(bool $frozen) => $files->unchanged($job['id'], $job['file_manifest'], true, $frozen), $pin)
                    : Writers::pause(static function () use ($files, $job, $pin) {
                        $files->unchanged($job['id'], $job['file_manifest']);
                        return $pin();
                    })
            );
        }
        $job['locked'] = true;
        return $this->snapshot->stage($job, $progress, function (callable $dump) use ($files, $job) {
            return Writers::pause(fn() => $this->readLocked($job, function () use ($files, $job, $dump) {
                $files->unchanged($job['id'], $job['file_manifest']);
                return $dump();
            }));
        });
    }

    private function readLocked(array $job, callable $work): mixed {
        $locks = [];
        foreach (array_keys($job['engines']) as $name) {
            $this->requireTrue((bool)preg_match('/^[A-Za-z0-9_]+$/D', $name));
            $locks[] = "`$name` READ";
        }
        $this->db->query('SET SESSION lock_wait_timeout=15');
        $this->db->query('LOCK TABLES ' . implode(',', $locks));
        try {
            return $work();
        } finally {
            $this->db->query('UNLOCK TABLES');
        }
    }

    private function verifyBlock(array &$job): void {
        $id = $job['id'];
        $stage = "$this->vault/.$id";
        $final = "$this->vault/$id";
        // A worker may have stopped after atomic publication but before its checkpoint.
        $published = is_dir($final);
        if ($published && !empty($job['background'])) {
            // The committed job is still verifying. Recheck its directory out of view.
            $this->requireTrue(realpath($final) === $final && !file_exists($stage) && !is_link($stage)
                && rename($final, $stage));
            $published = false;
        }
        $meta = $this->metadata($id, !$published);
        $this->requireTrue(hash_equals($job['sha256'], $meta['sha256']) && $meta['bytes'] === $job['bytes']);
        $index = $job['cursor'] - 1;
        $offset = $job['verified'];
        $length = min(Snapshot::BLOCK, $meta['bytes'] - $offset);
        $path = ($published ? $final : $stage) . '/data.sql';
        $data = file_get_contents($path, false, null, $offset, $length);
        $this->requireTrue(strlen($data) === $length && hash_equals($meta['blocks'][$index], hash('sha256', $data)));
        $job['verified'] += $length;
        if ($job['verified'] === $meta['bytes']) {
            // Bytes verified by a previous process may have changed during downtime.
            if (!empty($job['background'])) {
                $this->requireTrue(hash_equals($meta['sql_sha256'], hash_file('sha256', $path)));
            }
            Snapshot::verifyExtras($published ? $final : $stage, $meta);
            if (!empty($meta['files'])) {
                $this->files()->verify($id, $meta['files'], !$published);
            }
            $days = max(isset($job['safety']) ? 7 : 0, $this->effective('OCN_MIN_HOLD_DAYS',365,'hold'));
            if ($days) {
                $holds = $this->holds();
                $holds[$id] = max($holds[$id] ?? 0, time() + $days * 86400);
                $this->save('.holds.json', $holds);
            }
            $this->requireTrue($published || rename($stage, $final));
            if (isset($job['automatic'])) {
                $this->registerAutomatic($job);
                require_once __DIR__ . '/destinations.php';
                Destinations::enqueue($this->vault, $job);
            }
            if (empty($job['background'])) $this->recordUsage();
            $job['bytes'] = $this->size($meta);
            $job['state'] = 'done';
            $job['tables'] = $meta['tables'];
        }
    }

    private function size(array $meta): int {
        return $meta['bytes'] + ($meta['files']['stored_bytes'] ?? 0) + ($meta['files']['index']['bytes'] ?? 0)
            + array_sum(array_column($meta['extras'] ?? [], 'bytes'));
    }

    public function cloudArchive(string $id, string $digest, string $path, string $key, bool $import): void {
        $this->validateId($id);
        require_once __DIR__ . '/cloud_archive.php';
        $this->locked(function () use ($id, $digest, $path, $key, $import) {
            $target = "$this->vault/$id";
            $stage = "$this->vault/.$id";
            if ($import) {
                $this->requireTrue(!isset($this->recycled()[$id]));
                $this->requireTrue(!file_exists($target) && !is_link($target) && !file_exists($stage) && !is_link($stage));
            }
            try {
                if ($import) {
                    CloudArchive::unpack($path, $stage, $key);
                }
                $meta = $this->verifiedPoint($id, null, $import);
                $this->requireTrue(hash_equals($meta['sha256'], $digest) && $meta['prefix'] === $this->prefix
                    && empty($meta['files']['parent']) && $this->compatible($meta));
                if ($import) {
                    $this->requireTrue(rename($stage, $target));
                    $this->recordUsage();
                } else {
                    $this->requireTrue(disk_free_space($this->vault) > $this->size($meta) + self::RESERVE);
                    CloudArchive::pack($target, $path, $key);
                }
            } finally {
                if ($import && is_dir($stage)) {
                    $this->clearStage($id);
                }
            }
        });
    }

    public function inspectFiles(array $input, bool $download = false, bool $privileged = false, bool $code = false): array {
        $id = $input['id'] ?? '';
        $this->validateId($id);
        return $this->action($id, $download ? 'download' : 'inspect', function () use ($input, $id, $download, $privileged, $code) {
            $read = function (string $key, string $digest): array {
                $this->validateId($key);
                $meta = $this->metadata($key);
                $this->requireTrue($meta['prefix']===$this->prefix && hash_equals($meta['sha256'],$digest)
                    && !empty($meta['files']) && Snapshot::compatible($meta['package'],$this->version));
                return $meta;
            };
            $point = $read($id,$input['digest'] ?? '');
            if ($download) return $this->files()->openItem($point,$input['key'] ?? '',$privileged);
            $before = empty($input['base']) ? null : $read($input['base'],$input['base_digest'] ?? '');
            $page = filter_var($input['page'] ?? 0,FILTER_VALIDATE_INT);
            $this->requireTrue($page!==false);
            $listing=$this->files()->browse($point,$before,trim($input['query'] ?? ''),$page);
            if ($privileged) foreach ($listing['items'] as &$item) {
                try {
                    $this->fileTarget($item['path'],$code);
                    $item['restorable']=true;
                } catch (RuntimeException) {
                    $item['restorable']=false;
                }
            }
            return $listing;
        });
    }

    public function storageTest(): array {
        return $this->locked(function () {
            $name = $this->vault.'/.probe-'.bin2hex(random_bytes(12));
            $sample = random_bytes(32);
            $result = ['write'=>false,'read'=>false,'delete'=>false,'free'=>null,'total'=>null];
            $out = null;
            try {
                $out = fopen($name,'xb');
                $result['write'] = fwrite($out,$sample)===32 && fsync($out);
                $result['read'] = $result['write'] && file_get_contents($name)===$sample;
            } catch (Throwable) {
                // Keep the last completed step for the operator.
            } finally {
                if (is_resource($out)) {
                    fclose($out);
                    try { $result['delete'] = unlink($name); } catch (Throwable) {}
                }
            }
            foreach (['free'=>'disk_free_space','total'=>'disk_total_space'] as $key=>$fn) {
                try {
                    $value = $fn($this->vault);
                    if ($value!==false) $result[$key]=(int)$value;
                } catch (Throwable) {}
            }
            return $result;
        });
    }

    public function transferItems(string $id, string $digest, string $kind, string $search): array {
        $this->validateId($id);
        $this->requireTrue(in_array($kind, ['tables','files'], true) && strlen($search) <= 256);
        return $this->locked(function () use ($id, $digest, $kind, $search) {
            $meta = $this->metadata($id);
            $this->requireTrue($meta['prefix'] === $this->prefix && hash_equals($meta['sha256'], $digest));
            $items = [];
            if ($kind === 'tables') {
                $source = ($meta['structure'] && $meta['data']) ? $meta['tables'] : [];
            } else {
                $source = !empty($meta['files']) ? Files::entries("$this->vault/$id", $meta['files']) : [];
            }
            foreach ($source as $name=>$entry) {
                if ($kind === 'tables' && (!str_starts_with($name,$this->prefix)
                    || in_array($name,$meta['skipRows'] ?? [],true))) continue;
                if ($search !== '' && stripos($name,$search) === false) continue;
                if (count($items) >= 100) return ['items'=>$items, 'more'=>true];
                $items[] = ['name'=>$name,'size'=>$entry[$kind==='tables'?'rows':'bytes']];
            }
            return ['items'=>$items,'more'=>false];
        });
    }

    // Explicit, read-only operation. The status page must not re-hash a store.
    public function chain(string $id): array {
        $this->validateId($id);
        return $this->locked(function () use ($id) {
            $chain = $affected = $groups = [];
            $index=$this->load('.automatic.json')??[];
            $expected = null;
            $failed_id = $id;
            $status = 'damaged';
            $service = null;
            try {
                while ($failed_id !== '') {
                    $this->validateId($failed_id);
                    $this->requireTrue(count($chain) < 128 && !in_array($failed_id, $chain, true));
                    $chain[] = $failed_id;
                    $dir = "$this->vault/$failed_id";
                    $status = 'unavailable';
                    $this->requireTrue(is_readable($this->vault));
                    $status = 'missing';
                    $this->requireTrue(file_exists($dir) || is_link($dir));
                    $status = 'damaged';
                    $this->requireTrue(realpath($dir) === $dir && !is_link($dir) && is_dir($dir));
                    $status = 'unavailable';
                    $this->requireTrue(is_readable($dir));
                    foreach (['manifest.json','data.sql'] as $file) {
                        $status = 'damaged';
                        $this->requireTrue(Snapshot::regularFile("$dir/$file"));
                        $status = 'unavailable';
                        $this->requireTrue(is_readable("$dir/$file"));
                    }
                    $status = 'damaged';
                    $meta = $this->metadata($failed_id);
                    $this->requireTrue($meta['prefix']===$this->prefix && (!isset($index[$failed_id])
                        || hash_equals($index[$failed_id]['sha256'],$meta['sha256'])));
                    $this->requireTrue($expected === null || hash_equals($expected, $meta['sha256']));
                    $this->requireTrue(hash_file('sha256', "$dir/data.sql") === $meta['sql_sha256']);
                    Snapshot::verifyExtras($dir, $meta);
                    if ($id === $failed_id) $files = $meta['files'] ?? [];
                    $next = $meta['files']['parent'] ?? '';
                    if ($next === '') break;
                    $this->validateId($next);
                    $expected = $meta['files']['parent_sha256'];
                    $this->requireTrue(is_string($expected));
                    $failed_id = $next;
                }
                if ($files) {
                    $service = $this->files();
                    $service->verify($id, $files, false);
                    $groups=$service->groupReport($id,$files);
                }
                $status = 'ok';
                $failed_id = '';
            } catch (Throwable) {
                $failed_id = $service?->checking() ?: $failed_id;
                $children = [];
                foreach (scandir($this->vault) ?: [] as $other) {
                    if (!preg_match('/^[a-f0-9]{32}$/D', $other)) continue;
                    try {
                        $parent = $this->metadata($other)['files']['parent'] ?? '';
                        if ($parent !== '') $children[$parent][] = $other;
                    } catch (Throwable) {
                        // Unreadable manifests cannot be used to infer dependencies.
                    }
                }
                $affected = [$failed_id];
                $seen = [$failed_id=>true];
                for ($i=0; $i<count($affected); ++$i) {
                    foreach ($children[$affected[$i]] ?? [] as $child) {
                        if (!isset($seen[$child])) $affected[] = $child;
                        $seen[$child] = true;
                    }
                }
            }
            return compact('status','failed_id','chain','affected','groups');
        });
    }

    public function compare(string $first, string $second, string $a, string $b): array {
        $this->validateId($first);
        $this->validateId($second);
        $this->requireTrue($first !== $second);
        return $this->locked(function () use ($first, $second, $a, $b) {
            $items = $full = $sets = [];
            foreach ([$first=>$a, $second=>$b] as $id=>$digest) {
                $meta = $this->metadata($id);
                $this->requireTrue(hash_equals($meta['sha256'], $digest)
                    && Snapshot::compatible($meta['package'], $this->version));
                $sets[] = $meta['files'] ?? null;
                $items[] = SnapshotCatalog::inspect("$this->vault/$id", $meta, $this->prefix);
                $full[] = in_array($meta['profile'] ?? '', ['database','full','update'], true);
            }
            $files = null;
            if ($sets[0] && $sets[1]) {
                $files = Files::delta("$this->vault/$first",$sets[0],"$this->vault/$second",$sets[1]);
                $files['partial'] = array_keys($sets[0]['groups']) !== array_keys($sets[1]['groups']);
            }
            return ['file_delta'=>$files] + SnapshotCatalog::compare($items[0], $items[1], $full[0], $full[1]);
        });
    }

    private function usage(array $copies): array {
        $bytes = array_sum(array_column($copies, 'bytes'));
        foreach ($copies as $copy) {
            $bytes += filesize($this->vault . '/' . $copy['id'] . '/manifest.json');
        }
        $free = disk_free_space($this->vault);
        $total = disk_total_space($this->vault);
        $this->requireTrue($free !== false && $total !== false && $total > 0);
        return SnapshotCatalog::report($this->load('.usage.json') ?? [], time(), $bytes, (int)$free, (int)$total);
    }

    // Storage statistics must never change the outcome of a backup or rotation.
    private function recordUsage(): void {
        try {
            $this->save('.usage.json', $this->usage($this->status()['copies'])['samples']);
        } catch (Throwable) {
            // Diagnostic only. The UI can still read verified points.
        }
    }

    public function saveAudit(array $result): void {
        $this->locked(fn() => $this->save('.audit.json',$result));
    }

    public function overview(): array {
        $state = $this->status();
        $state['trash'] = array_values($this->recycled());
        $state['holds'] = $this->holds();
        $state['last_restore'] = $this->load('.last-restore.json');
        $state['server_now'] = time();
        $state['audit'] = $this->load('.audit.json');
        try {
            $state['usage'] = $this->usage($state['copies']);
            unset($state['usage']['samples']);
        } catch (Throwable) {
            $state['usage'] = null;
        }
        return $state;
    }

    public function status(): array {
        $job = $this->load('job.json');
        $copies = [];
        $automatic = $this->load('.automatic.json') ?? [];
        foreach (scandir($this->vault) as $id) {
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
                continue;
            }
            try {
                if (!empty($job['background']) && $job['id'] === $id && $job['state'] !== 'done') {
                    continue;
                }
                $meta = $this->metadata($id);
                $copies[] = [
                    'automatic' => isset($automatic[$id]),
                    'id' => $id, 'sha256' => $meta['sha256'], 'bytes' => $this->size($meta),
                    'sql_bytes' => $meta['bytes'], 'extras' => array_keys($meta['extras'] ?? []),
                    'structure' => $meta['structure'] ?? true, 'data' => $meta['data'] ?? true,
                    'files' => $meta['files']['count'] ?? 0, 'images' => isset($meta['files']['groups']['images']),
                    'parent' => $meta['files']['parent'] ?? '',
                    'completed' => $meta['completed'], 'consistency' => $meta['consistency'],
                    'profile' => $meta['profile'] ?? 'database', 'tables' => count($meta['tables'])
                ];
                unset($meta);
            } catch (Throwable) {
                continue;
            }
        }
        usort($copies, static fn ($a, $b) => strcmp($b['completed'], $a['completed']));
        if (!empty($job['background'])) {
            unset($job['binding'], $job['safety']);
            if ($job['state'] !== 'done') unset($job['sha256']);
        }
        return ['job' => $job, 'copies' => $copies, 'log' => $this->load('log.json') ?? []];
    }

    private function action(string $id, string $action, callable $operation): mixed {
        $this->validateId($id);
        return $this->locked(function () use ($id, $action, $operation) {
            $type = match ($action) { 'restore'=>'trial', 'rehearse'=>'scheduled', default=>null };
            if ($type) RestoreHistory::record($this->vault,$id,$type,'unknown');
            try {
                $result = $operation();
                if ($type) RestoreHistory::record($this->vault,$id,$type,'passed',resolve:true);
            } catch (Throwable $error) {
                if ($type) RestoreHistory::record($this->vault,$id,$type,'failed',resolve:true);
                $this->log($id, $action, 'error');
                throw $error;
            }
            $this->log($id, $action);
            return $result;
        });
    }

    public function delete(string $id, bool $toTrash = false): array {
        return $this->action($id, $toTrash ? 'trash' : 'delete', function () use ($id, $toTrash) {
            $this->requireTrue(!isset($this->holds()[$id]) && !$this->cloudPending($id), 'busy');
            foreach ($this->recycled() as $item) $this->requireTrue($item['parent'] !== $id, 'busy');
            $index = $this->load('.automatic.json') ?? [];
            if (isset($index[$id])) {
                $this->protectLast($id, $index);
            }
            $rescue = $this->load('.rescue.json');
            $this->requireTrue(!in_array($id, [$rescue['id'] ?? null, $rescue['checkpointId'] ?? null], true));
            $job = $this->load('job.json');
            if ($job && !in_array($job['state'], ['done','failed'], true)) {
                $this->requireTrue(($job['parent'] ?? '') !== $id && $job['id'] !== $id);
            }
            foreach (scandir($this->vault) as $other) {
                if (preg_match('/^[a-f0-9]{32}$/D', $other)) {
                    $meta = $this->metadata($other);
                    $this->requireTrue(($meta['files']['parent'] ?? '') !== $id);
                    if (!empty($meta['files'])) {
                        $this->files()->verify($other, $meta['files'], false);
                    }
                }
            }
            if ($toTrash) {
                $path = "$this->vault/.trash-$id";
                $this->verifiedPoint($id, $index[$id] ?? null);
                $this->requireTrue(!file_exists($path) && !is_link($path) && rename("$this->vault/$id", $path));
            } else {
                $this->removePoint($id, $index);
            }
            $this->recordUsage();
            return ['deleted' => $id];
        });
    }

    public function restore(string $id, string $digest, ?string $source = null): array {
        if ($source !== null) {
            $selected = $this->db->query('SELECT DATABASE()')->fetch_row()[0];
            $this->requireTrue($selected === getenv('OCN_RESTORE_DATABASE') && strcasecmp($source, $selected) !== 0);
            $access = $this->db->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            try {
                $access->execute([$source]);
                $access->store_result();
                $this->requireTrue($access->num_rows === 0);
            } finally {
                $access->close();
            }
        }
        return $this->action($id, 'restore', function () use ($id, $digest) {
            $meta = $this->metadata($id);
            $this->requireTrue(hash_equals($meta['sha256'], $digest) && ($meta['structure'] ?? true));
            if (!empty($meta['files'])) {
                $target = getenv('OCN_RESTORE_DIR');
                $this->requireTrue($target && realpath($target) === $target && is_dir($target)
                    && !(fileperms($target) & 0077) && count(scandir($target)) === 2);
                foreach ([...$this->roots, $this->vault] as $root) {
                    $this->requireTrue(!str_starts_with($target . '/', $root . '/'));
                }
                $this->requireTrue(disk_free_space($target) > $meta['files']['bytes'] + self::RESERVE);
                $this->files()->verify($id, $meta['files'], false);
            }
            // Do not retain two decoded copies of a large file index during SQL import.
            unset($meta);
            $result = $this->snapshot->restore($id, $digest);
            if (isset($target)) {
                $meta = $this->metadata($id);
                $this->requireTrue(hash_equals($meta['sha256'], $digest));
                $this->files()->restore($id, $meta['files'], $target);
                $result['files'] = $meta['files']['count'];
            }
            $this->save('.last-restore.json', ['id'=>$id, 'at'=>time(), 'state'=>'passed', 'sha256'=>$digest]);
            return $result;
        });
    }

    public function download(string $id, string $format = 'data.sql'): string {
        return $this->action($id, 'download', function () use ($id, $format) {
            $meta = $this->metadata($id);
            if ($format !== 'data.sql') {
                $this->requireTrue(in_array($format, ['data.sql.gz','analysis.csv','analysis.json'], true)
                    && isset($meta['extras'][$format]));
                Snapshot::verifyExtras("$this->vault/$id", $meta);
                return "$this->vault/$id/$format";
            }
            $path = "$this->vault/$id/data.sql";
            $this->requireTrue(hash_equals($meta['sql_sha256'], hash_file('sha256', $path)));
            return $path;
        });
    }
}
