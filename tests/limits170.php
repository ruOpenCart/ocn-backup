<?php
declare(strict_types=1);
require_once __DIR__.'/../ocn_backup.ocmod/system/library/runtime.php';
use OcnBackup\{Engine,Files,Snapshot};
function check170(bool $ok):void {if(!$ok)throw new LogicException('check failed');}
$before=['entries'=>['web/a'=>['sha256'=>'x'],'web/b'=>['sha256'=>'b'],'web/d'=>['sha256'=>'d']]];
$after=['entries'=>['web/a'=>['sha256'=>'a'],'web/c'=>['sha256'=>'c'],'web/d'=>['sha256'=>'d'],'web/e'=>['sha256'=>'e']]];
check170(Files::delta('',$before,'',$after)===['added'=>2,'removed'=>1,'changed'=>1,'same'=>1]);
check170(Files::delta('',$after,'',$before)===['added'=>1,'removed'=>2,'changed'=>1,'same'=>1]);
check170(Files::delta('',$after,'',$after)['same']===4);
check170(Snapshot::compatible('1.6.0','1.7.0-rc.1')&&!Snapshot::compatible('1.7.0-rc.1','1.6.0'));
foreach (['1.5.0','1.6.0','1.7.0-alpha.1','1.7.0-beta.1','1.7.0-rc.1'] as $v) check170(Snapshot::compatible($v,'1.7.0-rc.1'));
foreach (['1.7.0-rc.2','1.7.0','2.0.0',''] as $v) check170(!Snapshot::compatible($v,'1.7.0-rc.1'));
$limit=new ReflectionMethod(Engine::class,'limitOption');
foreach([0,365] as $days){
    putenv("OCN_MIN_HOLD_DAYS=$days");
    check170($limit->invoke(null,'OCN_MIN_HOLD_DAYS',365)===$days);
}
foreach(['-1','366','1.5','bad'] as $raw){
    putenv("OCN_MIN_HOLD_DAYS=$raw");
    try{$limit->invoke(null,'OCN_MIN_HOLD_DAYS',365);throw new LogicException('accepted');}
    catch(RuntimeException $e){check170($e->getMessage()==='config');}
}
echo "PASS file delta forward/reverse/equal, reader versions, hold policy bounds\n";
