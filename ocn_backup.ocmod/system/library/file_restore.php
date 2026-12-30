<?php
declare(strict_types=1);
namespace OcnBackup;

trait FileRestore {
    private function fileTarget(string $path, bool $code): string {
        [$area,$relative]=explode('/',$path,2);
        $this->requireTrue(in_array($area,['web','storage'],true) && !preg_match('~(?:^|/)\.|[\\\\:\x00-\x1f]|//~',$relative)
            && !preg_match('~(?:^|/)(?:config(?:-dist)?\.php|php\.ini|ocn_backup|vendor)(?:/|$)~i',$relative),'protected');
        $media=preg_match('~^image/catalog/.+\.(?:jpe?g|png|webp|gif|avif|ico)$~iD',$relative);
        $document=preg_match('~^(?:upload|download)/.+$~D',$relative)
            && !preg_match('~\.(?:php\d*|phar|phtml|cgi|pl|shtml|htaccess|ini)(?:\.|$)~i',$relative);
        $asset=preg_match('~^(?:catalog|extension|admin)/.+\.(?:css|woff2?|ttf|jpe?g|gif|png|webp)$~iD',$relative);
        $script=$code && getenv('OCN_FILE_CODE_RESTORE')==='1'
            && preg_match('~^(?:catalog|extension|admin|system)/.+\.(?:php|twig|js)$~iD',$relative);
        $this->requireTrue($area==='storage' ? $document : ($media || $asset || $script || $relative==='robots.txt'),'protected');
        if (!$script) $this->requireTrue(!preg_match('~\.(?:php\d*|phar|phtml|cgi|pl|shtml)(?:\.|/|$)~i',$relative),'protected');
        $target=$this->roots[$area==='storage'?1:0].'/'.$relative;
        $this->requireTrue(!str_starts_with($target.'/',$this->vault.'/'),'protected');
        return $target;
    }

    private function localFile(string $target): ?array {
        clearstatcache(true);
        $this->requireTrue(realpath(dirname($target))===dirname($target) && is_dir(dirname($target))
            && !is_link($target),'path');
        if (!file_exists($target)) return null;
        $stream=ControlFile::open($target,'rb','path');
        try {
            $stat=fstat($stream);
            $hash=hash_init('sha256');
            $this->requireTrue(hash_update_stream($hash,$stream)===$stat['size'],'changed');
            return ['bytes'=>$stat['size'],'sha256'=>hash_final($hash),'mode'=>$stat['mode']&0777,
                'ino'=>$stat['ino'],'dev'=>$stat['dev'],'ctime'=>$stat['ctime']];
        } finally {
            fclose($stream);
        }
    }

    private function publishFile(string $target, $source, ?array $before, ?array $after): ?array {
        $dir=dirname($target);
        $this->requireTrue(is_writable($dir),'permission');
        if ($after===null) {
            $this->requireTrue($before!==null && $this->localFile($target)===$before && unlink($target),'changed');
            return null;
        }
        $this->requireTrue(disk_free_space($dir)>$after['bytes']+self::RESERVE,'space');
        $tmp=$dir.'/.ocn-'.bin2hex(random_bytes(20)).'.tmp';
        $out=fopen($tmp,'xb');
        $this->requireTrue((bool)$out,'disk');
        try {
            try {
                $this->requireTrue(stream_copy_to_stream($source,$out)===$after['bytes'] && fflush($out) && fsync($out),'disk');
            } finally {
                fclose($out);
            }
            $this->requireTrue($this->localFile($tmp)['sha256']===$after['sha256'],'integrity');
            $this->requireTrue(chmod($tmp,$after['mode']??$before['mode']??0644),'permission');
            $this->requireTrue($this->localFile($target)===$before,'changed');
            if ($before===null) {
                // link is exclusive. A target that appeared after preview must never be overwritten.
                $this->requireTrue(link($tmp,$target),'changed');
            } else {
                $this->requireTrue(rename($tmp,$target),'disk');
            }
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
        $written=$this->localFile($target);
        $this->requireTrue(($written['sha256']??null)===$after['sha256'],'integrity');
        if (str_ends_with(strtolower($target),'.php') && function_exists('opcache_invalidate')) opcache_invalidate($target,true);
        return $written;
    }

    // Only id, digest and opaque key originate in the request. The controller owns the receipt.
    public function fileRestore(array $plan, string $action, bool $code): array {
        $this->requireTrue(in_array($action,['file_plan','file_check','file_apply','file_undo'],true));
        $write=in_array($action,['file_apply','file_undo'],true);
        $undo=$action==='file_undo';
        $this->whileIdle(function () use ($plan,$action,$code,$write,$undo,&$result) {
            $this->requireTrue(PHP_OS_FAMILY==='Linux' && Writers::active($this->vault),'guard');
            $this->validateId($plan['id']);
            $key=$plan['key'];
            $source=$previous=null;
            try {
                if (!$undo) {
                    $meta=$this->metadata($plan['id']);
                    $this->requireTrue($meta['prefix']===$this->prefix && hash_equals($meta['sha256'],$plan['digest'])
                        && Snapshot::compatible($meta['package'],$this->version) && !empty($meta['files']),'integrity');
                    [$source,$path,$backup]=$this->files()->openItem($meta,$key,true,true);
                } else {
                    $path=$plan['path'];
                    $backup=$plan['backup'];
                    $this->requireTrue(hash_equals(hash('sha256',$path),$key),'integrity');
                }
                $target=$this->fileTarget($path,$code);
                if ($action!=='file_plan') {
                    $this->requireTrue($path===$plan['path'] && $backup===$plan['backup'],'changed');
                    $point=$plan['checkpoint'];
                    $this->assertSafetyCopy($point['id'],$point['digest']);
                    if ($plan['before']!==null) {
                        [$previous,$oldPath,$old]=$this->files()->openItem($this->metadata($point['id']),$key,true,true);
                        $this->requireTrue($oldPath===$path && $old['sha256']===$plan['before']['sha256'],'changed');
                    }
                }
                $current=$this->localFile($target);
                if ($action==='file_plan') {
                    $result=['path'=>$path,'before'=>$current,'backup'=>$backup,
                        'state'=>($current['sha256']??null)===$backup['sha256']?'same':($current?'changed':'missing')];
                    return;
                }
                $expected=$undo?$plan['written']:$plan['before'];
                $this->requireTrue($current===$expected,'changed');
                if (!$write) {
                    $result=['state'=>'ready'];
                    return;
                }
                $op=hash('sha256','file:'.$point['id'].':'.(int)$undo);
                $this->requireTrue(!$this->entityJournal($op),'duplicate');
                $state=$undo?'undone':'applied';
                $written=Writers::pause(function () use ($op,$plan,$point,$target,$expected,$source,$previous,$undo,$backup) {
                    $rows=$this->db->query("SELECT value FROM ".$this->prefix."setting WHERE store_id=0 AND " .
                        "`key`='config_maintenance'")->fetch_all();
                    $this->requireTrue($rows===[['1']] && $plan['until']>time(),'offline');
                    $this->entityJournal($op,['state'=>'pending']);
                    RestoreHistory::record($this->vault,$point['id'],'file','unknown',$undo);
                    return $this->publishFile($target,$undo?$previous:$source,$expected,$undo?$plan['before']:$backup);
                });
                $until=$undo?null:time()+300;
                RestoreHistory::record($this->vault,$point['id'],'file',$state,$undo,$until,true);
                $this->entityJournal($op,['state'=>$state]);
                $result=compact('state','written','until');
            } finally {
                foreach ([$source,$previous] as $handle) if (is_resource($handle)) fclose($handle);
            }
        });
        return $result;
    }
}
