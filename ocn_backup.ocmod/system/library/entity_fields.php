<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntityFields {
    private function cardRows(string $database): array {
        $card = [];
        $bytes = 0;
        foreach (self::CARD as $name=>[$key,$columns]) {
            $this->inspect($name);
            $table = $this->table($database,$name);
            $order = $key ?: 'product_id';
            $rows = $this->query("SELECT * FROM $table WHERE product_id=? ORDER BY $order LIMIT 201",[$this->id]);
            if (count($rows)>200) throw new \RuntimeException('size');
            foreach ($rows as $row) {
                $index = $key ? (int)$row[$key] : 0;
                $bytes += strlen(serialize($row));
                if ($bytes>2097152 || isset($card[$name][$index])) throw new \RuntimeException('card');
                $card[$name][$index]=$row;
            }
        }
        return $card;
    }

    private function writeFields(array $changes): void {
        foreach ($changes as [$name,$index,$column,$value]) {
            if (!isset(self::CARD[$name]) || !in_array($column,self::CARD[$name][1],true)) {
                throw new \RuntimeException('field');
            }
            $key = self::CARD[$name][0];
            $table = $this->table($this->target,$name);
            $where = 'product_id=?'.($key ? " AND `$key`=?" : '');
            $stmt = $this->db->prepare("UPDATE $table SET `$column`=? WHERE $where");
            $stmt->execute($key ? [$value,$this->id,$index] : [$value,$this->id]);
            if ($stmt->affected_rows!==1 || $this->db->warning_count) throw new \RuntimeException('update');
        }
    }

    private function undoFields(array $receipt): array {
        if (!hash_equals($receipt['after'],$this->storeDigest())) throw new \RuntimeException('changed');
        $this->writeFields(json_decode(base64_decode($receipt['fields'],true),true,8,JSON_THROW_ON_ERROR));
        if (!hash_equals($receipt['before'],$this->storeDigest())) throw new \RuntimeException('different');
        $this->commitEntity($receipt,true);
        return ['state'=>'undone','checkpoint'=>$receipt['checkpoint']];
    }

    private function fields(string $selection, ?string $digest, string $confirmation, array $location): array {
        if ($this->type!=='product' || strlen($selection)>8192) throw new \InvalidArgumentException();
        $compare = $selection==='compare';
        $selected = $compare ? [] : explode(',',$selection);
        $from = $this->cardRows($this->source);
        $to = $this->cardRows($this->target);
        if (!isset($from['product'],$to['product'])) $this->blockers[]='missing_entity';
        $expected = $to;
        $diff = $writes = $reverse = $tables = [];
        foreach (self::CARD as $name=>[$key,$columns]) {
            $indices = array_keys(($from[$name]??[])+($to[$name]??[]));
            $writable = [];
            foreach ($this->db->query('SHOW FULL COLUMNS FROM '.$this->table($this->target,$name)) as $meta) {
                if (in_array('update',explode(',',$meta['Privileges']),true)) $writable[]=$meta['Field'];
            }
            foreach ($indices as $i) {
                $old = $to[$name][$i]??null;
                $new = $from[$name][$i]??null;
                $language = '';
                $matched = true;
                if ($name==='product_description') {
                    $codes=[];
                    foreach ([$this->source,$this->target] as $db) {
                        $codes[]=$this->query('SELECT code FROM '.$this->table($db,'language').' WHERE language_id=?',[$i])[0]['code']??'';
                    }
                    $language = $codes[0];
                    $matched = $language!=='' && $language===$codes[1];
                }
                foreach ($columns as $column) {
                    $code = "$name.$i.$column";
                    $current = $old[$column]??null;
                    $backup = $new[$column]??null;
                    $chosen = in_array($code,$selected,true);
                    if (!$compare && !$chosen) continue;
                    $reason = '';
                    if (!$old || !$new) $reason='row';
                    elseif (!$matched) $reason='language';
                    elseif (!in_array($column,$writable,true)) $reason='permission';
                    if ($column==='image' && $backup && ($compare || $chosen)) {
                        $images = $compare ? clone $this->images : $this->images;
                        $images->add($backup);
                        if ($images->blockers) $reason='image';
                        elseif ($current===$backup && $images->files[$backup]['action']==='create') $reason='missing';
                    }
                    if ($current===$backup && !in_array($reason,['image','missing'],true)) continue;
                    $diff[] = compact('code','column','current','backup','reason','language');
                    if (!$chosen || $reason) continue;
                    $writes[]=[$name,$i,$column,$backup];
                    $reverse[]=[$name,$i,$column,$current];
                    $expected[$name][$i][$column]=$backup;
                    $tables[$this->prefix.$name][$i]=true;
                }
            }
        }
        if (count($writes)!==count($selected)) $this->blockers[]='changed';
        $plan=['source'=>$this->source,'target'=>$this->target,'type'=>'product','id'=>$this->id,
            'tables'=>array_map('count',$tables),'files'=>array_values($this->images->files),'fields'=>$diff];
        if ($compare && !$this->blockers && $digest===null) return $plan+['state'=>'compare'];
        $hash=hash('sha256',serialize([$plan,$from,$to,$this->schema,$location,$selection]));
        if ($digest!==null && (!hash_equals($hash,$digest) || $confirmation!=='TESTED_BACKED_UP_OFFLINE')) {
            $this->blockers[]='changed';
        }
        $original=json_encode($reverse,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($original)>32768) $this->blockers[]='size';
        if (!$writes || $this->blockers) return $plan+['state'=>'blocked','blockers'=>$this->blockers];
        if ($digest!==null) {
            $before=$this->storeDigest();
            $this->writeFields($writes);
            if ($this->cardRows($this->target)!==$expected) throw new \RuntimeException('different');
            $plan['receipt']=['before'=>$before,'after'=>$this->storeDigest(),'fields'=>base64_encode($original)];
            try {
                $this->images->publish();
            } catch (\Throwable $error) {
                $this->images->cleanup();
                throw $error;
            }
            $this->commitEntity($plan['receipt'],false);
        }
        return $plan+['state'=>$digest===null?'ready':'applied','digest'=>$hash,'blockers'=>[]];
    }
}
