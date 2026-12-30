<?php
declare(strict_types=1);

namespace OcnBackup;

// Paths originate only in the authenticated index. Never concatenate a request path.
trait Inspect150 {
    private function indexed(array $point): \Generator {
        $id = $point['id'];
        $files = $point['files'];
        $dir = dirname($this->directory($id,false));
        self::check(self::canonical($dir));
        $count = 0;
        foreach (self::entries($dir,$files) as $path=>$entry) {
            self::validate($path);
            self::check(isset($files['groups'][$entry['group']]) && is_int($entry['bytes'])
                && $entry['bytes'] >= 0 && preg_match('/^[0-9a-f]{64}$/D',$entry['sha256']));
            ++$count;
            yield $path=>$entry;
        }
        self::check($count === $files['count']);
    }

    // Called after chain verification, without retaining either file index in memory.
    public function groupReport(string $id, array $files): array {
        $groups=[];
        foreach ($files['groups'] as $name=>$totals) {
            self::check(in_array($name,self::GROUPS,true));
            $groups[$name]=$totals+['stored'=>0,'inherited'=>0,'removed'=>0];
        }
        $previous=new \EmptyIterator();
        if ($files['parent']!=='') {
            $dir=$this->vault.'/'.$files['parent'];
            $raw=file_get_contents($dir.'/manifest.json');
            self::check(hash_equals($files['parent_sha256'],hash('sha256',$raw)));
            $previous=self::entries($dir,json_decode($raw,true,512,JSON_THROW_ON_ERROR)['files']);
        }
        foreach (self::merge($previous,self::entries($this->vault.'/'.$id,$files)) as [$old,$new]) {
            if ($new===null) {
                if (isset($groups[$old['group']])) ++$groups[$old['group']]['removed'];
            } elseif ($new['source']===$id) {
                $groups[$new['group']]['stored']+=$new['bytes'];
            } else {
                ++$groups[$new['group']]['inherited'];
            }
        }
        self::check(array_sum(array_column($groups,'stored'))===$files['stored_bytes']);
        return $groups;
    }

    public function browse(array $point, ?array $before, string $query, int $page): array {
        self::check(strlen($query)<=256 && $page>=0 && $page<=10000000);
        $after = $this->indexed($point);
        $source = $before ? $this->indexed($before) : new \EmptyIterator();
        $items = [];
        $counts = ['added'=>0,'removed'=>0,'changed'=>0,'same'=>0,'excluded'=>0];
        $matched = 0;
        foreach (self::merge($source,$after) as $path=>[$old,$new]) {
            $state = !$old ? 'added' : (!$new ? 'removed' : ($old['sha256']===$new['sha256'] ? 'same':'changed'));
            if ($before && ((!$old && !isset($before['files']['groups'][$new['group']]))
                || (!$new && !isset($point['files']['groups'][$old['group']])))) $state='excluded';
            ++$counts[$state];
            if (($before && $state==='same') || ($query!=='' && stripos($path,$query)===false)) continue;
            if ($matched++ < 25*$page || count($items)>=25) continue;
            $entry = $new ?? $old;
            $items[] = ['path'=>$path,'bytes'=>$entry['bytes'],'state'=>$state,'fromBase'=>!$new,
                'key'=>hash('sha256',$path),'digest'=>$entry['sha256'],'group'=>$entry['group']];
        }
        $differentScope = $before && array_diff_key($before['files']['groups'],$point['files']['groups'])
            || $before && array_diff_key($point['files']['groups'],$before['files']['groups']);
        return compact('items','counts','matched','page','differentScope');
    }

    public function openItem(array $point, string $key, bool $privileged, bool $describe = false): array {
        self::check((bool)preg_match('/^[a-f0-9]{64}$/D',$key));
        $this->verify($point['id'],$point['files'],false);
        foreach ($this->indexed($point) as $path=>$entry) {
            if (hash('sha256',$path)!==$key) continue;
            self::check($privileged || !in_array($entry['group'],['configs','documents','logs'],true));
            $directory = $this->directory($entry['source'],false);
            self::check(self::canonical($directory));
            if (isset($entry['offset'])) {
                $data = (new ImagePack())->read($directory,$entry);
                $handle = fopen('php://memory','w+b');
                self::check(fwrite($handle,$data)===strlen($data));
            } else {
                $file = $directory.DIRECTORY_SEPARATOR.$key;
                self::check(self::canonical($file) && is_file($file));
                $handle = fopen($file,'rb');
                $stat = fstat($handle);
                self::check($stat['nlink']===1 && $stat['size']===$entry['bytes']);
                $hash = hash_init('sha256');
                self::check(hash_update_stream($hash,$handle)===$entry['bytes']
                    && hash_equals($entry['sha256'],hash_final($hash)));
            }
            self::check(rewind($handle));
            if ($describe) {
                self::check($this->group($path)===$entry['group']);
                return [$handle,$path,['bytes'=>$entry['bytes'],'sha256'=>$entry['sha256']]];
            }
            return [$handle,rawurlencode(basename($path))];
        }
        throw new \RuntimeException('files');
    }
}
