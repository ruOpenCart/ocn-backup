<?php
declare(strict_types=1);

namespace OcnBackup;

// The caller keeps the original receipt outside the vault and supplies a fresh
// plan revision on check. This is an integrity binding, not a digital signature.
final class UpdatePoint {
    private string $store;

    public function __construct(private Engine $engine, private string $revision, array $context = []) {
        $root = realpath((string)($context['root'] ?? getenv('OCN_WEBROOT')));
        self::ensure($root && ($context['core'] ?? getenv('OCN_CORE_VERSION')) === '4.1.0.4'
            && preg_match('/^[a-f0-9]{64}$/D', $revision)
            && Writers::active((string)getenv('OCN_BACKUP_DIR')));
        $this->store = hash('sha256', json_encode([
            $root, $context['admin'] ?? getenv('OCN_ADMIN'), $context['storage'] ?? getenv('OCN_STORAGE'),
            $context['host'] ?? getenv('OCN_DB_HOST'), (string)($context['port'] ?? (getenv('OCN_DB_PORT') ?: '3306')),
            $context['database'] ?? getenv('OCN_DB_DATABASE'), $context['prefix'] ?? getenv('OCN_PREFIX')
        ], JSON_THROW_ON_ERROR));
    }

    private static function ensure(bool $ok): void {
        if (!$ok) throw new \RuntimeException('Update point');
    }

    private static function path(): string {
        return getenv('OCN_BACKUP_DIR') . '/.update-point.json';
    }

    private static function read(): ?array {
        $path = self::path();
        clearstatcache(true);
        self::ensure(!is_link($path));
        if (!file_exists($path)) return null;
        self::ensure(realpath($path) === $path && is_file($path) && stat($path)['nlink'] === 1 && filesize($path) <= 8192);
        $data = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        self::ensure(is_array($data) && preg_match('/^[a-f0-9]{32}$/D',$data['ticket']));
        return $data;
    }

    private static function write(array $record): void {
        $tmp = self::path() . '.' . bin2hex(random_bytes(8));
        $file = fopen($tmp, 'xb');
        try {
            $json = json_encode($record, JSON_THROW_ON_ERROR);
            self::ensure(chmod($tmp,0600) && fwrite($file,$json) === strlen($json) && fsync($file));
        } finally {
            fclose($file);
        }
        self::ensure(rename($tmp,self::path()));
    }

    private static function exclusive(callable $work): array {
        $path = self::path() . '.lock';
        self::ensure(!is_link($path) && (!file_exists($path) || is_file($path)));
        $lock = fopen($path, 'cb');
        try {
            self::ensure(fstat($lock)['nlink'] === 1 && flock($lock, LOCK_EX | LOCK_NB));
            return $work(self::read());
        } finally {
            fclose($lock);
        }
    }

    public function queue(): string {
        $record = self::exclusive(function (?array $prior) {
            $job = $this->engine->status()['job'];
            if ($prior && $prior['state'] === 'queued' && $prior['created'] > time() - 3600) {
                self::ensure($prior['store'] === $this->store && $prior['revision'] === $this->revision);
                return $prior;
            }
            self::ensure(!$job || in_array($job['state'], ['done','failed'], true));
            $record = ['store'=>$this->store, 'revision'=>$this->revision, 'ticket'=>bin2hex(random_bytes(16)),
                'state'=>'queued', 'created'=>time()];
            self::write($record);
            return $record;
        });
        return $record['ticket'];
    }

    private function ticket(?array $record, string $ticket): void {
        self::ensure($record && hash_equals($record['ticket'],$ticket) && $record['store'] === $this->store
            && $record['revision'] === $this->revision);
    }

    public function progress(string $ticket): array {
        $record = self::read();
        $this->ticket($record,$ticket);
        $job = $this->engine->status()['job'];
        $own = ($job['point_ticket'] ?? '') === $ticket;
        $state = $record['state'];
        if ($own && $state === 'queued') $state = $job['state'] === 'done' ? 'verifying' : $job['state'];
        if (!$own && $state === 'queued' && $record['created'] <= time()-3600) $state = 'failed';
        if ($state === 'ready' && (!$own || strtotime($record['receipt']['expires']) <= time())) $state = 'failed';
        if (!$own) $job = [];
        return ['state'=>$state, 'files_total'=>$job['files_total'] ?? 0, 'files'=>$job['files_processed'] ?? 0, 'processed'=>$job['processed'] ?? 0,
            'total'=>$job['total'] ?? 0, 'cursor'=>$job['cursor'] ?? 0];
    }

    public static function worker(Engine $engine, array $context = []): array {
        return self::exclusive(function (?array $record) use ($engine, $context) {
            if (!$record || $record['state'] !== 'queued') return ['state'=>'idle'];
            $point = new self($engine,$record['revision'],$context);
            $ticket = $record['ticket'];
            $point->ticket($record,$ticket);
            $job = $engine->status()['job'];
            if (($job['point_ticket'] ?? '') !== $ticket) {
                if ($record['created'] <= time()-3600) {
                    $record['state'] = 'failed';
                    self::write($record);
                    return ['state'=>'failed'];
                }
                try {
                    $job = $engine->startPoint($ticket);
                } catch (\Throwable $error) {
                    $active = $engine->status()['job'];
                    if (($active['point_ticket'] ?? '') !== $ticket) {
                        $record['state'] = 'failed';
                        self::write($record);
                    }
                    throw $error;
                }
            }
            while (!in_array($job['state'], ['done','failed'],true)) {
                $job = $engine->step($job['id'],$job['cursor'],$ticket);
            }
            try {
                self::ensure($job['state'] === 'done');
                $record['stamp'] = $engine->pointStamp($job['id'],$job['sha256']);
                $record['receipt'] = $point->check(['contract'=>1,'revision'=>$record['revision'],
                    'store'=>$record['store'],'id'=>$job['id'],'sha256'=>$job['sha256']]);
                $record['state'] = 'ready';
            } catch (\Throwable $error) {
                $record['state'] = 'failed';
                self::write($record);
                throw $error;
            }
            self::write($record);
            return ['state'=>'ready'];
        });
    }

    // The worker has read and verified every byte. Bind the one-use receipt to
    // the current manifest, latest job and live plan without re-reading the whole store.
    public function consume(string $ticket): array {
        return self::exclusive(function (?array $record) use ($ticket) {
            $this->ticket($record,$ticket);
            self::ensure($record['state'] === 'ready');
            $receipt = $record['receipt'];
            $snapshot = $this->engine->status();
            $job = $snapshot['job'];
            $copy = array_column($snapshot['copies'],null,'id')[$receipt['id']] ?? null;
            self::ensure($copy && $job['point_ticket'] === $ticket && $job['state'] === 'done'
                && $job['id'] === $receipt['id'] && $job['sha256'] === $receipt['sha256']
                && $receipt['contract'] === 1 && $receipt['store'] === $this->store && $receipt['revision'] === $this->revision
                && $receipt['verified'] === true && $copy['sha256'] === $receipt['sha256']
                && $copy['profile'] === 'full' && $copy['consistency'] === 'frozen' && $copy['parent'] === ''
                && strtotime($copy['completed']) <= time() && time() < strtotime($copy['completed'])+3600);
            self::ensure(hash_equals($record['stamp'],$this->engine->pointStamp($receipt['id'],$receipt['sha256'])));
            $record['state'] = 'consumed';
            self::write($record);
            return $receipt;
        });
    }

    public function prepare(): array {
        $job = $this->engine->start('full');
        while (!in_array($job['state'], ['done', 'failed'], true)) {
            $job = $this->engine->step($job['id'], $job['cursor']);
        }
        self::ensure($job['state'] === 'done');
        return $this->check([
            'contract'=>1, 'revision'=>$this->revision, 'store'=>$this->store,
            'id'=>$job['id'], 'sha256'=>$job['sha256']
        ]);
    }

    public function check(array $receipt): array {
        self::ensure($receipt['contract'] === 1 && hash_equals($this->revision, $receipt['revision'])
            && hash_equals($this->store, $receipt['store']) && preg_match('/^[a-f0-9]{32}$/D', $receipt['id'])
            && preg_match('/^[a-f0-9]{64}$/D', $receipt['sha256']));
        $point = $this->engine->verifyUpdate($receipt['id'], $receipt['sha256']);
        self::ensure($point['verified'] && $point['profile'] === 'full' && $point['opencart'] === '4.1.0.4');
        $state = $this->engine->status();
        self::ensure($state['job']['state'] === 'done' && $state['job']['id'] === $point['id']
            && hash_equals($state['job']['sha256'], $point['sha256']));
        $copy = array_column($state['copies'], null, 'id')[$point['id']];
        $completed = strtotime($copy['completed']);
        self::ensure($completed !== false && $completed <= time() && time() < $completed + 3600
            && hash_equals($copy['sha256'], $point['sha256']) && $copy['parent'] === '');
        return $point + ['contract'=>1, 'revision'=>$this->revision, 'store'=>$this->store,
            'expires'=>gmdate('c', $completed + 3600)];
    }
}
