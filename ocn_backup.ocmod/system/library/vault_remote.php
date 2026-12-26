<?php
declare(strict_types=1);

namespace OcnBackup;

trait VaultRemote {
    private function record(array $state): array {
        $target = isset($this->store) ? $this->store->target() : '';
        self::save($this->stateFile, json_encode($state + ['target'=>$target], JSON_THROW_ON_ERROR), true);
        return $state;
    }

    private function markerKey(): string {
        return sodium_crypto_kdf_derive_from_key(32, 1, 'OCNvault', $this->key);
    }

    private function marker(array $meta): string {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox(json_encode($meta, JSON_THROW_ON_ERROR), $nonce, $this->markerKey());
    }

    private function receipt(string $id): array {
        $raw = $this->store->get("ocn-$id.end");
        self::check(strlen($raw) > 40 && strlen($raw) <= 2048, 'verify');
        $json = sodium_crypto_secretbox_open(substr($raw,24), substr($raw,0,24), $this->markerKey());
        self::check($json !== false, 'key');
        $meta = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::check($meta['id'] === $id && $meta['provider'] === $this->provider && is_string($meta['profile'])
            && preg_match('/^[0-9a-f]{64}$/D', $meta['digest']) && preg_match('/^[0-9a-f]{64}$/D', $meta['hash'])
            && is_int($meta['bytes']) && $meta['bytes'] > 0 && $meta['bytes'] <= VaultStore::PART * 100000000
            && is_string($meta['completed']) && strtotime($meta['completed']) !== false, 'verify');
        return $meta;
    }

    private function parts(array $meta, bool $limit = true): \Generator {
        if ($limit) self::check($meta['bytes'] <= $this->limit, 'limit');
        for ($offset = 0; $offset < $meta['bytes']; $offset += VaultStore::PART) {
            yield sprintf('ocn-%s-%08d.bin', $meta['id'], intdiv($offset, VaultStore::PART))
                => min(VaultStore::PART, $meta['bytes'] - $offset);
        }
    }

    private function upload(string $id, string $digest, array $objects): array {
        $path = $this->archive($id);
        self::privateFile($path);
        $bytes = filesize($path);
        self::check($bytes <= $this->limit, 'limit');
        $point = $this->inspect($path, $id, $digest);
        $meta = compact('id','digest','bytes') + ['provider'=>$this->provider,'completed'=>$point['completed'],
            'profile'=>$point['profile'],'hash'=>hash_file('sha256', $path)];
        $marker = "ocn-$id.end";
        $done = isset($objects[$marker]);
        if ($done) self::check($this->receipt($id) === $meta, 'occupied');
        $stream = ControlFile::open($path, 'rb');
        try {
            foreach ($this->parts($meta) as $name=>$size) {
                $block = fread($stream, $size);
                self::check(strlen($block) === $size, 'disk');
                if (!isset($objects[$name]) && !$done) $this->store->put($name, $block);
                self::check(hash_equals($block, $this->store->get($name)), 'verify');
            }
            self::check(hash_equals($meta['hash'], hash_file('sha256', $path)), 'verify');
            if (!$done) $this->store->put($marker, $this->marker($meta));
            self::check($this->receipt($id) === $meta, 'verify');
            return ['state'=>'transferred','id'=>$id,'bytes'=>$bytes];
        } finally {
            fclose($stream);
        }
    }

    private function receive(array $meta, string $action): array {
        $id = $meta['id'];
        $dest = $this->archive($id);
        if ($action === 'download') self::check(!is_link($dest) && !file_exists($dest), 'occupied');
        self::check($meta['bytes'] <= $this->limit, 'limit');
        self::space($this->dir, $meta['bytes'] * 2);
        $tmp = $dest . '.' . bin2hex(random_bytes(16));
        $stream = fopen($tmp, 'xb');
        try {
            self::check(chmod($tmp, 0600), 'disk');
            foreach ($this->parts($meta) as $name=>$size) {
                $block = $this->store->get($name);
                self::check(strlen($block) === $size, 'verify');
                self::check(fwrite($stream, $block) === $size, 'disk');
            }
            self::check(fsync($stream) && hash_equals($meta['hash'], hash_file('sha256', $tmp)), 'verify');
            $probe = in_array($action, ['tick','probe'], true);
            $result = $this->inspect($tmp, $id, $meta['digest'], $probe);
            if ($action === 'download') self::check(link($tmp, $dest), 'occupied');
            return ['state'=>$probe ? 'passed' : ($action === 'download' ? 'downloaded' : 'verified'),
                'bytes'=>$meta['bytes']] + $result;
        } finally {
            fclose($stream);
            if (is_file($tmp)) unlink($tmp);
        }
    }

    private function remote(string $action, string $id, string $digest, array $state, int $hours): array {
        $objects = $this->store->inventory();
        if ($action === 'check') return ['state'=>'connected'];
        if ($action === 'upload') return $this->upload($id, $digest, $objects);
        if (in_array($action, ['tick','probe','list'], true)) {
            $points = [];
            $seen = 0;
            foreach ($objects as $name=>$_) {
                if (preg_match('/^ocn-([a-f0-9]{32})\.end$/D', $name, $match)) {
                    self::check(++$seen <= 512, 'limit');
                    $meta = $this->receipt($match[1]);
                    // A retained receipt permits retry after an interrupted
                    // deletion. Never advertise that partial point as ready.
                    foreach ($this->parts($meta, false) as $part=>$_size) {
                        if (!isset($objects[$part])) {
                            self::check($action === 'list' || $state['last'] !== $meta['id'], 'verify');
                            continue 2;
                        }
                    }
                    $points[] = $meta;
                }
            }
            usort($points, static fn($a,$b)=>[$b['completed'],$b['id']] <=> [$a['completed'],$a['id']]);
            if ($action === 'list') return $points;
            self::check(!empty($points), 'remote');
            $latest = $points[0];
            $result = $this->receive($latest, $action);
            return $this->record($result + ['at'=>time(),'next'=>time()+3600*$hours,
                'last'=>$latest['id'],'digest'=>$latest['digest']]);
        }
        self::check(isset($objects["ocn-$id.end"]), 'remote');
        $meta = $this->receipt($id);
        self::check(hash_equals($meta['digest'], $digest), 'verify');
        if ($action === 'download' || $action === 'verify-remote') return $this->receive($meta, $action);
        self::check($action === 'delete' && $state['state'] === 'passed' && $state['last'] !== $id
            && time() < $state['next'] && preg_match('/^[a-f0-9]{32}$/D', $state['last']), 'protected');
        // A healthy local status is insufficient if the protected remote
        // point has since disappeared or its contents have been damaged.
        $protected = $this->receipt($state['last']);
        self::check(hash_equals($state['digest'], $protected['digest'])
            && ($protected['profile'] === 'full' || $meta['profile'] === 'database'), 'protected');
        $this->receive($protected, 'verify-remote');
        foreach ($this->parts($meta) as $name=>$_) {
            if (isset($objects[$name])) $this->store->delete($name);
        }
        $remaining = $this->store->inventory();
        foreach ($this->parts($meta) as $name=>$_) self::check(!isset($remaining[$name]), 'remote');
        $this->store->delete("ocn-$id.end");
        self::check(!isset($this->store->inventory()["ocn-$id.end"]), 'remote');
        return ['state'=>'deleted','id'=>$id];
    }
}
