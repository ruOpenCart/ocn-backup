<?php
declare(strict_types=1);

namespace OcnBackup;

use mysqli;

/** Called only under vault, directory and DB locks. No DELETE, UPDATE or DROP. */
final class TransferSql {
    private string $checkpoint;

    public function __construct(private string $vault, string $target) {
        $this->checkpoint = "$vault/.restore-sql-" . hash('sha256',$target) . '.json';
    }

    public function run(mysqli $db, TransferSource $source, array $tables, string $confirm, bool $apply): int {
        $names = array_keys(array_intersect_key($source->ranges,array_flip($tables)));
        $sql = fopen("$this->vault/$source->id/data.sql",'rb');
        try {
            foreach ($names as $name) {
                $ddl = self::ddl($sql,$source,$name);
                Transfer::check(isset($source->meta['tables'][$name]['rows_sha256'])
                    && preg_match('/\n\) ENGINE=InnoDB\b/i',$ddl) === 1,'sql_resume_unsupported');
            }
            $existing = array_column($db->query('SHOW TABLES')->fetch_all(),0);
            $done = 0;
            if (file_exists($this->checkpoint) || is_link($this->checkpoint)) {
                Transfer::check(Snapshot::regularFile($this->checkpoint) && filesize($this->checkpoint) <= 1024,'checkpoint');
                $saved = json_decode(file_get_contents($this->checkpoint),true,4,JSON_THROW_ON_ERROR);
                $journal = $saved['journal'];
                Transfer::check($saved['confirm'] === $confirm && preg_match('/^recovery_[0-9a-f]{32}$/D',$journal)
                    && in_array($journal,$existing,true),'checkpoint');
                $status = $db->query("SHOW CREATE TABLE $journal")->fetch_row()[1];
                Transfer::check(str_contains($status,"\n) ENGINE=InnoDB "),'checkpoint');
                foreach ($db->query("SELECT step FROM $journal ORDER BY step") as $row) {
                    Transfer::check((int)$row['step'] === ++$done && $done <= count($names),'checkpoint');
                }
                $allowed = array_slice($names,0,$done+1);
                Transfer::check(!array_diff($existing,[$journal],$allowed)
                    && !array_diff(array_slice($names,0,$done),$existing),'database_occupied');
                foreach ($allowed as $i=>$name) {
                    if (in_array($name,$existing,true)) self::verify($db,$source,$name,$i === $done);
                }
            } else {
                Transfer::check(!$existing,'database_occupied');
                if (!$apply) return 0;
                $journal = 'recovery_'.bin2hex(random_bytes(16));
                TransferResume::write($this->checkpoint,compact('confirm','journal'));
                $db->query("CREATE TABLE $journal (step INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB");
                Transfer::check(!$db->warning_count,'checkpoint');
            }
            if (!$apply) return $done;
            for ($i=$done; $i<count($names); ++$i) {
                $name = $names[$i];
                if (!in_array($name,$existing,true)) {
                    $db->query(self::ddl($sql,$source,$name));
                    self::verify($db,$source,$name,true);
                }
                $db->begin_transaction();
                try {
                    foreach ($source->values($name) as $values) {
                        $db->query("INSERT INTO `$name` VALUES (".implode(',',$values).")");
                        Transfer::check($db->affected_rows === 1 && !$db->warning_count,'row');
                    }
                    self::verify($db,$source,$name,false);
                    // Both the rows and the completion record survive a lost COMMIT reply together.
                    $db->query("INSERT INTO $journal VALUES (".($i+1).")");
                    Transfer::check($db->affected_rows === 1 && !$db->warning_count,'checkpoint');
                    $db->commit();
                } catch (\Throwable $e) {
                    try { $db->rollback(); } catch (\Throwable) {}
                    throw $e;
                }
            }
            Transfer::check(unlink($this->checkpoint),'checkpoint');
            return $done;
        } finally {
            fclose($sql);
        }
    }

    private static function ddl($sql, TransferSource $source, string $name): string {
        Transfer::check(fseek($sql,$source->ranges[$name]['start']) === 0,'seek');
        $ddl = stream_get_contents($sql,$source->meta['tables'][$name]['ddl_bytes']);
        Transfer::check(hash_equals($source->ranges[$name]['ddl_sha256'],hash('sha256',$ddl)),'integrity');
        return $ddl;
    }

    private static function verify(mysqli $db, TransferSource $source, string $name, bool $empty): void {
        $ddl = $db->query("SHOW CREATE TABLE `$name`")->fetch_row()[1].";\n";
        Transfer::check(hash_equals($source->ranges[$name]['ddl_sha256'],hash('sha256',$ddl)),'schema');
        if ($empty) {
            Transfer::check(!$db->query("SELECT 1 FROM `$name` LIMIT 1")->num_rows,'database_occupied');
            return;
        }
        $keys = [];
        foreach ($db->query("SHOW INDEX FROM `$name` WHERE Key_name='PRIMARY'") as $key) {
            $keys[(int)$key['Seq_in_index']] = '`'.str_replace('`','``',$key['Column_name']).'`';
        }
        Transfer::check((bool)$keys,'schema');
        ksort($keys);
        $result = $db->query("SELECT * FROM `$name` ORDER BY ".implode(',',$keys),MYSQLI_USE_RESULT);
        $hash = hash_init('sha256');
        $count = 0;
        while ($row = $result->fetch_row()) {
            hash_update($hash,serialize($row));
            ++$count;
        }
        $result->free();
        $expected = $source->meta['tables'][$name];
        Transfer::check($count === $expected['rows'] && hash_equals($expected['rows_sha256'],hash_final($hash)),'integrity');
    }
}
