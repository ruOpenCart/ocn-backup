<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntitySafety {
    private ?Engine $journal = null;
    private string $operation = '';

    private static function adminEngine(): Engine {
        if (!defined('DIR_CATALOG') || getenv('OCN_ENTITY_OFFLINE_TARGET') !== DB_DATABASE
            || !getenv('OCN_RESTORE_DIR') || !getenv('OCN_ENTITY_PASSWORD')) throw new \InvalidArgumentException();
        return Runtime::open(dirname(DIR_APPLICATION), DB_HOSTNAME, (int)DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PREFIX);
    }

    private static function scope(string $type, int $id, int $operator, string $digest): string {
        if (!isset(self::TABLES[$type]) || $id < 1 || $operator < 1 || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new \InvalidArgumentException();
        }
        return hash('sha256', serialize([$type,$id,$operator,$digest]));
    }

    public static function prepare(string $type, int $id, int $operator, string $digest): array {
        return self::adminEngine()->enqueueSafety(self::scope($type,$id,$operator,$digest));
    }

    public static function review(string $type, int $id, int $operator, string $digest, string $point, string $fields = ''): array {
        $job = self::adminEngine()->safetyStatus($point,self::scope($type,$id,$operator,$digest));
        if ($job['state'] !== 'done') return $job;
        $plan = self::admin($type,$id,null,'',fields:$fields);
        if (($plan['digest'] ?? null) !== $digest) {
            $plan['state'] = 'blocked';
            $plan['blockers'][] = 'changed';
            unset($plan['digest']);
            return $plan;
        }
        $plan['checkpoint'] = ['id'=>$point,'digest'=>$job['sha256']];
        return $plan;
    }

    private static function operationKey(string $type, int $id, int $operator, string $point, bool $undo): string {
        if (!isset(self::TABLES[$type]) || $id < 1 || $operator < 1 || !preg_match('/^[a-f0-9]{32}$/D',$point)) {
            throw new \InvalidArgumentException();
        }
        return hash('sha256', serialize([DB_HOSTNAME, DB_PORT, DB_DATABASE, DB_PREFIX, $type,$id,$operator,$point,$undo]));
    }

    public static function outcome(string $type, int $id, int $operator, string $point, bool $undo): array {
        $engine = self::adminEngine();
        $key = self::operationKey($type,$id,$operator,$point,$undo);
        $state = 'unknown';
        $engine->whileIdle(static function () use ($engine,$type,$id,$key,&$state) {
            $entry = $engine->entityJournal($key);
            if (!$entry) return;
            if ($entry['state'] !== 'pending') {
                $state = $entry['state'];
                return;
            }
            // A new SERIALIZABLE session waits for in-flight row locks. Never replay DML.
            $state = Writers::pause(static function () use ($type,$id,$entry) {
                $db = new \mysqli(DB_HOSTNAME, getenv('OCN_ENTITY_USER'), getenv('OCN_ENTITY_PASSWORD'), DB_DATABASE, (int)DB_PORT);
                try {
                    $db->set_charset('utf8mb4');
                    $db->query("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO', innodb_lock_wait_timeout=10");
                    $db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
                    $db->begin_transaction();
                    $job = new self($db, (string)getenv('OCN_RESTORE_DATABASE'), DB_DATABASE, DB_PREFIX, $type, $id,
                        new EntityImages('', dirname(DIR_APPLICATION)));
                    $job->maintenance();
                    $actual = $job->storeDigest();
                    if (hash_equals($entry['after'], $actual)) return $entry['success'];
                    if (hash_equals($entry['before'], $actual)) return 'unchanged';
                    return 'unknown';
                } finally {
                    $db->close();
                }
            });
            if ($state !== 'unknown') {
                $entry['state'] = $state;
                $engine->entityJournal($key,$entry);
            }
        });
        if ($state !== 'unknown' && !$engine->entityJournal(hash('sha256','batch-point|'.$point))) {
            RestoreHistory::record((string)getenv('OCN_BACKUP_DIR'),$point,$type,$state,$undo,resolve:true);
        }
        return ['state'=>$state,'point'=>$point];
    }

    private function commitEntity(array $receipt, bool $undo): void {
        $entry = ['state'=>'pending','success'=>$undo ? 'undone' : 'applied',
            'before'=>$receipt[$undo ? 'after' : 'before'], 'after'=>$receipt[$undo ? 'before' : 'after']];
        if ($entry['before'] === $entry['after'] || $this->journal->entityJournal($this->operation)) {
            throw new \RuntimeException('duplicate');
        }
        $this->journal->entityJournal($this->operation,$entry);
        // From here on, even a thrown exception cannot prove rollback.
        if (!$this->db->commit()) throw new \RuntimeException('commit');
        $entry['state'] = $entry['success'];
        $this->journal->entityJournal($this->operation,$entry);
    }
}
