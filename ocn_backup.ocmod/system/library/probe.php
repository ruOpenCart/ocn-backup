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

    public function rehearse(array $job): array {
        $id = $job['id'];
        return $this->action($id, 'rehearse', function () use ($id, $job) {
            $this->requireTrue(PHP_SAPI === 'cli' && defined('DB_DATABASE') && defined('DB_USERNAME'));
            $registered = $this->load('.automatic.json')[$id] ?? null;
            $this->requireTrue($registered && hash_equals($registered['sha256'], $job['sha256'])
                && $registered['timestamp'] === $job['automatic'] && $job['source'] === $this->source()
                && $this->db->query('SELECT DATABASE()')->fetch_row()[0] === DB_DATABASE);
            $meta = $this->verifiedPoint($id, $registered);
            $this->requireTrue($this->compatible($meta) && $meta['prefix'] === $this->prefix);
            return $this->probePoint($id, $job['sha256'], $meta);
        });
    }

    private function probePoint(string $id, string $digest, array $meta): array {
        $user = (string)getenv('OCN_PROBE_USER');
        $password = (string)getenv('OCN_PROBE_PASSWORD');
        $this->requireTrue($user !== '' && $password !== '' && strcasecmp($user, DB_USERNAME) !== 0
            && strcasecmp($user, 'root') !== 0 && $user !== getenv('OCN_RESTORE_USER'));
        $nonce = bin2hex(random_bytes(16));
        $schema = 'ocnprobe' . $nonce;
        $this->requireTrue(strcasecmp($schema, DB_DATABASE) !== 0);
        if (!empty($meta['files'])) {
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
        $db = new \mysqli(DB_HOSTNAME, $user, $password, '', (int)DB_PORT);
        $db->set_charset('utf8mb4');
        // Fail closed if the probe account can see any part of the live schema.
        $access = $db->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $access->execute([DB_DATABASE]);
        $access->store_result();
        $this->requireTrue($access->num_rows === 0);
        $access->close();
        $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
        $this->requireTrue($db->server_info === $meta['server']);
        // Never adopt or drop a pre-existing database, even after an interrupted run.
        $this->requireTrue($db->query("CREATE DATABASE `$schema` CHARACTER SET utf8mb4") === true);
        $created = false;
        try {
            $this->requireTrue($db->select_db($schema));
            $result = (new Snapshot($db, $this->vault, $this->version))->restore($id, $digest);
            if (isset($target)) {
                $this->requireTrue(mkdir($target,0700));
                $created = true;
                $this->files()->restore($id, $meta['files'], $target);
            }
            return ['id'=>$id, 'sha256'=>$digest, 'tables'=>count($result['tables']), 'files'=>$meta['files']['count'] ?? 0];
        } finally {
            try {
                $db->rollback();
                $this->requireTrue($db->query("DROP DATABASE `$schema`") === true);
            } finally {
                if ($created) $this->removeTrial($target);
            }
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
