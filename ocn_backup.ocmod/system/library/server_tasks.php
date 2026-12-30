<?php
declare(strict_types=1);
namespace OcnBackup;

trait ServerTasks {
    public static function limits(string $dir): array {
        $s=self::read($dir);
        return ['hold'=>$s['policy']['hold']??0,'pause'=>$s['policy']['pause']??0];
    }

    private static function serverView(array $s): array {
        $policy=$s['policy']??[];
        $task=$s['task']??[];
        $phase=$task?'queued':'idle';
        if (!empty($task['started'])) {
            // A dead worker releases its service lock even if it cannot update the journal.
            $lock=ControlFile::open(self::base().'/.service.lock','c');
            try {
                $phase=flock($lock,LOCK_EX|LOCK_NB)?'interrupted':'running';
            } finally { fclose($lock); }
        }
        return ['phase'=>$phase,'attempts'=>$task['attempts']??0,'started'=>$task['started']??0,
            'queued'=>$task['queued']??0,'hold'=>$policy['hold']??0,'pause'=>$policy['pause']??0,
            'hours'=>$policy['hours']??0,'providers'=>array_keys($policy['targets']??[]),
            'next'=>$policy['next']??0,'pending'=>$s['task']['kind']??'',
            'result'=>$s['server_result']??null];
    }

    private static function configure(string $dir, array $post): array {
        self::check(($post['tested']??'')==='1' && ($post['ocn_risk_ack']??'')==='1','confirmation');
        return self::exclusive($dir,static function () use ($dir,$post) {
            $s=self::change($dir,static function (array &$s) use ($post) {
                $op=$post['op'];
                self::check(empty($s['task']),'busy');
                if ($op==='policy') {
                    $get=static function (string $key,int $max) use ($post):int {
                        $value=$post[$key]??'';
                        self::check(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,3})$/D',$value) && (int)$value<=$max);
                        return (int)$value;
                    };
                    $hold=$get('hold',365);
                    $pause=$get('pause',2000);
                    $hours=$get('hours',168);
                    $targets=[];
                    if ($hours) {
                        foreach (explode(',',$post['providers']??'') as $name) {
                            self::check(in_array($name,VaultStore::PROVIDERS,true) && !empty($s['profiles'][$name]['target']));
                            $targets[$name]=$s['profiles'][$name]['target'];
                        }
                    }
                    $s['policy']=compact('hold','pause','hours','targets')+['next'=>$hours?time()+3600*$hours:0];
                    return;
                }
                if ($op==='audit') {
                    self::check(!empty($s['policy']['targets']));
                    $s['task']=['kind'=>'audit','queued'=>time()];
                    return;
                }
                self::check(in_array($op,['push','pull'],true) && !empty($s['profiles']['sftp']['target']));
                $id=$post['id']??'';
                $digest=$post['digest']??'';
                self::check(is_string($id) && preg_match('/^[a-f0-9]{32}$/D',$id)
                    && is_string($digest) && preg_match('/^[a-f0-9]{64}$/D',$digest));
                $s['task']=['kind'=>$op,'queued'=>time(),'id'=>$id,'digest'=>$digest,'target'=>$s['profiles']['sftp']['target']];
            });
            return self::view($s);
        });
    }

    public static function service(Engine $engine,?\Closure $factory=null): array {
        self::check(PHP_SAPI==='cli');
        require_once __DIR__.'/operations.php';
        $dir=self::base();
        return self::exclusive($dir,static function () use ($dir,$engine,$factory) {
            $lease=ControlFile::open($dir.'/.service.lock','c');
            try {
                self::check(flock($lease,LOCK_EX|LOCK_NB),'busy');
                return self::runService($dir,$engine,$factory);
            } finally { fclose($lease); }
        });
    }

    private static function runService(string $dir,Engine $engine,?\Closure $factory): array {
        $s=self::read($dir);
        $task=$s['task']??[];
        if (!$task && !empty($s['policy']['next']) && time()>=$s['policy']['next']) $task=['kind'=>'audit','queued'=>time()];
        if (!$task) return ['state'=>'idle'];
        $task['started']=time();
        $task['attempts']=($task['attempts']??0)+1;
        self::change($dir,static function(array &$s) use ($task) { $s['task']=$task; });
        $kind=$task['kind'];
        $ops=new Operations($engine,$factory);
        try {
            if ($kind==='audit') {
                $targets=$s['policy']['targets'];
                $r=$ops->audit(implode(',',array_keys($targets)),true,$targets);
            } else {
                self::check(!empty($task['target']));
                $r=$ops->move($kind,$task['id'],$task['digest'],true,$task['target'],$s['rate']);
            }
            $state=$r['state'];
            $reason=$state==='failed'?'verify':'';
        } catch (\Throwable $e) {
            $state='failed';
            $reason=Vault::reason($e);
        }
        $result=compact('kind','state','reason')+['at'=>time(),'attempts'=>$task['attempts'],'started'=>$task['started']];
        self::change($dir,static function (array &$s) use ($result,$kind) {
            unset($s['task']);
            $s['server_result']=$result;
            if ($kind==='audit') $s['policy']['next']=time()+3600*$s['policy']['hours'];
        });
        return $result;
    }
}
