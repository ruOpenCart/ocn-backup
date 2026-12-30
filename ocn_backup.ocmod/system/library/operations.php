<?php
declare(strict_types=1);
namespace OcnBackup;

require_once __DIR__.'/vault.php';
require_once __DIR__.'/notify.php';

final class Operations {
    public function __construct(private Engine $engine, private ?\Closure $factory=null) {}

    private function vault(string $provider): Vault {
        return new Vault($this->engine,$this->factory ? ($this->factory)($provider) : null);
    }

    // Keep the transport account separate from the receiving shop and its database.
    public function move(string $direction,string $id,string $digest,bool $tested,string $target='',int $rate=0): array {
        if (!$tested || !in_array($direction,['push','pull'],true)) throw new \InvalidArgumentException();
        $vault=$this->vault('sftp');
        if ($direction==='push') {
            foreach ($vault->run('list','sftp',target:$target,rate:$rate) as $entry) {
                if ($entry['id']===$id) return $vault->run('verify-remote','sftp',$id,$digest,false,$target,$rate);
            }
            try {
                $vault->run('seal','',$id,$digest,true);
            } catch (\RuntimeException $e) {
                if ($e->getMessage()!=='occupied') throw $e;
                $vault->run('verify','',$id,$digest);
            }
            $vault->run('upload','sftp',$id,$digest,true,$target,$rate);
            return $vault->run('verify-remote','sftp',$id,$digest,false,$target,$rate);
        }
        $result=$vault->run('download','sftp',$id,$digest,true,$target,$rate);
        $verified=$vault->run('verify','',$id,$digest);
        return ['state'=>'verified','bytes'=>$verified['bytes'],'resumed_bytes'=>$result['resumed_bytes']??0];
    }

    public function audit(string $selection,bool $queue=false,array $targets=[]): array {
        $providers=explode(',',$selection);
        if (array_diff($providers,VaultStore::PROVIDERS) || array_unique($providers)!==$providers) throw new \InvalidArgumentException();
        $at=time();
        $status=[];
        foreach ($providers as $provider) {
            try {
                $v=$this->vault($provider);
                $target=$targets[$provider]??'';
                if ($targets && !$target) throw new \RuntimeException('config');
                $list=$v->run('list',$provider,target:$target);
                if (!$list) {
                    $status[$provider]='empty';
                    continue;
                }
                $last=$list[0];
                $result=$v->run('verify-remote',$provider,$last['id'],$last['digest'],false,$target);
                $status[$provider]=$result['state']==='verified'?'verified':'failed';
            } catch (\Throwable $e) {
                $status[$provider]=Vault::reason($e);
            }
        }
        $health=$this->engine->health();
        $risks=count(array_filter($health,static fn($v)=>$v===false));
        $failed=count(array_diff($status,['verified']));
        $this->engine->saveAudit(compact('at','status','risks','failed'));
        $queued=$queue?(new Notify())->audit($at,count($status),$failed,$risks):0;
        return compact('at','status','risks','failed','queued')+['state'=>($failed||$risks)?'failed':'verified'];
    }
}
