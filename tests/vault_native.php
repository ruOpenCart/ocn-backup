<?php
declare(strict_types=1);

use OcnBackup\{Vault, VaultStore};

if (PHP_SAPI !== 'cli' || !isset($engine) || getenv('OCN_CLOUD_MODE') !== 'mock'
    || !is_file('/clientkey/host.pub') || !is_file('/tls/rustfs_cert.pem') || !getenv('TEST_S3_SECRET')) exit(1);
$host = explode(' ',file_get_contents('/clientkey/host.pub'));
$pin = base64_encode(hash('sha256',base64_decode($host[1],true),true));
copy('/clientkey/sftp.key', "$keys/sftp.key");
chmod("$keys/sftp.key",0600);
$ops = ['directory'=>'store','max_bytes'=>1073741824,'interval_hours'=>24];
$ssh = $ops + ['host'=>'openssh','user'=>'vault','host_sha256'=>$pin];
$s3 = ['host'=>'object','port'=>9000,'user'=>'vaulttest','password'=>getenv('TEST_S3_SECRET'),
    'region'=>'us-east-1','bucket'=>'ocn-test'];
$store = new VaultStore('sftp',$ssh,$keys);
checkVault(!$store->inventory(),'OpenSSH listing');
refuseVault(fn()=>(new VaultStore('sftp',['host_sha256'=>base64_encode(random_bytes(32))]+$ssh,$keys))->inventory(),'revoked');
echo "PASS OpenSSH authenticated SFTP and foreign host pin rejected\n";
$curl = curl_init('https://object:9000/ocn-test');
curl_setopt_array($curl, [CURLOPT_AWS_SIGV4=>'aws:amz:us-east-1:s3', CURLOPT_USERNAME=>$s3['user'],
    CURLOPT_PASSWORD=>$s3['password'], CURLOPT_CUSTOMREQUEST=>'PUT',CURLOPT_POSTFIELDS=>'',
    CURLOPT_HTTPHEADER=>['x-amz-content-sha256: '.hash('sha256','')],CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_TIMEOUT=>15, CURLOPT_PROXY=>'']);
$reply = curl_exec($curl);
$code = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
checkVault($reply !== false && $code === 200, "Bucket creation ($code)");
foreach (['s3','minio'] as $provider) {
    $config = ['directory'=>$provider]+$ops+$s3;
    checkVault(!(new VaultStore($provider,$config,$keys))->inventory(),'Initial S3 inventory');
    refuseVault(fn()=>(new VaultStore($provider,['password'=>bin2hex(random_bytes(16))]+$config,$keys))->inventory(),'revoked');
    echo "PASS RustFS $provider correct SigV4 accepted, incorrect signing key rejected\n";
}
[$old,$oldDigest] = snapshotVault($engine, 'database');
sleep(1);
[$id,$digest] = snapshotVault($engine, 'database');
foreach (['sftp','s3','minio'] as $provider) {
    $config = $provider === 'sftp' ? $ssh : ['directory'=>$provider]+$ops+$s3;
    file_put_contents("$keys/$provider.json",json_encode($config, JSON_THROW_ON_ERROR));
    $store = new VaultStore($provider,$config,$keys);
    $vault = new Vault($engine);
    $run = fn(string $action, string $point='',string $sha='')=>$vault->run($action,$provider,$point,$sha,true);
    if ($provider === 'sftp') {
        // Simulate a lost connection part-way through the payload and marker.
        foreach ([".ocn-$old-00000000.bin.part",".ocn-$old.end.part"] as $partial) {
            $curl = curl_init("sftp://openssh/store/$partial");
            $chunk = random_bytes(128);
            curl_setopt_array($curl, [CURLOPT_USERNAME=>'vault',CURLOPT_SSH_AUTH_TYPES=>CURLSSH_AUTH_PUBLICKEY,
                CURLOPT_SSH_PRIVATE_KEYFILE=>"$keys/sftp.key", CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256=>$pin,
                CURLOPT_UPLOAD=>true,CURLOPT_INFILESIZE=>128,CURLOPT_TIMEOUT=>10,CURLOPT_PROXY=>'',
                CURLOPT_READFUNCTION=>static function ($curl,$file,$size) use (&$chunk): string {
                    $part = substr($chunk,0,$size);
                    $chunk = substr($chunk,$size);
                    return $part;
                }]);
            checkVault(curl_exec($curl) === true, 'Stage test fixture');
        }
        checkVault(!$store->inventory(), 'Staging visible');
    }
    $run('upload',$old,$oldDigest);
    $run('upload',$id,$digest);
    $run('upload',$id,$digest);
    checkVault(count($run('list'))===2,'Real list');
    $path = "$base/.vault-$id.enc";
    $hash = hash_file('sha256',$path);
    unlink($path);
    $run('download',$id,$digest);
    checkVault(hash_file('sha256',$path)===$hash,'Download digest');
    $probe = $run('tick');
    checkVault($probe['state'] === 'passed' && $probe['last'] === $id && $probe['tables'] >= 159 && $probe['rows'] > 100,'Real trial');
    refuseVault(fn()=>$run('delete',$id,$digest),'protected');
    file_put_contents("$keys/$provider.json",json_encode(['directory'=>'different']+$config, JSON_THROW_ON_ERROR));
    checkVault($run('status')['state'] === 'pending','Target inherited prior trial');
    file_put_contents("$keys/$provider.json",json_encode($config, JSON_THROW_ON_ERROR));
    $store->delete("ocn-$old-00000000.bin");
    checkVault(array_column($run('list'),'id') === [$id],'Incomplete point exposed');
    checkVault($run('probe')['last'] === $id,'Retry after partial deletion');
    $run('delete',$old,$oldDigest);
    checkVault(array_column($run('list'),'id') === [$id],'Real deletion');
    echo "PASS native $provider upload, resume, list, download, probe {$probe['tables']} tables {$probe['rows']} rows, protect, delete\n";
}
