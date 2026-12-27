<?php
declare(strict_types=1);
namespace OcnBackup;

require_once __DIR__.'/control_file.php';

final class Monitor {
    private static function vault(): string {
        $path = (string)getenv('OCN_BACKUP_DIR');
        $web = realpath(defined('DIR_APPLICATION') ? dirname(DIR_APPLICATION) : (string)getenv('OCN_WEBROOT'));
        if (!$path || !$web || !is_dir($path) || realpath($path) !== $path
            || (fileperms($path) & 0077) || str_starts_with("$path/",rtrim($web,'/').'/')) {
            throw new \RuntimeException('storage');
        }
        return $path;
    }

    private static function read(string $path): array {
        $stream = ControlFile::open($path,'rb');
        try {
            $data = stream_get_contents($stream,1025);
            if (strlen($data)>1024) throw new \RuntimeException('size');
            return json_decode($data,true,4,JSON_THROW_ON_ERROR);
        } finally {
            fclose($stream);
        }
    }

    public static function startup(): ?array {
        try {
            $path = self::vault().'/.startup.json';
            if (!file_exists($path)) return null;
            $row = self::read($path);
            if (!is_int($row['at'] ?? null) || $row['at'] > time() || $row['at'] <= 0
                || !in_array($row['state'] ?? null,['running','passed','failed'],true)
                || !preg_match('/^[a-f0-9]{64}$/D',$row['sha256'] ?? '')) throw new \RuntimeException('state');
            if (isset($row['scope']) && !preg_match('/^[a-f0-9]{64}$/D',$row['scope'])) throw new \RuntimeException('scope');
            return array_intersect_key($row,array_flip(['at','state','sha256','scope']));
        } catch (\Throwable) {
            return ['state'=>'invalid'];
        }
    }

    public static function scheduled(Transfer $transfer, array $request, int $hours): array {
        Transfer::check($hours>=1 && $hours<=720 && preg_match('/^[a-f0-9]{64}$/D',$request['sha256'] ?? ''),'schedule');
        // A different job, reference store or target cannot reuse a previous pass.
        ksort($request);
        $scope = hash('sha256',json_encode([$request,getenv('OCN_CLONE_SEED_ID'),getenv('OCN_CLONE_SEED_SHA256'),
            getenv('OCN_TRANSFER_DIR'),getenv('OCN_TRANSFER_HOST'),getenv('OCN_PREFIX'),
            \Opencart\System\Library\Extension\OcnBackup\Kit\Package::current()->version()], JSON_THROW_ON_ERROR));
        $path = self::vault().'/.startup.json';
        $lock = ControlFile::open($path.'.lock','c');
        try {
            Transfer::check(flock($lock,LOCK_EX|LOCK_NB),'busy');
            $previous = self::startup();
            if ($previous && $previous['state']==='passed' && $previous['sha256']===$request['sha256']
                && ($previous['scope'] ?? null)===$scope && time()-$previous['at'] < $hours*3600) {
                return ['state'=>'skipped','next'=>$previous['at']+$hours*3600];
            }
            $save = static function(string $state) use ($path,$request,$scope): void {
                $tmp = $path.'.'.bin2hex(random_bytes(8));
                $json = json_encode(['at'=>time(),'state'=>$state,'sha256'=>$request['sha256'],'scope'=>$scope],JSON_THROW_ON_ERROR);
                try {
                    if (file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$path)) throw new \RuntimeException('write');
                } finally {
                    if (is_file($tmp)) unlink($tmp);
                }
            };
            $save('running');
            try {
                $result = $transfer->drill($request);
                Transfer::check($result['state']==='passed' && $result['cleanup'] && $result['catalog'] && $result['admin_form'],'startup');
                $save('passed');
                return $result;
            } catch (\Throwable $error) {
                $save('failed');
                throw $error;
            }
        } finally {
            fclose($lock);
        }
    }

    public static function report(array $overview): array {
        $startup = self::startup();
        $full = null;
        foreach ($overview['copies'] as $point) {
            if ($point['profile']==='full' && $point['consistency']==='frozen') {
                $full = $point;
                break;
            }
        }
        $match = $full && ($startup['sha256'] ?? '')===$full['sha256'] && $startup['at']>=strtotime($full['completed']);
        return ['at'=>time(),'backup'=>$full ? strtotime($full['completed']) : 0,
            'startup'=>$match ? $startup['state'] : 'unknown','tested'=>$match ? $startup['at'] : 0,
            'free'=>$overview['usage']['free'] ?? null,'failed'=>($overview['job']['state'] ?? '')==='failed'];
    }

    public static function fleet(): array {
        $rows = [];
        try {
            $path = self::vault().'/monitor';
            if (!file_exists($path)) return [];
            if (!is_dir($path) || realpath($path)!==$path || (fileperms($path)&0077)) throw new \RuntimeException('monitor');
            foreach (new \DirectoryIterator($path) as $file) {
                if (!preg_match('/^([A-Za-z0-9_-]{1,32})\.json$/D',$file->getFilename(),$m)) continue;
                if (count($rows)>=100) throw new \RuntimeException('limit');
                try {
                    $data = self::read($file->getPathname());
                    foreach (['at','backup','tested'] as $field) {
                        if (!is_int($data[$field] ?? null) || $data[$field]<0 || $data[$field]>time()) throw new \RuntimeException('timestamp');
                    }
                    if (!is_bool($data['failed'] ?? null) || !is_int($data['free'] ?? null) || $data['free']<0
                        || !in_array($data['startup'] ?? '',['passed','failed','running','unknown'],true)
                        || max($data['tested'],$data['backup'])>$data['at']
                        || ($data['startup']==='passed' && (!$data['backup'] || $data['tested']<$data['backup']))) throw new \RuntimeException('report');
                    $state = time()-$data['at']>86400 ? 'stale' : ($data['failed'] ? 'failed' : $data['startup']);
                    $rows[] = ['name'=>$m[1],'state'=>$state]+array_intersect_key($data,array_flip(['at','backup','tested','free']));
                } catch (\Throwable) {
                    $rows[] = ['name'=>$m[1],'state'=>'invalid'];
                }
            }
        } catch (\Throwable) {
            $rows[] = ['name'=>'—','state'=>'invalid'];
        }
        return $rows;
    }
}
