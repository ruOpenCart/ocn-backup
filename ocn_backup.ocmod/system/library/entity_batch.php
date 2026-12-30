<?php
declare(strict_types=1);
namespace OcnBackup;

trait EntityBatch {
    public static function batch(string $type, string $selection, int $operator, string $phase,
        string $expected = '', string $point = ''): array {
        if (!in_array($type,['product','category'],true) || $operator < 1
            || !preg_match('/^[1-9]\d{0,9}(?:,[1-9]\d{0,9}){1,9}$/D',$selection)
            || !in_array($phase,['plan','prepare','review','apply','outcome'],true)) throw new \InvalidArgumentException();
        $ids = array_map('intval',explode(',',$selection));
        if (max($ids)>2147483647 || array_unique($ids)!==$ids) throw new \InvalidArgumentException();
        $engine = self::adminEngine();
        $batchKey=hash('sha256','batch-point|'.$point);
        $members=hash('sha256',serialize([$operator,$type,$ids]));
        if ($phase==='outcome') {
            if (($engine->entityJournal($batchKey)['members']??null)!==$members) throw new \RuntimeException('group');
            $states=[];
            foreach ($ids as $id) $states[$id]=self::outcome($type,$id,$operator,$point,false)['state'];
            if (!array_diff($states,['applied'])) {
                RestoreHistory::record((string)getenv('OCN_BACKUP_DIR'),$point,$type,'applied',false,resolve:true);
            }
            return ['state'=>'review','outcomes'=>$states];
        }
        $rows = $plans = [];
        foreach ($ids as $id) {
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
        $engine->whileIdle(static function () use ($engine,$job,$point,$type,$plans,$operator,&$done,&$uncertain,$scope,$batchKey,$members) {
            $engine->safetyStatus($point,$scope);
            $engine->assertSafetyCopy($point,$job['sha256']);
            $vault=(string)getenv('OCN_BACKUP_DIR');
            foreach ($plans as $id=>$hash) {
                $key=self::operationKey($type,$id,$operator,$point,false);
                if ($engine->entityJournal($key)) throw new \RuntimeException('duplicate');
            }
            if ($engine->entityJournal($batchKey)) throw new \RuntimeException('duplicate');
            $engine->entityJournal($batchKey,['members'=>$members]);
            RestoreHistory::record($vault,$point,$type,'unknown',false);
            foreach ($plans as $id=>$hash) {
                $key=self::operationKey($type,$id,$operator,$point,false);
                try {
                    $row=Writers::pause(static fn()=>self::process((string)getenv('OCN_RESTORE_DATABASE'),
                        DB_DATABASE,DB_PREFIX,$type,$id,$hash,'TESTED_BACKED_UP_OFFLINE',dirname(DIR_APPLICATION),
                        getenv('OCN_RESTORE_DIR').'/web/image',DB_HOSTNAME,(int)DB_PORT,
                        (string)getenv('OCN_ENTITY_USER'),(string)getenv('OCN_ENTITY_PASSWORD'),true,null,$engine,$key));
                    if ($row['state']!=='applied') break;
                    $done[]=$id;
                } catch (\Throwable) {
                    $uncertain=$id;
                    break;
                }
            }
            if (count($done)===count($plans)) RestoreHistory::record($vault,$point,$type,'applied',false,resolve:true);
        });
        return ['state'=>count($done)===count($ids)?'applied':'stopped','completed'=>$done,
            'unconfirmed'=>array_values(array_diff($ids,$done)),'uncertain'=>$uncertain??null];
    }
}
