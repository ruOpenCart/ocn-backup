<?php
declare(strict_types=1);
use OcnBackup\{Runtime,Writers};
use Opencart\System\Engine\Registry;
use Opencart\System\Library\DB;
use Opencart\Catalog\Model\Checkout\Order;

const SHOP='/srv/initial/web';
const VAULT='/srv/large-vault';
const GALLERY=16000;
if (getenv('OCN_LARGE_TEST')!=='isolated' || getenv('OCN_BACKUP_DIR')!==VAULT || getenv('OCN_DB_HOST')!=='db'
    || getenv('OCN_DB_DATABASE')!=='opencart' || getenv('OCN_RESTORE_DATABASE')!=='probe' || getenv('OCN_BACKUP_QUIET_CHECK')!=='1') exit(2);
function checkActive(bool $ok,string $label): void {
    if (!$ok) throw new LogicException($label);
}
function checkGuard(): void {
    checkActive((new ReflectionClass(Writers::class))->getFileName()==='/opt/backup/system/guard.php' && Writers::active(VAULT),'guard');
}
umask(0077);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
if (PHP_SAPI==='cli-server') {
    checkActive($_SERVER['REMOTE_ADDR']==='127.0.0.1' && $_SERVER['REQUEST_METHOD']==='POST','local request');
    checkGuard();
    $number=filter_var($_POST['seq']??null,FILTER_VALIDATE_INT);
    checkActive($number>0 && $number<50000,'sequence');
    require SHOP.'/config.php';
    foreach (['system/engine/registry','system/engine/model','system/library/db','system/library/db/mysqli','catalog/model/checkout/order'] as $path) {
        require SHOP.'/'.$path.'.php';
    }
    $db=new DB('mysqli',DB_HOSTNAME,DB_USERNAME,DB_PASSWORD,DB_DATABASE,(string)DB_PORT);
    $registry=new Registry();
    $registry->set('db',$db);
    $model=new Order($registry);
    $registry->set('model_checkout_order',$model);
    $details=[];
    foreach (['payment','shipping'] as $prefix) {
        foreach (explode(' ','address_id firstname lastname company address_1 address_2 city postcode country country_id zone zone_id address_format method') as $field) {
            $details[$prefix.'_'.$field]='';
        }
    }
    $value=10+$number;
    $db->query('START TRANSACTION');
    try {
        $orderId=$model->addOrder($details+[
            'subscription_id'=>0,'invoice_prefix'=>'QA','store_id'=>0,'store_name'=>'Active130','store_url'=>'http://shop/',
            'customer_id'=>0,'customer_group_id'=>1,'firstname'=>'Synthetic','lastname'=>'Buyer','email'=>'buyer@example.test',
            'telephone'=>'','comment'=>"sample-$number",'total'=>$value,'affiliate_id'=>0,'commission'=>0,'marketing_id'=>0,
            'tracking'=>'','language_id'=>1,'language_code'=>'en-gb','currency_id'=>1,'currency_code'=>'USD','currency_value'=>1,
            'ip'=>'127.0.0.1','forwarded_ip'=>'','user_agent'=>'Fixture','accept_language'=>'en',
            'products'=>[['product_id'=>40,'master_id'=>0,'name'=>'Sample','model'=>'SYNTHETIC','quantity'=>1,'price'=>$value,'total'=>$value,'tax'=>0,'reward'=>0]],
            'totals'=>[['extension'=>'opencart','code'=>'total','title'=>'Total','value'=>$value,'sort_order'=>1]]
        ]);
        $db->query("UPDATE oc_product SET quantity=quantity-1, price=$value WHERE product_id=40");
        checkActive($db->countAffected()===1,'stock update');
        $db->query('COMMIT');
    } catch (Throwable $e) {
        $db->query('ROLLBACK');
        throw $e;
    }
    echo json_encode([$number,$orderId]);
    exit;
}
checkActive(PHP_SAPI==='cli','CLI');
require '/opt/backup/system/library/runtime.php';
if (($argv[1]??'')==='capture') {
    checkGuard();
    $engine=Runtime::open(SHOP,'db',3306,'root',getenv('OCN_DB_PASSWORD'),'opencart','oc_');
    $job=$engine->start('full',[],['gzip'=>true]);
    do {$job=$engine->step($job['id'],$job['cursor']);} while ($job['state']==='verifying');
    checkActive($job['state']==='done' && $job['consistency']==='frozen','snapshot');
    file_put_contents('/handoff/result',json_encode([$job['id'],$job['sha256']]));
    exit;
}
function buyer(int $seq): int {
    $ctx=stream_context_create(['http'=>['method'=>'POST','ignore_errors'=>true,'timeout'=>10,'header'=>'Content-Type: application/x-www-form-urlencoded','content'=>"seq=$seq"]]);
    $body=file_get_contents('http://127.0.0.1:8713/active130.php',false,$ctx);
    if (str_contains($http_response_header[0],' 503 ')) {
        checkActive(in_array('Retry-After: 30',$http_response_header,true),'retry hint');
        return 0;
    }
    checkActive(str_contains($http_response_header[0],' 200 ') && is_string($body),'order response');
    [$serial,$order]=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    checkActive($serial===$seq && is_int($order) && $order>401,'order');
    return $order;
}
function verifyOrders(mysqli $db,string $schema,array $expected): string {
    $count=count($expected);
    $rows=$db->query("SELECT o.order_id,o.comment,o.total,p.price,p.quantity,p.product_id,t.value
        FROM $schema.oc_order o LEFT JOIN $schema.oc_order_product p ON o.order_id=p.order_id
        LEFT JOIN $schema.oc_order_total t ON o.order_id=t.order_id
        WHERE o.store_name='Active130' ORDER BY o.order_id")->fetch_all();
    checkActive(count($rows)===$count,'accepted order count in '.$schema);
    foreach ($rows as $index=>[$id,$comment,$total,$price,$qty,$product,$value]) {
        $seq=$index+1;
        checkActive((int)$id===$expected[$index] && $comment==="sample-$seq" && (int)$total===10+$seq && $price===$total
            && $value===$total && $qty==='1' && $product==='40','order detail');
    }
    $stock=$db->query("SELECT quantity,price FROM $schema.oc_product WHERE product_id=40")->fetch_row();
    checkActive((int)$stock[0]===50000-$count && (int)$stock[1]===10+$count,'stock and price');
    foreach (['order_total','order_product'] as $table) {
        checkActive((int)$db->query("SELECT COUNT(*) FROM $schema.oc_$table WHERE order_id>401")->fetch_row()[0]===$count,'orphan lines');
    }
    return hash('sha256',serialize([$rows,$stock]));
}
$root='/tmp/active130';
checkActive(mkdir($root,0700) && copy(__FILE__,"$root/active130.php"),'driver');
$db=new mysqli('db','root',getenv('OCN_DB_PASSWORD'),'opencart');
$db->query('UPDATE oc_product SET quantity=50000, price=10 WHERE product_id=40');
checkActive($db->affected_rows===1,'stock seed');
$gallery=SHOP.'/image/catalog/active130';
checkActive(mkdir($gallery,0700),'gallery');
for ($i=0;$i<GALLERY;$i++) {
    if (!($i%500)) mkdir($gallery.'/'.intdiv($i,500),0700);
    $payload=str_repeat(hash('sha256',(string)$i,true),64);
    checkActive(file_put_contents($gallery.'/'.intdiv($i,500).'/'.$i.'.bin',$payload)===2048,'seed gallery');
}
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:8713','-t',$root],[1=>['file','/dev/null','w'],2=>['file','/tmp/active130-http.log','w']],$pipes);
checkActive(is_resource($server),'server');
try {
    for ($i=0;$i<200;$i++) {
        if ($socket=@fsockopen('127.0.0.1',8713,$errno,$error,0.2)) {fclose($socket);break;}
        usleep(10000);
    }
    $orders=[buyer(1)];
    $child=proc_open([PHP_BINARY,'-d','memory_limit=128M',__FILE__,'capture'],[],$pipes);
    checkActive(is_resource($child),'child');
    try {
        $start=hrtime(true);
        while (!is_file(VAULT.'/.scan-active')) {
            checkActive(proc_get_status($child)['running'] && hrtime(true)-$start<120000000000,'missing quiet pass');
            usleep(1000);
        }
        $denied=0;
        $cut=0;
        do {
            $order=buyer(count($orders)+1);
            if (!$order) {
                if (!$denied) $cut=count($orders);
                $denied++;
            } else {
                $orders[]=$order;
                if ($denied && count($orders)>=$cut+10) break;
            }
            usleep(15000);
        } while (hrtime(true)-$start<180000000000);
        checkActive(proc_close($child)===0,'capture completed');
    } finally {
        if (is_resource($child)) {proc_terminate($child);proc_close($child);}
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
checkActive($denied>0 && $cut>1 && count($orders)>$cut,'writer admission phases');
printf("PASS native order model, quiet scan invalidated, HTTP 200=%d HTTP 503=%d, retry hint, accepted before pin=%d after=%d\n",count($orders),$denied,$cut,count($orders)-$cut);
[$id,$digest]=json_decode(file_get_contents('/handoff/result'),true);
$before=verifyOrders($db,'opencart',$orders);
$trial=Runtime::open(SHOP,'db',3306,'trial',getenv('OCN_RESTORE_PASSWORD'),'probe','oc_');
$out=$trial->restore($id,$digest,'opencart');
$prefix=array_slice($orders,0,$cut);
verifyOrders($db,'probe',$prefix);
checkActive($before===verifyOrders($db,'opencart',$orders),'source unchanged');
checkActive($out['files']>=GALLERY,'file coverage');
for ($i=0;$i<GALLERY;$i++) {
    $path='/image/catalog/active130/'.intdiv($i,500).'/'.$i.'.bin';
    $payload=str_repeat(hash('sha256',(string)$i,true),64);
    checkActive(file_get_contents(SHOP.$path)===$payload && file_get_contents('/srv/rehearsal/web'.$path)===$payload,'files differ');
}
printf("PASS %d tables %d files, exact ordered prefix of %d orders / lines / totals, stock and price consistent, %d source orders unchanged, %d files compared to fixture\n",count($out['tables']),$out['files'],$cut,count($orders),GALLERY);
