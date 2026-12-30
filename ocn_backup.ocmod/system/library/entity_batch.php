<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntityBatch {
    public static function candidates(string $type,string $term): array {
        if (!in_array($type,['product','category'],true) || strlen($term)>128) throw new \InvalidArgumentException();
        $engine=self::adminEngine();
        $source=(string)getenv('OCN_RESTORE_DATABASE');
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$source) || strcasecmp(DB_DATABASE,$source)===0
            || !preg_match('/^[a-zA-Z0-9_]+$/D',DB_PREFIX)) throw new \RuntimeException('source');
        $engine->whileIdle(static function () use ($source,$type,$term,&$rows) {
            $db=new \mysqli(DB_HOSTNAME,getenv('OCN_ENTITY_USER'),getenv('OCN_ENTITY_PASSWORD'),DB_DATABASE,(int)DB_PORT);
            try {
                $db->set_charset('utf8mb4');
                $p=DB_PREFIX;
                $table=$p.$type;
                $id=$type.'_id';
                $stmt=$db->prepare("SELECT d.$id,MIN(d.name) FROM `$source`.`{$table}_description` d
                    JOIN `$source`.`$table` b ON b.$id=d.$id LEFT JOIN `$table` t ON t.$id=d.$id
                    WHERE t.$id IS NULL AND (d.$id=? OR LOCATE(?,d.name)>0) GROUP BY d.$id ORDER BY d.$id LIMIT 41");
                $stmt->execute([ctype_digit($term)?(int)$term:0,$term]);
                $stmt->bind_result($key,$name);
                $rows=[];
                while ($stmt->fetch()) $rows[]=['id'=>(int)$key,'name'=>$name];
            } finally { $db->close(); }
        });
        return ['rows'=>array_slice($rows,0,40),'more'=>count($rows)>40];
    }

    public static function batch(string $type, string $selection, int $operator, string $phase,
        string $expected = '', string $point = ''): array {
        if (!in_array($type,['product','category'],true) || $operator < 1
            || !preg_match('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9}){1,9}$/D',$selection)
            || !in_array($phase,['plan','prepare','review','apply','step','resume','outcome'],true)) throw new \InvalidArgumentException();
        $ids = array_map('intval',explode(',',$selection));
        if (max($ids)>2147483647 || array_unique($ids)!==$ids) throw new \InvalidArgumentException();
        $engine = self::adminEngine();
        $batchKey=hash('sha256','batch-point|'.$point);
        $members=hash('sha256',serialize([$operator,$type,$ids]));
        $saved=$point!==''?$engine->entityJournal($batchKey):null;
        if ($phase==='resume' && !$saved) $phase='review';
        if ($phase==='outcome' || $phase==='resume') {
            if (($engine->entityJournal($batchKey)['members']??null)!==$members) throw new \RuntimeException('group');
            $states=[];
            foreach ($ids as $id) $states[$id]=self::outcome($type,$id,$operator,$point,false)['state'];
            $details=$states;
            foreach ($ids as $id) {
                if ($states[$id]==='unknown' && !$engine->entityJournal(self::operationKey($type,$id,$operator,$point,false))) {
                    $details[$id]=($saved['blocked']??0)===$id?'blocked':'waiting';
                }
            }
            if (!array_diff($states,['applied'])) {
                RestoreHistory::record((string)getenv('OCN_BACKUP_DIR'),$point,$type,'applied',false,resolve:true);
            }
            $reason=match(true) {
                !array_diff($states,['applied'])=>'complete',
                in_array('unknown',$details,true)=>'uncertain',
                in_array('unchanged',$details,true)=>'unchanged',
                isset($saved['blocked'])=>'conflict',
                ($saved['until']??0)<time()=>'expired',
                default=>'review'
            };
            $report=['outcomes'=>$states,'details'=>$details,'reason'=>$reason];
            if ($phase==='resume' && $reason==='review' && isset($saved['plans']) && $saved['until']>=time()
                && hash_equals($expected,$saved['digest']) && in_array('unknown',$states,true)) {
                foreach ($ids as $id) {
                    if ($states[$id]==='applied') continue;
                    if ($engine->entityJournal(self::operationKey($type,$id,$operator,$point,false))) {
                        return ['state'=>'stopped']+$report;
                    }
                }
                return ['state'=>'reviewed','point'=>$point,'digest'=>$expected]+$report;
            }
            return ['state'=>$reason==='conflict'?'stopped':'review']+$report;
        }
        $rows = $plans = [];
        if ($phase==='step' && $saved) {
            if (($saved['members']??null)!==$members || !isset($saved['plans']) || isset($saved['blocked']) || $saved['until']<time()) throw new \RuntimeException('expired');
            $plans=$saved['plans'];
        } else foreach ($ids as $id) {
            $item=self::admin($type,$id,null,'');
            $rows[]=['id'=>$id,'state'=>$item['state'],'counts'=>$item['components']];
            $plans[$id]=$item['digest'];
        }
        if (in_array(null,$plans,true)) return ['state'=>'blocked','rows'=>$rows];
        $digest=hash('sha256',serialize([$type,$operator,$plans]));
        if ($phase==='plan') return compact('rows','digest')+['state'=>'ready'];
        if (!hash_equals($digest,$expected)) throw new \RuntimeException('changed');
        $scope=hash('sha256','batch|'.$digest);
        if ($phase==='prepare') return $engine->enqueueSafety($scope);
        $job=$engine->safetyStatus($point,$scope);
        if ($job['state']!=='done') return $job;
        if ($phase==='review') return compact('rows','point','digest')+['state'=>'reviewed'];
        $done=[];
        $prior=0;
        if ($saved) foreach ($ids as $id) {
            if (($engine->entityJournal(self::operationKey($type,$id,$operator,$point,false))['state']??'')==='applied') ++$prior;
        }
        $engine->whileIdle(static function () use ($engine,$job,$point,$type,$plans,$operator,&$done,&$uncertain,$scope,$batchKey,$members,$phase,$digest) {
            $engine->safetyStatus($point,$scope);
            $engine->assertSafetyCopy($point,$job['sha256']);
            $vault=(string)getenv('OCN_BACKUP_DIR');
            $saved=$engine->entityJournal($batchKey);
            if (!$saved) {
                $engine->entityJournal($batchKey,compact('members','plans','digest')+['until'=>time()+86400]);
                RestoreHistory::record($vault,$point,$type,'unknown',false);
            } elseif ($phase!=='step' || $saved['members']!==$members || !hash_equals($saved['digest'],$digest)
                || isset($saved['blocked']) || $saved['until']<time()) throw new \RuntimeException('duplicate');
            foreach ($plans as $id=>$hash) {
                $key=self::operationKey($type,$id,$operator,$point,false);
                $entry=$engine->entityJournal($key);
                if ($entry) {
                    if ($entry['state']!=='applied') { $uncertain=$id; break; }
                    $done[]=$id;
                    continue;
                }
                try {
                    $row=Writers::pause(static fn()=>self::process((string)getenv('OCN_RESTORE_DATABASE'),
                        DB_DATABASE,DB_PREFIX,$type,$id,$hash,'TESTED_BACKED_UP_OFFLINE',dirname(DIR_APPLICATION),
                        getenv('OCN_RESTORE_DIR').'/web/image',DB_HOSTNAME,(int)DB_PORT,
                        (string)getenv('OCN_ENTITY_USER'),(string)getenv('OCN_ENTITY_PASSWORD'),true,null,$engine,$key));
                    if ($row['state']!=='applied') throw new \RuntimeException('blocked');
                    $done[]=$id;
                    if ($phase==='step') break;
                } catch (\Throwable) {
                    if (!$engine->entityJournal($key)) {
                        $group=$engine->entityJournal($batchKey);
                        $group['blocked']=$id;
                        $engine->entityJournal($batchKey,$group);
                    }
                    $uncertain=$id;
                    break;
                }
            }
            if (count($done)===count($plans)) RestoreHistory::record($vault,$point,$type,'applied',false,resolve:true);
        });
        return ['state'=>count($done)===count($ids)?'applied':($phase==='step' && count($done)>$prior?'progress':'stopped'),
            'digest'=>$digest,'point'=>$point,'completed'=>$done,
            'unconfirmed'=>array_values(array_diff($ids,$done)),'uncertain'=>$uncertain??null];
    }
}
