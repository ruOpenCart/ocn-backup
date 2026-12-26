<?php
declare(strict_types=1);

namespace OcnBackup;

// Only the point registered by the scheduler is eligible for unattended SQL import.
trait Probe {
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
                    && !(fileperms($parent) & 0077) && count(scandir($parent)) === 2
                    && disk_free_space($parent) > $meta['files']['bytes'] + self::RESERVE);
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
                $result = (new Snapshot($db, $this->vault, $this->version))->restore($id, $job['sha256']);
                if (isset($target)) {
                    $this->requireTrue(mkdir($target,0700));
                    $created = true;
                    $this->files()->restore($id, $meta['files'], $target);
                }
                return ['id'=>$id, 'tables'=>count($result['tables']), 'files'=>$meta['files']['count'] ?? 0];
            } finally {
                try {
                    $db->rollback();
                    $this->requireTrue($db->query("DROP DATABASE `$schema`") === true);
                } finally {
                    if ($created) $this->removeTrial($target);
                }
            }
        });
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
