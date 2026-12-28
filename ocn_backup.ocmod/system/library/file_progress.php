<?php
declare(strict_types=1);

namespace OcnBackup;

final class FileProgress {
    private int $start;

    public function __construct(private int $total, private int $initial = 0) {
        $this->start = hrtime(true);
    }

    public function sample(int $done, string $state = 'copying'): array {
        $seconds = (hrtime(true) - $this->start) / 1000000000;
        $speed = $seconds > 0 ? (int)(($done - $this->initial) / $seconds) : 0;
        $verified = $state === 'verified' && $done === $this->total;
        return [
            'state'=>$state, 'bytes_done'=>$done, 'bytes_total'=>$this->total,
            'bytes_per_second'=>$speed,
            'eta_seconds'=>$verified ? 0 : ($speed > 0 && $state === 'copying' ? (int)ceil(($this->total - $done) / $speed) : null),
            'percent'=>$verified ? 100 : min(99, (int)(100 * $done / max(1, $this->total))),
            'updated_at'=>time()
        ];
    }

    public static function read(string $vault): array {
        $path = $vault . DIRECTORY_SEPARATOR . '.restore-progress.json';
        try {
            if (!is_file($path) || realpath($path) !== $path || stat($path)['nlink'] !== 1) return [];
            $sample = json_decode(file_get_contents($path,false,null,0,1024),true,4,JSON_THROW_ON_ERROR);
            if (!is_array($sample) || !in_array($sample['state'] ?? '', ['copying','failed','verified'],true)
                || count($sample) !== 7) return [];
            foreach (['bytes_done','bytes_total','bytes_per_second','eta_seconds','percent','updated_at'] as $field) {
                if ($field === 'eta_seconds' && array_key_exists($field,$sample) && $sample[$field] === null) continue;
                if (!is_int($sample[$field] ?? null) || $sample[$field] < 0) return [];
            }
            return $sample;
        } catch (\Throwable) {
            return [];
        }
    }
}
