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

    private function receipt(string $id, bool $readback = false): array {
        $raw = $readback ? $this->store->readback("ocn-$id.end") : $this->store->get("ocn-$id.end");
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
        $receipt = $done ? '' : $this->marker($meta);
        $required = strlen($receipt);
        $parts = $reused = 0;
        foreach ($this->parts($meta) as $name=>$size) {
            ++$parts;
            if (isset($objects[$name])) ++$reused;
            else {
                self::check(!$done, 'verify');
                $required += $size;
            }
        }
        $budget = $this->store->budget($required);
        $stream = ControlFile::open($path, 'rb');
        try {
            foreach ($this->parts($meta) as $name=>$size) {
                $block = fread($stream, $size);
                self::check(strlen($block) === $size, 'disk');
                if (!isset($objects[$name]) && !$done) $this->store->put($name, $block);
                self::check(hash_equals($block, $this->store->readback($name)), 'verify');
            }
            self::check(hash_equals($meta['hash'], hash_file('sha256', $path)), 'verify');
            if (!$done) $this->store->put($marker, $receipt);
            self::check($this->receipt($id, true) === $meta, 'verify');
            $result = ['state'=>'transferred','id'=>$id,'bytes'=>$bytes];
            if ($this->provider === 'sftp') $result['sftp'] = compact('parts','reused','bytes');
            if ($budget) $result['s3'] = $this->store->budget() + compact('parts','reused','bytes');
            if ($this->store->retention()) $result['object_lock'] = $this->store->retention();
            return $result;
        } finally {
            fclose($stream);
        }
    }

    // Persist only encrypted bytes and an authenticated checkpoint. Resume
    // requires the same authenticated receipt, key, destination and prefix.
    private function download(array $meta, string $dest): array {
        self::check(!is_link($dest) && !file_exists($dest), 'occupied');
        $tmp = $dest . '.' . $this->provider . '.part';
        $index = $tmp . '.json';
        $binding = $this->store->target() . hash('sha256', json_encode($meta, JSON_THROW_ON_ERROR));
        $context = hash_init('sha256', HASH_HMAC, $this->markerKey());
        hash_update($context, $binding);
        $offset = 0;
        foreach ([$tmp, $index] as $path) {
            if (is_link($path) || file_exists($path)) self::privateFile($path);
        }
        $keep = false;
        $stream = null;
        try {
            if (is_file($index)) {
                [$offset,$mac] = json_decode(self::read($index), true, 4, JSON_THROW_ON_ERROR);
                self::check(is_int($offset) && $offset > 0 && $offset <= $meta['bytes']
                    && ($offset === $meta['bytes'] || $offset % VaultStore::PART === 0) && is_file($tmp), 'verify');
                $prefix = ControlFile::open($tmp, 'rb');
                try {
                    self::check(hash_update_stream($context, $prefix, $offset) === $offset
                        && hash_equals(hash_final(hash_copy($context)), $mac), 'verify');
                } finally {
                    fclose($prefix);
                }
            }
            $keep = $offset > 0;
            self::space($this->dir, $meta['bytes'] * 2 - $offset);
            $stream = ControlFile::open($tmp, 'c');
            self::check(chmod($tmp, 0600) && ftruncate($stream, $offset) && fseek($stream, $offset) === 0, 'disk');
            $resumed = $offset;
            $skip = $offset;
            foreach ($this->parts($meta) as $name=>$size) {
                if ($skip) {
                    $skip -= $size;
                    continue;
                }
                $block = $this->store->get($name);
                self::check(strlen($block) === $size, 'verify');
                self::check(fwrite($stream, $block) === $size && fsync($stream), 'disk');
                hash_update($context, $block);
                $offset += $size;
                self::save($index, json_encode([$offset,hash_final(hash_copy($context))], JSON_THROW_ON_ERROR), true);
                $keep = true;
            }
            $keep = false;
            self::check(hash_equals($meta['hash'], hash_file('sha256', $tmp)), 'verify');
            $result = $this->inspect($tmp, $meta['id'], $meta['digest']);
            // Publish only the private inode we actually wrote and inspected.
            self::privateFile($tmp);
            $opened = fstat($stream);
            $current = lstat($tmp);
            self::check($opened && $current && $opened['dev'] === $current['dev']
                && $opened['ino'] === $current['ino'] && $opened['size'] === $meta['bytes'], 'verify');
            self::check(link($tmp, $dest), 'occupied');
            return ['state'=>'downloaded','resumed_bytes'=>$resumed,'bytes'=>$meta['bytes']] + $result;
        } finally {
            if (is_resource($stream)) fclose($stream);
            if (!$keep) {
                if (is_file($index)) unlink($index);
                if (is_file($tmp)) unlink($tmp);
            }
        }
    }

    private function receive(array $meta, string $action): array {
        $id = $meta['id'];
        $dest = $this->archive($id);
        self::check($meta['bytes'] <= $this->limit, 'limit');
        if ($action === 'download') return $this->download($meta, $dest);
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
            return ['state'=>$probe ? 'passed' : 'verified',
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
