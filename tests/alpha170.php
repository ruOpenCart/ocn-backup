<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Entity,UpdateBridge,IndependentInstaller};

if (PHP_SAPI!=='cli'||!is_file('/core.tar')||getenv('OCN_ENTITY_OFFLINE_TARGET')!=='opencart'
    ||getenv('OCN_RESTORE_DATABASE')!=='probe'||getenv('ACCEPT_CASE')!=='stock'||getenv('OCN_BACKUP_DIR')!=='/var/www/vault') exit(2);
umask(0077);
chdir('/var/www/html');
require 'admin/config.php';
define('VERSION','4.1.0.4');
if(!class_exists('OcnBackup\\Writers',false)) require_once 'extension/ocn_backup/system/guard.php';
require_once 'extension/ocn_backup/system/library/runtime.php';
require_once 'extension/ocn_backup/system/library/entity.php';
require_once 'extension/ocn_backup/system/library/update_bridge.php';
function ok170(bool $v,string $label):void {if(!$v)throw new LogicException($label);}
$engine=Runtime::open(getcwd(),DB_HOSTNAME,(int)DB_PORT,DB_USERNAME,DB_PASSWORD,DB_DATABASE,DB_PREFIX);
$db=new mysqli('db','root',getenv('TEST_PASSWORD'),'opencart');
$db->set_charset('utf8mb4');
if (($argv[1]??'')==='resume') {
    copy('/tmp/orig.policy','/var/www/vault/.destinations.json');
    $db->query("UPDATE oc_setting SET value='0' WHERE store_id=0 AND `key`='config_maintenance'");
    exit;
}
$first=$engine->status()['copies'][0];
$engine->protect($first['id'],$first['sha256'],1);
$fixture=new class implements IndependentInstaller {
    public string $v='1.6.0';
    public bool $fail=true;
    public function installed():string{return $this->v;}
    public function preserve(string $expected):string{return $this->v;}
    public function install(string $zip,string $sha256,string $target):void{
        $this->v=$target;
        if($this->fail)throw new RuntimeException('switch');
    }
    public function rollback(string $receipt):void{$this->v=$receipt;}
};
$path='/tmp/fixture170.zip';
$z=new ZipArchive();
$z->open($path,ZipArchive::CREATE);
$z->addFromString('install.json',json_encode(['code'=>'ocn_backup','version'=>'1.7.0','ocn_schema'=>['from'=>['1.6.0']]]));
$z->close();
$apply=fn($sha)=>UpdateBridge::apply($engine,$fixture,$path,$sha,'1.6.0','1.7.0',$first['id'],$first['sha256']);
$sha=hash_file('sha256',$path);
foreach (['package'=>'bad','switch'=>$sha] as $expected=>$sum) {
    try{$apply($sum);throw new LogicException('not rejected');}
    catch(RuntimeException $e){ok170($e->getMessage()===$expected && $fixture->v==='1.6.0','rollback '.$e->getMessage());}
}
$fixture->fail=false;
$apply($sha);
ok170($fixture->v==='1.7.0','version');
echo "PASS adapter digest, simulated rollback, switch\n";
$db->query("DELETE FROM oc_setting WHERE store_id=0 AND `key`='config_maintenance'");
$db->query("INSERT INTO oc_setting SET store_id=0,code='config',`key`='config_maintenance',value='1',serialized=0");
foreach([97001,97002,97005,97006,97007,97008] as $id){
    $db->query("INSERT INTO probe.oc_category SET category_id=$id,parent_id=0,status=1");
    $db->query("INSERT INTO probe.oc_category_path (category_id,path_id,`level`) VALUES ($id,$id,0)");
    $db->query("INSERT INTO probe.oc_category_description SET category_id=$id,language_id=1,name='Demo'");
}
foreach([97005,97006] as $id) {
    $db->query("INSERT INTO probe.oc_seo_url SET seo_url_id=$id,store_id=0,language_id=1,`key`='path',`value`='$id',keyword='shared-path'");
}
$clone=static function (string $table,int $id)use($db){
    $row=$db->query("SELECT * FROM probe.oc_$table WHERE product_id=42 LIMIT 1")->fetch_assoc();
    if(!$row)throw new LogicException('source '.$table);
    $row['product_id']=$id;
    if($table==='product'){
        $row['image']=$id===97003?'catalog/demo/alpha170.jpg':'catalog/demo/iphone_1.jpg';
        if ($id===97003) {
            $root=getenv('OCN_RESTORE_DIR').'/web/image/catalog/demo';
            ok170(copy("$root/iphone_1.jpg","$root/alpha170.jpg"),'image seed');
        }
    }
    $fields=array_keys($row);
    $stmt=$db->prepare("INSERT INTO probe.oc_$table VALUES (".implode(',',array_fill(0,count($fields),'?')).")");
    $stmt->execute(array_values($row));
};
foreach([97003,97004] as $id){
    foreach(['product','product_description'] as $name)$clone($name,$id);
}
$db->query("INSERT INTO probe.oc_product_attribute SELECT 97003,attribute_id,language_id,text FROM probe.oc_product_attribute LIMIT 1");
$db->query("INSERT INTO probe.oc_product_option (product_option_id,product_id,option_id,required) SELECT 97003,97003,option_id,1 FROM probe.oc_product_option_value WHERE product_id=42 LIMIT 1");
$db->query("INSERT INTO probe.oc_product_option_value (product_option_value_id,product_option_id,product_id,option_id,option_value_id) SELECT 97003,97003,97003,option_id,option_value_id FROM probe.oc_product_option_value WHERE product_id=42 LIMIT 1");
try{Entity::batch('product','1,1',1,'plan');throw new LogicException('duplicates');}catch(InvalidArgumentException){}
putenv('OCN_WORKER_PAUSE_MS=2001');
ok170(!$engine->health()['config'],'pause cap');
putenv('OCN_WORKER_PAUSE_MS=5');
putenv('OCN_MIN_HOLD_DAYS=10');
foreach(['category'=>'97001,97002','product'=>'97003,97004'] as $kind=>$ids){
    $plan=Entity::batch($kind,$ids,1,'plan');
    if($plan['state']!=='ready'){
        foreach(explode(',',$ids) as $id) echo json_encode(Entity::admin($kind,(int)$id,null,'')['blockers']),"\n";
        throw new LogicException('plan '.$kind);
    }
    $digest=$plan['digest'];
    $job=Entity::batch($kind,$ids,1,'prepare',$digest);
    try{$apply($sha);throw new LogicException('no lock');}catch(RuntimeException $e){ok170($e->getMessage()==='busy','lock');}
    $point=$job['id'];
    $job=$engine->worker($point);
    ok170($job['state']==='done','worker');
    ok170($engine->overview()['holds'][$point]>time()+9*86400,'minimum protection');
    try{$engine->delete($point,true);throw new LogicException('unprotected');}catch(RuntimeException){}
    $review=Entity::batch($kind,$ids,1,'review',$digest,$point);
    ok170($review['state']==='reviewed','review');
    if ($kind==='product') {
        $step=Entity::batch($kind,$ids,1,'step',$digest,$point);
        ok170($step['state']==='progress' && $step['completed']===[97003],'step');
        unset($step);
        $again=Entity::batch($kind,$ids,1,'resume',$digest,$point);
        ok170($again['state']==='reviewed' && $again['outcomes'][97003]==='applied' && $again['outcomes'][97004]==='unknown','resume');
        echo "PASS resume after first commit\n";
    }
    $result=Entity::batch($kind,$ids,1,$kind==='product'?'step':'apply',$digest,$point);
    ok170(count($result['completed'])===2,'commit');
    ok170(Entity::batch($kind,$ids,1,'plan')['state']==='blocked','occupied');
    $out=Entity::batch($kind,$ids,1,'outcome','',$point);
    ok170(array_values($out['outcomes'])===['applied','applied'],'outcome');
    echo "PASS batch $kind, guarded copy, replay blocked, outcomes\n";
}
foreach(['product_option','product_option_value','product_attribute'] as $name){
    ok170((int)$db->query("SELECT COUNT(*) FROM oc_$name WHERE product_id=97003")->fetch_row()[0]===1,$name);
}
ok170(hash_file('sha256','image/catalog/demo/alpha170.jpg')===hash_file('sha256',getenv('OCN_RESTORE_DIR').'/web/image/catalog/demo/alpha170.jpg'),'restored image');
$delta=$engine->compare($first['id'],$point,$first['sha256'],$job['sha256'])['file_delta'];
ok170($delta['changed']>0 && $delta['same']>0,'delta');
echo "PASS components and file delta ",json_encode($delta),"\n";

$ids='97005,97006';
$plan=Entity::batch('category',$ids,1,'plan');
$job=Entity::batch('category',$ids,1,'prepare',$plan['digest']);
$engine->worker($job['id']);
$result=Entity::batch('category',$ids,1,'apply',$plan['digest'],$job['id']);
ok170($result['state']==='stopped' && $result['completed']===[97005] && $result['unconfirmed']===[97006],'partial');
echo "PASS stop on secondary conflict, no silent replay\n";

$check=Entity::batch('category',$ids,1,'outcome','',$job['id']);
ok170($check['outcomes'][97005]==='applied' && $check['outcomes'][97006]==='unknown','partial result');
$events=\OcnBackup\RestoreHistory::report(getenv('OCN_BACKUP_DIR'),null,null);
ok170($events['rows'][0]['state']==='unknown','partial not applied');
try{Entity::batch('category','97005,97002',1,'outcome','',$job['id']);throw new LogicException('mismatch');}catch(RuntimeException){}
ok170($check['reason']==='conflict' && $check['details'][97006]==='blocked','conflict');
ok170(Entity::batch('category',$ids,1,'resume',$plan['digest'],$job['id'])['state']==='stopped','no replay');
$file='/var/www/vault/.destinations.json';
copy($file,'/tmp/orig.policy');
$config=json_decode(file_get_contents($file),true);
$config['task']=['kind'=>'audit','queued'=>time()-90,'started'=>time()-60,'attempts'=>1];
file_put_contents($file,json_encode($config));
echo "PASS group outcome bound to original list and no false success\n";
