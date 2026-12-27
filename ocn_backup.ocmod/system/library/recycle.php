<?php
declare(strict_types=1);

namespace OcnBackup;

// All mutations share the publication lock. A trash directory has its own
// namespace and cannot be mistaken for a resumable capture.
trait Recycle {
    private function holds(): array {
        $holds = $this->load('.holds.json') ?? [];
        foreach ($holds as $id => $until) {
            $this->validateId($id);
            $this->requireTrue(is_int($until));
        }
        return array_filter($holds, static fn(int $until) => $until > time());
    }

    public function protect(string $id, string $digest, int $days): array {
        return $this->action($id, 'protect', function () use ($id, $digest, $days) {
            $this->requireTrue(in_array($days, [1,7,30,90], true) &&
                hash_equals($this->metadata($id)['sha256'], $digest));
            $holds = $this->holds();
            $holds[$id] = max($holds[$id] ?? 0, time() + $days * 86400);
            $this->save('.holds.json', $holds);
            return ['until'=>$holds[$id]];
        });
    }

    private function recycled(): array {
        $items = [];
        foreach (scandir($this->vault) as $name) {
            if (!preg_match('/^\.trash-([a-f0-9]{32})$/D', $name, $m)) continue;
            $dir = "$this->vault/$name";
            $this->requireTrue(realpath($dir) === $dir && is_dir($dir) && !(fileperms($dir) & 0077));
            $meta = $this->load("$name/manifest.json");
            $this->requireTrue(($meta['id'] ?? null) === $m[1]);
            $items[$m[1]] = ['id'=>$m[1], 'completed'=>$meta['completed'],
                'profile'=>$meta['profile'] ?? 'database', 'bytes'=>$this->size($meta),
                'parent'=>$meta['files']['parent'] ?? '', 'sha256'=>hash_file('sha256', "$dir/manifest.json")];
        }
        return $items;
    }

    public function recycleAction(string $id, string $digest, bool $purge): array {
        return $this->action($id, $purge ? 'purge' : 'undo', function () use ($id, $digest, $purge) {
            $item = $this->recycled()[$id] ?? null;
            $this->requireTrue($item && hash_equals($item['sha256'], $digest) && !isset($this->holds()[$id]));
            $stage = "$this->vault/.$id";
            $final = "$this->vault/$id";
            $trash = "$this->vault/.trash-$id";
            foreach ([$stage, $final] as $path) $this->requireTrue(!is_link($path) && !file_exists($path));
            $index = $this->load('.automatic.json') ?? [];
            if ($purge) {
                $this->requireTrue(!$this->cloudPending($id), 'busy');
                if (isset($index[$id])) $this->protectLast($id, $index);
            }
            $this->requireTrue(rename($trash, $stage));
            try {
                $verified = $this->verifiedPoint($id, $index[$id] ?? null, true);
                $this->requireTrue(hash_equals($verified['sha256'], $digest));
                if ($purge) {
                    $this->clearStage($id);
                    if (isset($index[$id])) {
                        unset($index[$id]);
                        $this->save('.automatic.json', $index);
                    }
                } else {
                    $this->requireTrue(rename($stage, $final));
                }
            } finally {
                if (is_dir($stage)) $this->requireTrue(rename($stage, $trash));
            }
            $this->recordUsage();
            return ['id'=>$id];
        });
    }
}
