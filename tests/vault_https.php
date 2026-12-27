<?php
declare(strict_types=1);

use OcnBackup\VaultStore;

if (PHP_SAPI !== 'cli' || getenv('OCN_CLOUD_MODE') !== 'mock' || getcwd() !== '/var/www/html'
    || getenv('OCN_VAULT_KEYS') !== '/var/www/vkeys') exit(1);
umask(0077);
ini_set('zend.exception_ignore_args','1');
require '/ocn_backup.ocmod/system/library/vault.php';
$base = '/var/www/vkeys';
function httpsCheck(bool $ok, string $reason): void {
    if (!$ok) throw new LogicException($reason);
}
if (($argv[1] ?? '') === 'server') {
    $context = stream_context_create(['ssl'=>['local_cert'=>"$base/ca.pem",'local_pk'=>"$base/ca.key"]]);
    $server = stream_socket_server('tls://127.0.0.1:0',$code,$message,STREAM_SERVER_BIND|STREAM_SERVER_LISTEN,$context);
    echo explode(':',stream_socket_get_name($server,false))[1], "\n";
    $items = $retention = [];
    while (true) {
        $socket = @stream_socket_accept($server, 8);
        if (!$socket) continue; // Deliberate hostname mismatch.
        stream_set_timeout($socket, 3);
        [$method,$request] = explode(' ', fgets($socket));
        $h = [];
        while ($line = trim(fgets($socket))) {
            [$key,$value] = explode(':',$line,2);
            $h[strtolower($key)] = trim($value);
        }
        $len = (int)($h['content-length'] ?? 0);
        $body = '';
        while (strlen($body)<$len) {
            $chunk = fread($socket,$len-strlen($body));
            httpsCheck(is_string($chunk) && $chunk !== '', 'Empty body');
            $body .= $chunk;
        }
        $s3 = str_starts_with($request,'/ocn-test/');
        $auth = $h['authorization'] ?? '';
        if ($s3) {
            httpsCheck(str_starts_with($auth,'AWS4-HMAC-SHA256 Credential=test/')
                && str_contains($auth,'/eu-central-1/s3/aws4_request') && ($h['x-amz-content-sha256'] ?? '') === hash('sha256',$body),
                'S3 signature header missing');
        } else {
            httpsCheck(str_starts_with($auth,'Basic '), 'DAV auth missing');
        }
        $result = '';
        $status = 200;
        $extra = '';
        $name = basename($request);
        if ($method === 'PROPFIND') {
            httpsCheck($request === '/store/' && $h['depth'] === '1','DAV depth');
            $status = 207;
            $result = '<multistatus xmlns="DAV:">';
            foreach ($items as $key=>$_) $result .= "<response><href>/store/$key</href></response>";
            $result .= '</multistatus>';
        } elseif ($method === 'GET' && str_contains($request, '?list-type=')) {
            $result = '<ListBucketResult><IsTruncated>false</IsTruncated>';
            foreach ($items as $key=>$_) $result .= "<Contents><Key>store/$key</Key></Contents>";
            $result .= '</ListBucketResult>';
        } elseif ($method === 'PUT') {
            httpsCheck(($h['if-none-match'] ?? '') === '*', 'Conditional PUT');
            if (isset($h['x-amz-object-lock-mode'])) {
                httpsCheck($s3 && !isset($h['x-amz-bypass-governance-retention'])
                    && $h['x-amz-checksum-sha256'] === base64_encode(hash('sha256',$body,true))
                    && $h['x-amz-sdk-checksum-algorithm'] === 'SHA256', 'Missing signed checksum');
                foreach (['x-amz-object-lock-mode','x-amz-object-lock-retain-until-date','x-amz-checksum-sha256'] as $key) {
                    httpsCheck(str_contains($auth, $key), "Unsigned header $key");
                }
                $extra = "x-amz-version-id: local-version\r\n";
                $retention[$name] = $extra . "X-Amz-Object-Lock-Mode: {$h['x-amz-object-lock-mode']}\r\n"
                    . "x-amz-object-lock-retain-until-date: {$h['x-amz-object-lock-retain-until-date']}\r\n";
            }
            $items[$name] = $body;
        } elseif ($method === 'DELETE') {
            unset($items[$name]);
        } elseif ($method === 'GET') {
            $result = $items[$name];
            $extra = $retention[$name] ?? '';
        } else throw new LogicException('Unexpected method');
        fwrite($socket,"HTTP/1.1 $status OK\r\n{$extra}Connection: close\r\nContent-Length: ".strlen($result)."\r\n\r\n".$result);
        fclose($socket);
    }
}
$process = proc_open([PHP_BINARY,__FILE__,'server'],[1=>['pipe','w']],$pipes);
try {
    $port = (int)fgets($pipes[1]);
    $config = ['host'=>'localhost','port'=>$port,'directory'=>'store','region'=>'eu-central-1','bucket'=>'ocn-test',
        'user'=>'test','password'=>bin2hex(random_bytes(20))];
    $object = 'ocn-' . bin2hex(random_bytes(16)) . '.end';
    $payload = random_bytes(1024);
    foreach (['webdav','s3','minio'] as $provider) {
        $store = new VaultStore($provider, $config, $base);
        if ($provider !== 'webdav' && !defined('CURLOPT_AWS_SIGV4')) {
            try { $store->inventory(); throw new LogicException('SigV4 fallback'); }
            catch (RuntimeException $error) { httpsCheck($error->getMessage() === 'unsupported','Wrong error'); }
            echo "PASS $provider unsupported without CURLOPT_AWS_SIGV4\n";
            continue;
        }
        $store->put($object,$payload);
        httpsCheck(isset($store->inventory()[$object]) && $store->get($object) === $payload,'TLS transfer');
        $store->delete($object);
        httpsCheck(!$store->inventory(),'TLS delete');
        echo "PASS native curl TLS $provider headers, PUT, list, GET, DELETE\n";
    }
    if (defined('CURLOPT_AWS_SIGV4')) {
        $policy = ['acknowledged'=>true, 'mode'=>'GOVERNANCE','until'=>gmdate('Y-m-d\TH:i:s\Z', time()+3600)];
        $locked = new VaultStore('s3', ['object_lock'=>$policy]+$config, $base);
        $locked->put($object, $payload);
        httpsCheck($locked->readback($object) === $payload, 'Signed lock confirmation');
        echo "PASS TLS SigV4 signed Object Lock mode, retention and SHA-256, versioned readback\n";
    }
    $bad = new VaultStore('webdav', ['host'=>'127.0.0.1']+$config, $base);
    try { $bad->inventory(); throw new LogicException('Wrong TLS host accepted'); }
    catch (RuntimeException $error) { httpsCheck($error->getMessage() === 'revoked','Wrong TLS error'); }
    echo "PASS native curl TLS wrong hostname refused\n";
} finally {
    proc_terminate($process);
    fclose($pipes[1]);
    proc_close($process);
}
