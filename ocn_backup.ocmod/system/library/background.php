<?php
declare(strict_types=1);

namespace OcnBackup;

trait Background {
    private function binding(): string {
        return hash('sha256', json_encode([$this->source(), $this->prefix, $this->roots, $this->version,
            defined('VERSION') ? VERSION : (getenv('OCN_CORE_VERSION') ?: 'unknown')], JSON_THROW_ON_ERROR));
    }

    public function enqueue(string $profile): array {
        $this->requireTrue(in_array($profile, ['database', 'full'], true));
        return $this->summaryOfJob($this->begin($profile, [], [], null, null, true));
    }

    private function summaryOfJob(array $job): array {
        $fields = ['id','state','profile','cursor','processed','total','bytes','verified','files_total',
            'files_processed','reused_bytes','heartbeat','error'];
        if ($job['state'] === 'done') {
            $fields[] = 'sha256';
        }
        return array_intersect_key($job, array_flip($fields));
    }

    public function progress(): array {
        $job = $this->load('job.json');
        if (empty($job['background'])) {
            return ['state' => 'idle'];
        }
        $this->requireTrue($job['binding'] === $this->binding());
        $lease = ControlFile::open("$this->vault/.worker.lock", 'c');
        try {
            return $this->summaryOfJob($job) + ['worker_active' => !flock($lease, LOCK_SH | LOCK_NB)];
        } finally {
            fclose($lease);
        }
    }

    public function worker(?string $expected): array {
        $lease = ControlFile::open("$this->vault/.worker.lock", 'c');
        try {
            $this->requireTrue(flock($lease, LOCK_EX | LOCK_NB), 'busy');
            $job = $this->load('job.json');
            if ($expected !== null) {
                $this->requireTrue(($job['id'] ?? null) === $expected && !empty($job['background']));
            }
            if (empty($job['background'])) {
                return ['state' => 'idle'];
            }
            $this->requireTrue($job['binding'] === $this->binding());
            while (!in_array($job['state'], ['done','failed'], true)) {
                $job = $this->advance($job['id'], $job['cursor'], null, true);
            }
            return $this->summaryOfJob($job);
        } finally {
            fclose($lease);
        }
    }
}
