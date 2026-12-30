<?php
declare(strict_types=1);

namespace OcnBackup;

// Local jobs require scheduler registration. Remote jobs use an independently
// authenticated archive and only ever extract to a disposable directory.
trait Probe {
    // Decrypt only in a private, disposable vault. Never register a remote
    // archive as a locally scheduled point or grant it local retention rights.
    public function inspectArchive(string $id, string $digest, string $path, string $key, bool $restore): array {
        $this->requireTrue(PHP_SAPI === 'cli');
        $this->requireTrue(Snapshot::regularFile($path));
        $this->requireTrue(disk_free_space($this->vault) > filesize($path) + self::RESERVE, 'disk');
        $dir = $this->vault . '/.inspect-' . bin2hex(random_bytes(16));
        $this->requireTrue(mkdir($dir, 0700));
        try {
            $trial = new self($this->db, $dir, $this->version, $this->prefix, $this->roots);
            $trial->cloudArchive($id, $digest, $path, $key, true);
            $meta = $trial->metadata($id);
            if (!$restore) return ['id'=>$id, 'profile'=>$meta['profile'], 'completed'=>$meta['completed']];
            $this->requireTrue(defined('DB_DATABASE') && defined('DB_USERNAME')
                && $this->db->query('SELECT DATABASE()')->fetch_row()[0] === DB_DATABASE
                && in_array($meta['profile'], ['full','database'], true) && !empty($meta['tables'])
                && $meta['structure'] && $meta['data']
                && in_array($meta['consistency'], ['frozen','innodb-data-only'], true)
                && ($meta['profile'] !== 'full' || (!empty($meta['files']['count']) && $meta['consistency'] === 'frozen')));
            return $trial->probePoint($id, $digest, $meta) + ['rows'=>array_sum(array_column($meta['tables'], 'rows'))];
        } finally {
            $this->removeTrial($dir);
        }
    }

    public function rehearse(array $job, array &$report = []): array {
        $report = ['reason'=>'integrity', 'storefront'=>'not_run'];
        $id = $job['id'];
        return $this->action($id, 'rehearse', function () use ($id, $job, &$report) {
            $this->requireTrue(PHP_SAPI === 'cli' && defined('DB_DATABASE') && defined('DB_USERNAME'));
            $registered = $this->load('.automatic.json')[$id] ?? null;
            $this->requireTrue($registered && hash_equals($registered['sha256'], $job['sha256'])
                && $registered['timestamp'] === $job['automatic'] && $job['source'] === $this->source()
                && $this->db->query('SELECT DATABASE()')->fetch_row()[0] === DB_DATABASE);
            $meta = $this->verifiedPoint($id, $registered);
            $report['reason'] = 'version';
            $this->requireTrue($this->compatible($meta) && $meta['prefix'] === $this->prefix);
            $started = hrtime(true);
            try {
                $details = $this->probePoint($id, $job['sha256'], $meta, $report);
            } finally {
                $report['restore_ms'] = intdiv(hrtime(true)-$started,1000000);
            }
            $report += $details;
            $flag = getenv('OCN_PROBE_STOREFRONT');
            if ($meta['profile'] !== 'full') {
                $report['storefront'] = 'database';
            } elseif (in_array($flag, [false,'','0'], true)) {
                $report['storefront'] = 'disabled';
            } else {
                $started = hrtime(true);
                $report['storefront'] = 'failed';
                $report['reason'] = 'isolation';
                try {
                    $this->requireTrue($flag === '1');
                    $this->probeStorefront($id,$job['sha256'],$report);
                    $report['storefront'] = 'passed';
                } finally {
                    $report['storefront_ms'] = intdiv(hrtime(true)-$started,1000000);
                }
            }
            unset($report['reason']);
            return $details;
        });
    }

    private function probeStorefront(string $id, string $digest, array &$report): void {
        require_once __DIR__.'/transfer.php';
        require_once __DIR__.'/transfer_drill.php';
        TransferClone::isolated();
        $this->requireTrue(DB_HOSTNAME === 'localhost' && getenv('OCN_DB_DATABASE') === DB_DATABASE
            && getenv('OCN_TRANSFER_USER') !== DB_USERNAME && getenv('OCN_TRANSFER_USER') !== getenv('OCN_PROBE_USER'));
        $report['reason'] = 'seed';
        $source = new TransferSource($this->vault,$this->files(),$this->prefix,$id,$digest,true);
        $seed = new TransferSource($this->vault,$this->files(),$this->prefix,
            (string)getenv('OCN_CLONE_SEED_ID'),(string)getenv('OCN_CLONE_SEED_SHA256'),true);
        // Refuse to report a healthy boot if the saved executable code differs from the trusted baseline.
        $code = static function (TransferSource $point): array {
            $index = [];
            foreach ($point->entries() as $path=>$entry) {
                if (preg_match('/\.(php|twig)$/iD',$path) && !in_array($path,['web/config.php','web/admin/config.php'],true)
                    && !str_starts_with($path,'web/extension/ocn_backup/')) $index[$path]=$entry['sha256'];
            }
            ksort($index);
            return $index;
        };
        $report['reason'] = 'code';
        $this->requireTrue($code($source) === $code($seed));
        $report['reason'] = 'clone';
        TransferDrill::storefront($source,$seed,(string)getenv('OCN_PROBE_DIR'));
    }

    private function probePoint(string $id, string $digest, array $meta, array &$report = []): array {
        $report['reason'] = 'account';
        $user = (string)getenv('OCN_PROBE_USER');
        $password = (string)getenv('OCN_PROBE_PASSWORD');
        $this->requireTrue($user !== '' && $password !== '' && strcasecmp($user, DB_USERNAME) !== 0
            && strcasecmp($user, 'root') !== 0 && $user !== getenv('OCN_RESTORE_USER'));
        $nonce = bin2hex(random_bytes(16));
        $schema = 'ocnprobe' . $nonce;
        $this->requireTrue(strcasecmp($schema, DB_DATABASE) !== 0);
        if (!empty($meta['files'])) {
            $report['reason'] = 'directory';
            $parent = (string)getenv('OCN_PROBE_DIR');
            $this->requireTrue($parent !== '' && realpath($parent) === $parent && is_dir($parent)
                && !(fileperms($parent) & 0077) && count(scandir($parent)) === 2);
            $this->requireTrue(disk_free_space($parent) > $meta['files']['bytes'] + self::RESERVE, 'disk');
            foreach ([...$this->roots, $this->vault, getenv('OCN_RESTORE_DIR')] as $base) {
                if ($base) $this->requireTrue(!str_starts_with($parent . '/', $base . '/')
                    && !str_starts_with($base . '/', $parent . '/'));
            }
            $target = $parent . '/' . $nonce;
        }
        $report['reason'] = 'account';
        $db = new \mysqli(DB_HOSTNAME, $user, $password, '', (int)DB_PORT);
        $db->set_charset('utf8mb4');
        // Fail closed if the probe account can see any part of the live schema.
        $access = $db->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $access->execute([DB_DATABASE]);
        $access->store_result();
        $this->requireTrue($access->num_rows === 0);
        $access->close();
        $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $report['reason'] = 'version';
        $this->requireTrue($db->server_info === $meta['server']);
        $report['reason'] = 'database';
        // Never adopt or drop a pre-existing database, even after an interrupted run.
        $this->requireTrue($db->query("CREATE DATABASE `$schema` CHARACTER SET utf8mb4") === true);
        $created = false;
        try {
            $this->requireTrue($db->select_db($schema));
            $report['reason'] = 'sql';
            $result = (new Snapshot($db, $this->vault, $this->version))->restore($id, $digest);
            if (isset($target)) {
                $report['reason'] = 'files';
                $this->requireTrue(mkdir($target,0700));
                $created = true;
                $this->files()->restore($id, $meta['files'], $target);
            }
            return ['id'=>$id, 'sha256'=>$digest, 'tables'=>count($result['tables']), 'files'=>$meta['files']['count'] ?? 0];
        } finally {
            try {
                $phase = $report['reason'];
                $report['reason'] = 'cleanup';
                $db->rollback();
                $this->requireTrue($db->query("DROP DATABASE `$schema`") === true);
            } finally {
                if ($created) $this->removeTrial($target);
            }
            $report['reason'] = $phase;
        }
    }

    private function removeTrial(string $dir): void {
        clearstatcache(true);
        $this->requireTrue(realpath($dir) === $dir && is_dir($dir));
        foreach (new \FilesystemIterator($dir) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink() || !$entry->isDir()) {
                $this->requireTrue(unlink($path));
            } else {
                $this->removeTrial($path);
            }
        }
        $this->requireTrue(rmdir($dir));
    }
}
