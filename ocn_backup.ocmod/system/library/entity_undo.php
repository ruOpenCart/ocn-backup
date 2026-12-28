<?php
declare(strict_types=1);

namespace OcnBackup;

trait EntityUndo {
    // Stream the whole store, excluding volatile session rows just like Snapshot.
    // A false conflict on an unordered table is safer than undoing a later edit.
    private function storeDigest(): string {
        $hash = hash_init('sha256');
        hash_update($hash, serialize([$this->target, $this->prefix, $this->type, $this->id, DB_HOSTNAME, DB_PORT]));
        $tables = $this->db->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetch_all();
        sort($tables);
        $metadata = $this->db->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, EXTRA FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION');
        foreach ($metadata as $column) {
            if (!str_starts_with($column['TABLE_NAME'], $this->prefix)) continue;
            if (stripos($column['EXTRA'], 'INVISIBLE') !== false) throw new \RuntimeException('column');
            hash_update($hash, serialize($column));
        }
        foreach ($tables as [$name]) {
            if (!str_starts_with($name, $this->prefix) || $name === $this->prefix.'session') continue;
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) throw new \RuntimeException('name');
            $keys = [];
            foreach ($this->db->query("SHOW INDEX FROM `$name` WHERE Key_name='PRIMARY'") as $key) {
                $keys[(int)$key['Seq_in_index']] = '`'.str_replace('`','``',$key['Column_name']).'`';
            }
            ksort($keys);
            $by = $keys ? ' ORDER BY '.implode(',', $keys) : '';
            hash_update($hash, serialize([$name,$keys]));
            $rows = $this->db->query("SELECT * FROM `$name`$by", MYSQLI_USE_RESULT);
            try {
                while ($row = $rows->fetch_row()) hash_update($hash, serialize($row));
            } finally {
                $rows->free();
            }
        }
        return hash_final($hash);
    }

    private function maintenance(): void {
        $settings = $this->table($this->target,'setting');
        $rows = $this->query("SELECT value FROM $settings WHERE store_id=0 AND `key`='config_maintenance'");
        if (count($rows)!==1 || (string)$rows[0]['value']!=='1') throw new \RuntimeException('offline');
    }

    private function reverseInsert(array $receipt): array {
        if (!hash_equals($receipt['after'], $this->storeDigest())) throw new \RuntimeException('changed');
        $conditions = [];
        foreach (self::TABLES[$this->type] as $name) {
            $this->inspect($name, true);
            if ($this->blockers || $this->query('SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
                WHERE REFERENCED_TABLE_SCHEMA=? AND REFERENCED_TABLE_NAME=? LIMIT 1',
                [$this->target, $this->prefix.$name])) throw new \RuntimeException('dependencies');
            [$where,$args] = $this->condition($name);
            $table = $this->table($this->target,$name);
            $rows = $this->query("SELECT * FROM $table WHERE $where LIMIT 5001 FOR UPDATE", $args);
            if ($this->blockers || count($rows)!==$receipt['counts'][$this->prefix.$name]) throw new \RuntimeException('changed');
            $this->rows[$name] = $rows;
            if ($rows) $conditions[] = [$table,$where,$args,count($rows)];
        }
        foreach (array_reverse($conditions) as [$table,$where,$args,$count]) {
            $stmt = $this->db->prepare("DELETE FROM $table WHERE $where");
            $stmt->execute($args);
            if ($stmt->affected_rows!==$count || $this->db->warning_count) throw new \RuntimeException('delete');
        }
        if (!hash_equals($receipt['before'], $this->storeDigest())) throw new \RuntimeException('different');
        if (!$this->db->commit()) throw new \RuntimeException('commit');
        return ['state'=>'undone','checkpoint'=>$receipt['checkpoint']];
    }
}
