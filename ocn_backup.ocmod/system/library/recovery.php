<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use RuntimeException;
use Throwable;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

require_once __DIR__ . '/runtime.php';
require_once __DIR__ . '/rehearsal.php';

// The live document root is a stable link to one release containing both web and storage.
// Only the local operator sets paths, database names and the trusted manifest digest.
final class Recovery {
    private string $vault;
    private string $link;
    private string $old;
    private string $next;
    private array $source;
    private array $target;
    private array $state = [];
    private $lock;

    private static function check(bool $ok, string $reason = 'invalid'): void {
        if (!$ok) {
            throw new RuntimeException($reason);
        }
    }

    public static function consoleLock(string $vault) {
        $lock = ControlFile::open("$vault/.console.lock", 'c');
        self::check(flock($lock, LOCK_EX | LOCK_NB), 'busy');
        return $lock;
    }

    public function __construct(private ?\Closure $boundary = null) {
        $this->vault = (string)getenv('OCN_BACKUP_DIR');
        $this->link = (string)getenv('OCN_CURRENT');
        $this->old = dirname((string)getenv('OCN_WEBROOT'));
        $this->next = (string)getenv('OCN_RESTORE_DIR');
        self::check(PHP_VERSION_ID >= 80100 && Writers::active($this->vault)
            && getenv('OCN_CORE_VERSION') === '4.1.0.4' && is_link($this->link)
            && realpath(dirname($this->link)) === dirname($this->link)
            && getenv('OCN_WEBROOT') === "$this->old/web" && getenv('OCN_STORAGE') === "$this->old/storage"
            && getenv('OCN_ADMIN') === "$this->old/web/admin");
        $roots = [$this->old, $this->next, $this->vault];
        foreach ($roots as $i => $path) {
            self::check($path !== '/' && is_dir($path) && realpath($path) === $path
                && !str_starts_with($this->link, $path . '/'));
            foreach ($roots as $j => $other) {
                self::check($i === $j || !str_starts_with($path . '/', $other . '/'));
            }
        }
        self::check(!(fileperms($this->next) & 0077));
        $common = ['url' => (string)getenv('OCN_URL'), 'host' => (string)getenv('OCN_DB_HOST'),
            'port' => (int)(getenv('OCN_DB_PORT') ?: 3306), 'prefix' => (string)getenv('OCN_PREFIX')];
        $this->source = $common + ['database' => getenv('OCN_DB_DATABASE'), 'user' => getenv('OCN_DB_USER'),
            'password' => getenv('OCN_DB_PASSWORD')];
        $this->target = $common + ['database' => getenv('OCN_RESTORE_DATABASE'), 'user' => getenv('OCN_RESTORE_USER'),
            'password' => getenv('OCN_RESTORE_PASSWORD')];
        foreach ([$this->source, $this->target] as $config) {
            self::check($config['user'] && $config['host'] && $config['password'] && $config['url']
                && preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $config['database'])
                && preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $config['prefix']));
        }
        self::check(strcasecmp($this->source['database'], $this->target['database']) !== 0
            && $this->source['user'] !== $this->target['user']);
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->lock = ControlFile::open("$this->vault/.rescue.lock", 'c');
        self::check(flock($this->lock, LOCK_EX | LOCK_NB), 'busy');
        $path = "$this->vault/.rescue.json";
        self::check(!is_link($path));
        if (file_exists($path)) {
            $journal = ControlFile::open($path, 'rb');
            try {
                $this->state = json_decode(stream_get_contents($journal), true, 64, JSON_THROW_ON_ERROR);
            } finally {
                fclose($journal);
            }
        }
    }

    private function binding(): string {
        $keys = ['host','port','url','user','database','prefix'];
        return hash('sha256', serialize([$this->old, $this->next, $this->link,
            array_intersect_key($this->source, array_flip($keys)), array_intersect_key($this->target, array_flip($keys))]));
    }

    private function save(string $phase): void {
        $data = ['phase' => $phase, 'updated' => gmdate('c')] + $this->state;
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $tmp = "$this->vault/.journal-" . bin2hex(random_bytes(8));
        $file = fopen($tmp, 'xb');
        try {
            self::check(fwrite($file, $json) === strlen($json) && fsync($file), 'disk');
        } finally {
            fclose($file);
        }
        self::check(rename($tmp, "$this->vault/.rescue.json"), 'disk');
        $this->state = $data;
        if ($phase === 'active' || $phase === 'rolled_back') {
            RestoreHistory::record($this->vault,$data['id'],$phase === 'active' ? 'switch' : 'rollback','passed');
        }
    }

    private function db(array $config): mysqli {
        $db = new mysqli($config['host'], $config['user'], $config['password'], $config['database'], $config['port']);
        $db->set_charset('utf8mb4');
        $db->query("SET SESSION time_zone='+00:00',sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        return $db;
    }

    private function files(string $release): Files {
        return new Files("$release/web", "$release/storage", "$release/web/admin", $this->vault);
    }

    private function engine(array $config, string $version): Engine {
        return new Engine($this->db($config), $this->vault, $version, $config['prefix'],
            ["$this->old/web", "$this->old/storage", "$this->old/web/admin"]);
    }

    private function verify(string $id, string $digest): array {
        self::check((bool)preg_match('/^[0-9a-f]{32}$/D', $id));
        $dir = "$this->vault/$id";
        foreach (['manifest.json', 'data.sql'] as $name) {
            self::check(Snapshot::regularFile("$dir/$name"), 'integrity');
        }
        $raw = file_get_contents("$dir/manifest.json");
        self::check(hash_equals(hash('sha256', $raw), $digest), 'trust');
        $meta = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::check($meta['id'] === $id && $meta['format'] === 1 && $meta['profile'] === 'full'
            && $meta['consistency'] === 'frozen' && $meta['structure'] && $meta['data']
            && $meta['prefix'] === $this->source['prefix'] && $meta['opencart'] === '4.1.0.4'
            && ($meta['package'] === '1.0.0-alpha.3' || Snapshot::compatible($meta['package'], Package::current()->version()))
            && isset($meta['files']['groups']['core']),
            'compatibility');
        self::check(filesize("$dir/data.sql") === $meta['bytes']
            && hash_equals($meta['sql_sha256'], hash_file('sha256', "$dir/data.sql")), 'integrity');
        Snapshot::verifyExtras($dir, $meta);
        $this->files($this->old)->verify($id, $meta['files'], false);
        $required = ['web/index.php'=>true, 'web/admin/index.php'=>true];
        foreach (Files::entries($dir, $meta['files']) as $path => $entry) unset($required[$path]);
        self::check(!$required, 'compatibility');
        return $meta;
    }

    private static function schema(string $ddl): string {
        return preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', rtrim($ddl, ";\r\n"));
    }

    private function compare(array $meta): array {
        $db = $this->db($this->source);
        self::check($db->server_info === $meta['server'], 'compatibility');
        $sql = fopen("$this->vault/{$meta['id']}/data.sql", 'rb');
        $schema = $orders = [];
        $order = $meta['prefix'] . 'order';
        foreach ($meta['tables'] as $name => $entry) {
            $schema[$name] = self::schema(stream_get_contents($sql, $entry['ddl_bytes']));
            for ($i = 0; $i < $entry['rows']; $i++) {
                $line = fgets($sql);
                self::check($line !== false);
                if ($name === $order) {
                    self::check((bool)preg_match('/^INSERT INTO `[a-zA-Z0-9_]+` VALUES \(([0-9]+),/', $line, $match));
                    $orders[$match[1]] = true;
                }
            }
        }
        fclose($sql);
        self::check(isset($schema[$order]));
        $live = [];
        foreach ($db->query('SHOW TABLES') as $row) {
            $name = reset($row);
            if (str_starts_with($name, $meta['prefix'])) {
                self::check((bool)preg_match('/^[a-zA-Z0-9_]+$/D', $name));
                $live[$name] = self::schema($db->query("SHOW CREATE TABLE `$name`")->fetch_row()[1]);
            }
        }
        $schemas = array_diff_assoc($live, $schema) + array_diff_key($schema, $live);
        $newOrders = 0;
        $signature = hash_init('sha256');
        foreach ($db->query("SELECT * FROM `$order` ORDER BY order_id", MYSQLI_USE_RESULT) as $row) {
            $newOrders += (int)!isset($orders[$row['order_id']]);
            hash_update($signature, serialize($row));
        }
        $sample = array_slice(array_keys($schemas), 0, 5);
        $changes = 0;
        foreach ($this->files($this->old)->differences($meta['id'], $meta['files']) as $path) {
            $changes++;
            if (count($sample) < 5) $sample[] = $path;
        }
        return ['newOrders' => $newOrders, 'ordersHash' => hash_final($signature), 'schemaChanges' => count($schemas),
            'fileChanges' => $changes, 'sample' => $sample];
    }

    private function space(array $meta): void {
        self::check(disk_free_space($this->next) > $meta['files']['bytes'] + 16777216
            && disk_free_space($this->vault) > 16777216, 'disk');
    }

    private function barrier(string $point): void {
        ($this->boundary)?->__invoke($point);
        self::check(disk_free_space($this->vault) > 16777216 && disk_free_space($this->next) > 16777216, 'disk');
        $this->verify($this->state['checkpointId'], $this->state['checkpointHash']);
        self::check(hash_equals($this->state['seal'], $this->releaseHash()), 'drift');
    }

    private function releaseHash(): string {
        $files = $this->files($this->next)->inventory(['core','extensions','themes','languages','configs','documents','images']);
        $db = $this->db($this->target);
        $hash = hash_init('sha256');
        foreach ($files as $path => $digest) hash_update($hash, serialize([$path,$digest]));
        foreach ($db->query('SHOW TABLES') as $row) {
            $name = reset($row);
            self::check((bool)preg_match('/^[a-zA-Z0-9_]+$/D', $name));
            hash_update($hash, $db->query("SHOW CREATE TABLE `$name`")->fetch_row()[1]);
            foreach ($db->query("SELECT * FROM `$name`", MYSQLI_USE_RESULT) as $values) {
                hash_update($hash, serialize($values));
            }
        }
        return hash_final($hash);
    }

    private function switchTo(string $from, string $to): void {
        clearstatcache(true);
        self::check(is_link($this->link) && realpath($this->link) === $from, 'link');
        $tmp = $this->link . '.' . bin2hex(random_bytes(12));
        self::check(symlink($to, $tmp) && rename($tmp, $this->link), 'link');
        clearstatcache(true);
        self::check(realpath($this->link) === $to, 'link');
    }

    private function recover(): void {
        clearstatcache(true);
        if (realpath($this->link) === $this->next) {
            $this->switchTo($this->next, $this->old);
        }
        self::check(realpath($this->link) === $this->old, 'link');
        $this->save('rolled_back');
        $this->resume();
    }

    private function resume(): void {
        $marker = "$this->vault/.maintenance";
        if (is_file($marker)) {
            self::check(unlink($marker));
        }
    }

    private function activate(array $args): void {
        self::check($this->state['phase'] === 'tested' && ($args['accept'] ?? '') === '1'
            && ($args['tested'] ?? '') === '1'
            && ($args['confirm'] ?? '') === (string)$this->state['newOrders'], 'confirmation');
        Writers::pause(function () {
            self::check(realpath($this->link) === $this->old);
            $meta = $this->verify($this->state['id'], $this->state['digest']);
            $diff = $this->compare($meta);
            self::check(hash_equals($this->state['ordersHash'], $diff['ordersHash']), 'orders');
            self::check(hash_equals($this->state['seal'], $this->releaseHash()), 'drift');
            $engine = $this->engine($this->source, Package::current()->version());
            $job = $engine->start('full');
            while ($job['state'] !== 'done') {
                $job = $engine->step($job['id'], $job['cursor']);
                self::check($job['state'] !== 'failed');
            }
            $this->state['checkpointId'] = $job['id'];
            $this->state['checkpointHash'] = $job['sha256'];
            $this->state['checkpoint'] = true;
            $this->save('tested');
            $this->barrier('checkpoint');
            self::check(hash_equals($this->state['ordersHash'], $this->compare($meta)['ordersHash']), 'orders');
            $this->db($this->target);
            $this->save('switching');
            try {
                $marker = fopen("$this->vault/.maintenance", 'xb');
                fclose($marker);
                $this->barrier('before');
                $this->switchTo($this->old, $this->next);
                $this->barrier('after');
                self::check(is_file("$this->link/web/index.php"));
                $this->db($this->target)->query('SELECT 1');
                $this->save('active');
                $this->resume();
            } catch (Throwable $failure) {
                $this->recover();
                throw $failure;
            }
        });
    }

    public function run(string $action, array $args = []): array {
        $phase = $this->state['phase'] ?? '';
        if ($phase && $action !== 'init') {
            self::check(hash_equals($this->state['binding'], $this->binding()), 'environment');
        }
        if ($action === 'init') {
            self::check(!in_array($phase, ['active','switching'], true) && realpath($this->link) === $this->old
                && !file_exists("$this->vault/.maintenance"));
            $id = $args['id'];
            $digest = $args['digest'];
            $meta = $this->verify($id, $digest);
            $this->space($meta);
            $target = $this->db($this->target);
            self::check($target->server_info === $meta['server'] && $target->query('SHOW TABLES')->num_rows === 0
                && count(scandir($this->next)) === 2, 'target');
            $this->state = $this->compare($meta) + compact('id','digest') + [
                'binding' => $this->binding(), 'version' => $meta['package'], 'completed' => $meta['completed'],
                'tables' => count($meta['tables']), 'files' => $meta['files']['count'],
                'bytes' => $meta['bytes'] + $meta['files']['bytes'], 'seconds' => 0, 'checkpoint' => false
            ];
            $this->save('ready');
        } elseif ($action === 'rehearse') {
            self::check(in_array($phase, ['ready','failed'], true) && realpath($this->link) === $this->old);
            $start = hrtime(true);
            try {
                ($this->boundary)?->__invoke('rehearse');
                $meta = $this->verify($this->state['id'], $this->state['digest']);
                $this->space($meta);
                $this->engine($this->target, $meta['package'])->restore($meta['id'], $this->state['digest']);
                Rehearsal::configure($this->next, $this->target);
                Rehearsal::smoke($this->next, $this->target);
                $this->state = $this->compare($meta) + $this->state;
                $this->state['seal'] = $this->releaseHash();
                $this->state['seconds'] = round((hrtime(true) - $start) / 1e9, 2);
                $this->save('tested');
            } catch (Throwable $e) {
                $this->save('failed');
                throw $e;
            }
        } elseif ($action === 'review') {
            self::check($phase === 'tested' && realpath($this->link) === $this->old);
            $meta = $this->verify($this->state['id'], $this->state['digest']);
            self::check(hash_equals($this->state['seal'], $this->releaseHash()), 'drift');
            $this->state = $this->compare($meta) + $this->state;
            $this->save('tested');
        } elseif ($action === 'activate') {
            $this->activate($args);
        } elseif ($action === 'rollback') {
            self::check($phase === 'active' && ($args['accept'] ?? '') === '1'
                && ($args['tested'] ?? '') === '1', 'confirmation');
            Writers::pause(function () {
                $this->save('switching');
                $this->recover();
            });
        } elseif ($action === 'recover') {
            self::check($phase === 'switching' || file_exists("$this->vault/.maintenance"));
            Writers::pause(fn() => $this->recover());
        } else {
            self::check($phase && $action === 'status');
        }
        return array_diff_key($this->state, array_flip(['digest','binding','ordersHash','seal','checkpointHash']));
    }
}
