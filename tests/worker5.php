<?php
declare(strict_types=1);

namespace OcnBackup;

if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../ocn_backup.ocmod/system/library/update_point.php';

function expectWorker(bool $ok): void {
    if (!$ok) throw new \LogicException('Worker assertion');
}

function refused(callable $run): void {
    try {
        $run();
    } catch (\RuntimeException) {
        return;
    }
    throw new \LogicException('Expected rejection');
}

final class Writers {
    public static function active(string $vault): bool {
        return is_dir($vault);
    }
}

final class Engine {
    public ?array $job = null;
    public array $copies = [];
    public bool $interrupt = false;
    public int $starts = 0;
    public string $stamp = 'verified';

    public function pointStamp(string $id, string $digest): string {
        return $this->stamp;
    }

    public function status(): array {
        return ['job'=>$this->job, 'copies'=>$this->copies];
    }

    public function startPoint(string $ticket): array {
        $this->starts++;
        $this->job = ['state'=>'pending','point_ticket'=>$ticket,'cursor'=>0,'id'=>bin2hex(random_bytes(16))];
        if ($this->interrupt) throw new \RuntimeException('Stopped after initial checkpoint');
        return $this->job;
    }

    public function step(string $id, int $cursor, string $ticket): array {
        expectWorker($this->job['id'] === $id && $this->job['point_ticket'] === $ticket && !$cursor);
        $this->job['state'] = 'done';
        $digest = $this->job['sha256'] = bin2hex(random_bytes(32));
        $this->copies[] = ['id'=>$id, 'parent'=>'', 'completed'=>gmdate('c'), 'profile'=>'full',
            'consistency'=>'frozen','sha256'=>$digest];
        return $this->job;
    }

    public function verifyUpdate(string $id, string $digest): array {
        return ['id'=>$id,'sha256'=>$digest,'opencart'=>'4.1.0.4','profile'=>'full','verified'=>true];
    }
}

$vault = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'ocn-worker-' . bin2hex(random_bytes(8));
expectWorker(mkdir($vault,0700));
putenv("OCN_BACKUP_DIR=$vault");
$context = ['root'=>__DIR__,'core'=>'4.1.0.4','host'=>'test','database'=>'demo'];
$engine = new Engine();
$revision = hash('sha256','plan');
$point = new UpdatePoint($engine,$revision,$context);
$file = "$vault/.update-point.json";
try {
    expectWorker(UpdatePoint::worker($engine,$context)['state'] === 'idle');
    $ticket = $point->queue();
    expectWorker($ticket === $point->queue());
    refused(fn() => $point->consume($ticket));
    refused(fn() => (new UpdatePoint($engine,hash('sha256','other'),$context))->queue());
    refused(fn() => UpdatePoint::worker($engine,['database'=>'wrong']+$context));
    $expired = json_decode(file_get_contents($file),true);
    $expired['created'] -= 3601;
    file_put_contents($file,json_encode($expired));
    expectWorker(UpdatePoint::worker($engine,$context)['state'] === 'failed' && !$engine->starts);
    $ticket = $point->queue();
    $engine->interrupt = true;
    refused(fn() => UpdatePoint::worker($engine,$context));
    expectWorker($point->progress($ticket)['state'] === 'pending');
    $engine->interrupt = false;
    expectWorker(UpdatePoint::worker($engine,$context)['state'] === 'ready' && $engine->starts === 1);
    expectWorker(UpdatePoint::worker($engine,$context)['state'] === 'idle');
    refused(fn() => (new UpdatePoint($engine,hash('sha256','other'),$context))->consume($ticket));
    refused(fn() => $point->consume(str_repeat('0',32)));
    $engine->copies[0]['sha256'] = hash('sha256','changed');
    refused(fn() => $point->consume($ticket));
    $engine->copies[0]['sha256'] = $engine->job['sha256'];
    $engine->stamp = 'modified';
    refused(fn() => $point->consume($ticket));
    $engine->stamp = 'verified';
    expectWorker($point->consume($ticket)['verified']);
    refused(fn() => $point->consume($ticket));
    echo "PASS queue, store, expiry, interrupted start, manifest, revision, single consumption\n";
} finally {
    foreach ([$file,$file.'.lock'] as $path) if (is_file($path)) unlink($path);
    rmdir($vault);
}
