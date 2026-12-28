<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;
use Opencart\System\Library\Extension\OcnBackup\Kit\Package;

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/rehearsal.php';
require_once __DIR__.'/transfer_source.php';
require_once __DIR__.'/transfer_clone.php';
require_once __DIR__.'/transfer_resume.php';
require_once __DIR__.'/transfer_sql.php';

final class TransferFailure extends \RuntimeException {}

final class Transfer {
    private string $vault;
    private string $target;
    private string $prefix;
    private Files $files;

    public static function check(bool $ok, string $reason): void {
        if (!$ok) throw new TransferFailure($reason);
    }

    public function __construct() {
        self::check((PHP_SAPI === 'cli' || (PHP_SAPI === 'cli-server' && defined('OCN_OFFLINE_TARGET')))
            && DIRECTORY_SEPARATOR === '/', 'platform');
        $this->prefix = $prefix = (string)getenv('OCN_PREFIX');
        self::check((bool)preg_match('/^[A-Za-z0-9_]{1,32}$/D', $prefix), 'prefix');
        $this->vault = $vault = (string)getenv('OCN_BACKUP_DIR');
        $this->target = $target = (string)getenv('OCN_TRANSFER_DIR');
        $web = (string)getenv('OCN_WEBROOT');
        $storage = getenv('OCN_STORAGE') ?: "$web/system/storage";
        $admin = getenv('OCN_ADMIN') ?: "$web/admin";
        $this->files = new Files($web, $storage, $admin, $vault);
        self::check(is_dir($target) && $target !== '/' && realpath($target) === $target
            && is_writable($target) && (fileperms($target) & 0777) === 0700, 'target');
        foreach ([$web,$storage,$vault,getenv('OCN_CLOUD_DIR'),getenv('OCN_CLOUD_AUTH_DIR'),getenv('OCN_RECOVERY_KIT'),
            getenv('OCN_PROBE_DIR'),getenv('OCN_RESTORE_DIR'),getenv('OCN_VAULT_KEYS'),getenv('OCN_VAULT_KIT'),getenv('OCN_VAULT_DIR')] as $root) {
            if (!$root) continue;
            $root = realpath($root);
            self::check($root && !str_starts_with("$target/", "$root/") && !str_starts_with("$root/", "$target/"), 'overlap');
        }
    }

    public function run(array $request, bool $apply): array {
        return $this->locked(fn() => $this->execute($request, $apply));
    }

    public function catalog(string $id, string $digest, string $filter): array {
        return $this->locked(function () use ($id, $digest, $filter) {
            $source = new TransferSource($this->vault, $this->files, $this->prefix, $id, $digest, false);
            $tables = $files = [];
            foreach ($source->meta['tables'] as $name => $data) {
                if (stripos($name, $filter) !== false && count($tables) < 100) $tables[$name] = $data['rows'];
            }
            foreach ($source->entries() as $path => $entry) {
                if (stripos($path, $filter) !== false && count($files) < 100) $files[$path] = $entry['bytes'];
            }
            return compact('tables','files') + ['table_count'=>count($source->ranges),
                'file_count'=>$source->meta['files']['count'] ?? 0,'profile'=>$source->meta['profile']];
        });
    }

    public function drill(array $request): array {
        require_once __DIR__.'/transfer_drill.php';
        TransferClone::isolated();
        self::check(!array_diff(array_keys($request), ['id','sha256','mode','url'])
            && ($request['mode'] ?? '') === 'clone', 'drill_request');
        return $this->locked(function () use ($request) {
            $source = new TransferSource($this->vault, $this->files, $this->prefix, $request['id'], $request['sha256'], true);
            $seed = new TransferSource($this->vault, $this->files, $this->prefix,
                (string)getenv('OCN_CLONE_SEED_ID'), (string)getenv('OCN_CLONE_SEED_SHA256'), true);
            $url = ($request['url'] ?? '') === 'http://127.0.0.1/' ? 'http://127.0.0.1:49172/' : $request['url'];
            return TransferDrill::run($source, $seed, $this->target, $url);
        });
    }

    private function locked(callable $work): array {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        // No connection to the source database is needed, even on a replacement server.
        $engine = new Engine(new mysqli(), $this->vault, Package::current()->version(), $this->prefix);
        $result = [];
        $engine->whileIdle(function () use ($work,&$result) {
            $dir = fopen($this->target, 'rb');
            try {
                self::check(flock($dir, LOCK_EX | LOCK_NB), 'busy');
                $result = $work();
            } finally {
                fclose($dir);
            }
        });
        return $result;
    }

    private function connect(array $config, string $version, bool $full, bool $sqlResume): mysqli {
        $name = $config['database'];
        $source = (string)getenv('OCN_DB_DATABASE');
        self::check($source !== '' && strcasecmp($name, $source) !== 0
            && (bool)preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name)
            && !in_array(strtolower($name), ['mysql','sys','performance_schema','information_schema'], true)
            && $config['user'] !== '' && $config['password'] !== '' && in_array($config['host'], ['localhost','127.0.0.1','::1'], true)
            && $config['port'] >= 1 && $config['port'] <= 65535, 'database');
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $db->real_connect($config['host'], $config['user'], $config['password'], $name, $config['port']);
        $db->set_charset('utf8mb4');
        $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        self::check($db->server_info === $version, 'db_version');
        $rights = [];
        foreach ($db->query('SHOW GRANTS') as $grant) {
            $text = array_values($grant)[0];
            if (str_starts_with($text, 'GRANT USAGE ON *.* TO ')) continue;
            self::check(preg_match('/^GRANT ([A-Z, ]+) ON \x60([^\x60]+)\x60\.\* TO /D', $text, $m) === 1
                && $m[2] === str_replace('_', '\_', $name) && !str_contains($text,'WITH GRANT OPTION'), 'grants');
            $rights = array_merge($rights, explode(', ', $m[1]));
        }
        $need = $full ? ['SELECT','INSERT','CREATE','UPDATE','DELETE'] : ['SELECT','INSERT','CREATE'];
        self::check(!array_diff($need, $rights) && !array_diff($rights, ['SELECT','INSERT','CREATE','UPDATE','DELETE','REFERENCES','INDEX']), 'grants');
        self::check($db->query("SELECT GET_LOCK('ocn.transfer.".substr(hash('sha256', strtolower($name)),0,40)."',0)")->fetch_row()[0] === '1', 'busy');
        if (!$sqlResume) self::check(!$db->query('SHOW TABLES')->num_rows, 'database_occupied');
        return $db;
    }

    private function execute(array $request, bool $apply): array {
        self::check(!array_diff(array_keys($request), ['id','sha256','mode','tables','files','url','confirm','tested','resume']), 'request');
        $mode = $request['mode'] ?? '';
        self::check(in_array($mode, ['select','move','clone'], true), 'mode');
        $full = $mode !== 'select';
        $clone = $mode === 'clone';
        $target = $this->target;
        $source = new TransferSource($this->vault, $this->files, $this->prefix, $request['id'], $request['sha256'], $full);
        $base = $source;
        if ($clone) {
            $base = new TransferSource($this->vault, $this->files, $this->prefix,
                (string)getenv('OCN_CLONE_SEED_ID'), (string)getenv('OCN_CLONE_SEED_SHA256'), true);
            $variant = TransferClone::validate($source, $base);
        }
        $tables = $request['tables'] ?? [];
        $paths = $request['files'] ?? [];
        $resume = $sqlResume = null;
        if (array_key_exists('resume',$request)) {
            self::check(PHP_SAPI === 'cli' && !$full && ((bool)$tables !== (bool)$paths) && $request['resume'] === true,'resume');
            if ($tables) $sqlResume = new TransferSql($this->vault,$target);
            else $resume = new TransferResume($this->vault,$target);
        }
        self::check(array_is_list($tables) && array_is_list($paths) && count($tables)+count($paths) <= 2048
            && ($full ? (!$tables && !$paths) : ($tables || $paths)), 'selection');
        $selected = $depends = $missing = [];
        foreach ($tables as $name) {
            self::check(is_string($name) && str_starts_with($name, $this->prefix)
                && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name), 'table');
            if (!isset($source->ranges[$name])) $missing[] = $name;
        }
        if ($tables) self::check($source->meta['structure'] && $source->meta['data'], 'incomplete');
        foreach ($paths as $path) {
            self::check(is_string($path) && preg_match('~^(web|storage)/[^\\\\:\x00-\x1f\x7f]+$~uD', $path)
                && !array_intersect(['','.','..'], explode('/', $path)), 'path');
        }
        if ($paths) {
            $wanted = array_flip($paths);
            foreach ($source->entries() as $path=>$entry) if (isset($wanted[$path])) $selected[$path] = $entry;
            $missing = array_merge($missing, array_keys(array_diff_key($wanted,$selected)));
        }
        $all = $tables;
        for ($i = 0; $i < count($all); $i++) {
            foreach ($source->ranges[$all[$i]]['depends'] ?? [] as $dependency) {
                if (!in_array($dependency, $all, true)) $all[] = $depends[] = $dependency;
            }
        }
        $bytes = $full ? $base->meta['files']['bytes'] : array_sum(array_column($selected, 'bytes'));
        $sql = array_sum(array_column(array_intersect_key($source->ranges, array_flip($all)), 'bytes'));
        if ($clone) $sql = $base->meta['bytes'];
        self::check(($resume || disk_free_space($target) > $bytes + 16777216)
            && disk_free_space($this->vault) > $sql + 16777216, 'disk');
        $url = $request['url'] ?? '';
        if ($clone && $url === 'http://127.0.0.1/') $url = 'http://127.0.0.1:49172/';
        if ($full) {
            self::check(is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                && preg_match('~^https?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/(?:[a-zA-Z0-9_-]+/)*$~D', $url)
                && (!$clone || TransferSandbox::validUrl($url)), 'url');
        } else self::check($url === '', 'url');
        $config = ['host'=>(string)getenv('OCN_TRANSFER_HOST'), 'port'=>(int)(getenv('OCN_TRANSFER_PORT') ?: 3306),
            'database'=>(string)getenv('OCN_TRANSFER_DATABASE'), 'user'=>(string)getenv('OCN_TRANSFER_USER'),
            'password'=>(string)getenv('OCN_TRANSFER_PASSWORD'), 'prefix'=>$this->prefix, 'url'=>$url];
        $db = ($full || $tables) ? $this->connect($config, $base->meta['server'], $full, (bool)$sqlResume) : null;
        $occupied = count(scandir($target)) !== 2 && !($resume && $resume->pending());
        $plan = [
            'mode'=>$mode,'id'=>$source->id,'profile'=>$source->meta['profile'],'consistency'=>$source->meta['consistency'],
            'opencart'=>$source->meta['opencart'],'server'=>$source->meta['server'],'prefix'=>$this->prefix,
            'target'=>$target,'database'=>$db ? $config['database'] : null,'tables'=>$full ? count($source->ranges) : $tables,
            'dependencies'=>$depends,'skipped_rows'=>$source->meta['skipRows'],'missing'=>$missing,
            'files'=>$full ? $base->meta['files']['count'] : array_keys($selected),'file_bytes'=>$bytes,
            'conflicts'=>$occupied ? ['target_not_empty'] : [], 'ready'=>!$occupied && !$missing
        ];
        if ($full) $plan['replace'] = ['HTTP_SERVER'=>$url,'admin'=>$url.'admin/', 'web'=>"$target/web/",
            'storage'=>"$target/storage/", 'db_credentials'=>'environment', 'settings'=>['config_url','config_ssl']];
        $plan['source_sql_bytes'] = $full ? $source->meta['bytes'] : $sql;
        $plan['inherited_files'] = array_keys(array_filter($selected, static fn($item) => $item['source'] !== $source->id));
        if ($clone) $plan['clone'] = ['variant'=>$variant,'clean_base'=>$base->id,'source_files'=>false,'personal_data'=>false,
            'admin'=>'ocntest','network'=>'loopback_only','relations'=>['customer','order','order_product','address','product']];
        if (!$full) {
            $plan['add_tables'] = $plan['add_files'] = [];
            foreach (array_intersect_key($source->ranges, array_flip($all)) as $name => $info) {
                $plan['add_tables'][$name] = ['rows'=>$source->meta['tables'][$name]['rows'], 'sha256'=>$info['sha256']];
            }
            foreach ($selected as $path => $entry) {
                $plan['add_files'][$path] = ['bytes'=>$entry['bytes'], 'sha256'=>$entry['sha256']];
            }
        }
        if (defined('OCN_OFFLINE_TARGET')) $plan['offline'] = true;
        if ($resume || $sqlResume) $plan['resume'] = true;
        $confirm = hash('sha256', json_encode([$plan, $source->digest, $base->digest, $config['host'], $config['port'],
            $config['user'], fileinode($target), stat($target)['dev']], JSON_THROW_ON_ERROR));
        if (!$apply) {
            if ($resume && $plan['ready']) $plan['verified_bytes'] = $resume->run($selected,$confirm,false);
            if ($sqlResume && $plan['ready']) $plan['verified_tables'] = $sqlResume->run($db,$source,$all,$confirm,false);
            return $plan + compact('confirm');
        }
        self::check($plan['ready'] && ($request['tested'] ?? null) === true
            && hash_equals($confirm, $request['confirm'] ?? ''), 'confirmation');
        self::check(realpath($target) === $target, 'occupied');
        if ($resume) {
            $reused = $resume->run($selected,$confirm,true);
            return ['state'=>'extracted','tables'=>[],'files'=>count($selected),'reused_bytes'=>$reused];
        }
        self::check(count(scandir($target)) === 2, 'occupied');
        if (!$full) {
            if ($sqlResume) {
                $reused = $sqlResume->run($db,$source,$all,$confirm,true);
                return ['state'=>'extracted','tables'=>$all,'files'=>0,'reused_tables'=>$reused];
            }
            if ($db) $source->extractTables($db, $all);
            if ($selected) $source->extractFiles($selected, $target);
            return ['state'=>'extracted','tables'=>$all,'files'=>count($selected)];
        }
        $prefix = $this->prefix;
        $synthetic = null;
        if ($clone) {
            $synthetic = TransferClone::populate($db, $source, $base, $target, $variant);
        } else {
            $base->restoreAll($db, $target);
        }
        $stmt = $db->prepare("UPDATE ".$prefix."setting SET value=? WHERE store_id=0 AND code='config' AND serialized=0 AND "
            .chr(96)."key".chr(96)." IN ('config_url','config_ssl') AND value REGEXP '^https?://'");
        $stmt->execute([$url]);
        Rehearsal::configure($target, $config);
        if (defined('OCN_OFFLINE_TARGET')) {
            self::check(!$clone && $db->query('SHOW TABLES')->num_rows === count($base->ranges)
                && (int)$db->query("SELECT COUNT(*) FROM ".$prefix."order")->fetch_row()[0]
                    === $source->meta['tables'][$prefix.'order']['rows'], 'postcheck');
            return ['state'=>'prepared', 'tables'=>count($base->ranges), 'files'=>$base->meta['files']['count'],
                'switched'=>false, 'executed'=>false];
        }
        if ($clone) TransferSandbox::smoke($target, $url, $variant);
        else Rehearsal::smoke($target, $config, true);
        if ($clone) {
            $db->query("DELETE FROM ".$prefix."session");
            TransferClone::checkPrivacy($db,$prefix);
        }
        $orders = (int)$db->query("SELECT COUNT(*) FROM ".$prefix."order")->fetch_row()[0];
        self::check($orders === $source->meta['tables'][$prefix.'order']['rows']
            && $db->query('SHOW TABLES')->num_rows === count($base->ranges), 'postcheck');
        if ($clone) TransferSandbox::publish($target, $url);
        return ['state'=>'rehearsed','catalog'=>true,'admin_form'=>true,'orders'=>$orders,'synthetic'=>$synthetic,'switched'=>false];
    }
}
