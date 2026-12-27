<?php
declare(strict_types=1);

use OcnBackup\{Vault,VaultStore};

// Only the private Compose network and throwaway credentials from vault.ps1.
if (PHP_SAPI !== 'cli' || !isset($engine,$db,$keys,$base) || getenv('VAULT_BETA') !== '1'
    || !preg_match('/^[0-9a-f]{32}$/D', (string)getenv('TEST_S3_SECRET'))) exit(1);
$s3 = ['host'=>'object','port'=>9000,'user'=>'vaulttest','password'=>getenv('TEST_S3_SECRET'),
    'region'=>'us-east-1','bucket'=>'ocn-locked','directory'=>'store','max_bytes'=>67108864,'interval_hours'=>24];

// Independent request against the exact version. No governance bypass or
// unversioned DELETE (the latter would only create a delete marker).
$request = static function(string $method, string $path, array $input = []) use ($s3): array {
    $curl = curl_init('https://object:9000/' . $path);
    $headers = [];
    $options = [
        CURLOPT_AWS_SIGV4=>'aws:amz:us-east-1:s3', CURLOPT_USERNAME=>$s3['user'], CURLOPT_PASSWORD=>$s3['password'],
        CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>['x-amz-content-sha256: '.hash('sha256',''),...$input],
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HEADERFUNCTION=>static function ($curl, $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key,$value]=explode(':',$line,2);
                $headers[strtolower($key)] = trim($value);
            }
            return strlen($line);
        }
    ];
    if ($method === 'PUT') $options[CURLOPT_POSTFIELDS]='';
    curl_setopt_array($curl,$options);
    $reply=curl_exec($curl);
    checkVault(is_string($reply), 'MinIO TLS');
    return [curl_getinfo($curl,CURLINFO_RESPONSE_CODE),$headers,$reply];
};
checkVault($request('PUT','ocn-locked',['x-amz-bucket-object-lock-enabled: true'])[0] === 200,'Create locked bucket');
checkVault($request('PUT','ocn-regular')[0] === 200,'Create regular bucket');
// The same principal must be allowed to delete a version without retention in the same bucket.
$control = 'ocn-locked/store/control';
[$status,$head] = $request('PUT',$control);
checkVault($status === 200 && !empty($head['x-amz-version-id']) && $head['x-amz-version-id'] !== 'null',
    'Missing control version');
$control .= '?versionId='.rawurlencode($head['x-amz-version-id']);
checkVault($request('GET',$control)[0] === 200 && $request('DELETE',$control)[0] === 204
    && $request('GET',$control)[0] === 404,'Unprotected version not deleted');
echo "PASS MinIO control in same bucket, versioned GET 200, DELETE 204, GET 404\n";
$db->query("CREATE TABLE oc_lock_test (id INT PRIMARY KEY, payload LONGBLOB) ENGINE=InnoDB");
for ($i=0;$i<24;++$i) $db->query("INSERT INTO oc_lock_test VALUES ($i,REPEAT('x',160000))");
[$id,$digest] = snapshotVault($engine,'database');
$enc = "$base/.vault-$id.enc";
$hash = hash_file('sha256',$enc);
checkVault(filesize($enc)>VaultStore::PART,'At least two encrypted objects');
foreach (['s3'=>'GOVERNANCE','minio'=>'COMPLIANCE'] as $provider=>$mode) {
    $until = gmdate('Y-m-d\TH:i:s\Z', time()+3600);
    $policy = ['mode'=>$mode,'until'=>$until,'acknowledged'=>true];
    $config = ['directory'=>$provider,'object_lock'=>$policy]+$s3;
    file_put_contents("$keys/$provider.json",json_encode($config,JSON_THROW_ON_ERROR));
    $store = new VaultStore($provider,$config,$keys);
    refuseVault(fn()=>(new VaultStore($provider,['password'=>bin2hex(random_bytes(16))]+$config,$keys))->inventory(),'revoked');
    $plain = new VaultStore($provider,['bucket'=>'ocn-regular']+$config,$keys);
    refuseVault(fn()=>$plain->put("ocn-$id.end",random_bytes(128)),'remote');
    checkVault(!$plain->inventory(),'Unprotected write');
    $first = "ocn-$id-00000000.bin";
    $store->put($first,file_get_contents($enc,false,null,0,VaultStore::PART));
    $vault = new Vault($engine);
    $run = fn(string $action)=>$vault->run($action,$provider,$id,$digest,true);
    checkVault(!$run('list'),'Incomplete upload visible');
    foreach (['resume','retry'] as $attempt) {
        $upload = $run('upload');
        checkVault($upload['state'] === 'transferred' && $upload['object_lock'] === ['mode'=>$mode,'until'=>$until],$attempt);
    }
    $objects = $store->inventory();
    checkVault(count($objects) === (int)ceil(filesize($enc)/VaultStore::PART)+1,'Missing objects');
    foreach ($objects as $name=>$_) {
        $path = "ocn-locked/$provider/$name";
        [$status,$h,$bytes] = $request('GET',$path);
        $version = $h['x-amz-version-id'] ?? '';
        checkVault($status === 200 && $version !== '' && $version !== 'null'
            && $h['x-amz-object-lock-mode'] === $mode && strtotime($h['x-amz-object-lock-retain-until-date']) === strtotime($until),
            'Unconfirmed retention');
        $path .= '?versionId='.rawurlencode($version);
        [$status,,$reply] = $request('DELETE',$path);
        // MinIO's ErrObjectLocked is HTTP 400 InvalidRequest, not generic access denial.
        // A malformed request or bad credentials must never count as WORM enforcement.
        $error = new DOMDocument();
        checkVault($status === 400 && $error->loadXML($reply, LIBXML_NONET)
            && $error->documentElement->localName === 'Error', "MinIO did not refuse versioned deletion ($status)");
        $code = $error->getElementsByTagName('Code')->item(0)?->textContent;
        $message = $error->getElementsByTagName('Message')->item(0)?->textContent;
        checkVault($code === 'InvalidRequest' && str_contains((string)$message,'WORM protected'),
            'MinIO did not confirm WORM, code '.preg_replace('/[^A-Za-z]/','',(string)$code));
        [$status,$after,$data] = $request('GET',$path);
        checkVault($status === 200 && $after['x-amz-version-id'] === $version && $bytes === $data,'Protected version changed');
    }
    refuseVault(fn()=>$store->delete($first),'protected');
    unlink($enc);
    checkVault($run('download')['state']==='downloaded' && hash_file('sha256',$enc)===$hash,'Download');
    $probe = $run('probe');
    checkVault($probe['state'] === 'passed' && $probe['tables']>=160,'Trial');
    echo "PASS MinIO $mode $provider ", count($objects), " objects, versioned DELETE 400 InvalidRequest WORM protected, GET unchanged, ",
        "signed resume, retry, regular bucket rejected, download SHA-256, {$probe['tables']} tables\n";
}
