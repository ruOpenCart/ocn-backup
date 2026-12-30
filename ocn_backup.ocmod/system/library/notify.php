<?php
declare(strict_types=1);
namespace OcnBackup;

use RuntimeException;
use Throwable;
require_once __DIR__ . '/control_file.php';
require_once __DIR__ . '/notify_delivery.php';
require_once __DIR__ . '/backup_alert.php';

/** Producers persist enumerated codes only. Delivery happens exclusively in the CLI worker. */
final class Notify {
    private const EVENTS = ['backup', 'completed', 'schedule', 'cloud', 'history', 'probe', 'report'];
    private const CHANNELS = ['email', 'telegram'];
    private const MAX_PENDING = 128;
    private const MAX_HISTORY = 100;
    private const TIMEOUT = 300;
    private string $base;
    private string $web;
    private array $categories;
    private bool $ru;

    public function __construct(private ?\Closure $transport = null, private ?\Closure $clock = null) {
        $vault = (string)getenv('OCN_BACKUP_DIR');
        $web = defined('DIR_OPENCART') ? DIR_OPENCART : (getenv('OCN_WEBROOT') ?: ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $this->web = rtrim((string)$web, '/');
        self::check($this->web !== '' && is_dir($this->web) && realpath($this->web) === $this->web
            && is_dir($vault) && realpath($vault) === $vault && !(fileperms($vault) & 0077)
            && !str_starts_with("$vault/", "$this->web/") && !str_starts_with("$this->web/", "$vault/"));
        $this->base = "$vault/.notify";
        $this->categories = array_values(array_intersect(self::EVENTS, array_map('trim', explode(',', (string)getenv('OCN_NOTIFY_EVENTS')))));
        $this->ru = (getenv('OCN_NOTIFY_LANG') ?: 'ru-ru') === 'ru-ru';
    }

    private static function check(bool $ok): void {
        if (!$ok) throw new RuntimeException('notify');
    }

    public static function signal(string $action, string $reason, string $provider = ''): void {
        if (!getenv('OCN_NOTIFY_EVENTS')) return;
        set_error_handler(static function (): never { throw new RuntimeException('notify'); });
        try {
            (new self())->enqueue($action, $reason, $provider);
        } catch (Throwable) {
            error_log('OCN Backup: external notification queue unavailable');
        } finally {
            restore_error_handler();
        }
    }

    private function now(): int {
        return $this->clock ? ($this->clock)() : time();
    }

    private function recipient(string $channel): string {
        self::check(in_array($channel, self::CHANNELS, true));
        $to = (string)getenv($channel === 'email' ? 'OCN_NOTIFY_EMAIL' : 'OCN_NOTIFY_TELEGRAM_CHAT');
        if ($to === '') return '';
        if ($channel === 'email') {
            self::check(strlen($to) <= 254 && (bool)filter_var($to, FILTER_VALIDATE_EMAIL)
                && (bool)preg_match('/^[a-zA-Z0-9._+%-]+@[a-zA-Z0-9.-]+$/D', $to) && $to[0] !== '-');
        } else {
            self::check((bool)preg_match('/^-?[1-9][0-9]{0,18}$/D', $to));
        }
        return $to;
    }

    private function read(): array {
        $file = "$this->base.json";
        if (!file_exists($file) && !is_link($file)) return ['pending'=>[], 'history'=>[]];
        $stream = ControlFile::open($file, 'rb', 'notify');
        try {
            $stat = fstat($stream);
            self::check(!($stat['mode'] & 0077) && $stat['size'] <= 262144);
            $data = json_decode(stream_get_contents($stream), true, 8, JSON_THROW_ON_ERROR);
            self::check(is_array($data['pending'] ?? null) && is_array($data['history'] ?? null));
            return $data;
        } finally {
            fclose($stream);
        }
    }

    private function change(\Closure $fn): mixed {
        $previous = umask(0077);
        $lock = null;
        try {
            $lock = ControlFile::open("$this->base.lock", 'c', 'notify');
            // A producer may coincide with the worker's short state write.
            for ($attempt=0; !flock($lock, LOCK_EX | LOCK_NB); $attempt++) {
                self::check($attempt < 8);
                usleep(10000);
            }
            $data = $this->read();
            $before = $data;
            $result = $fn($data);
            if ($data === $before) return $result;
            $bytes = json_encode($data, JSON_THROW_ON_ERROR);
            self::check(strlen($bytes) <= 262144);
            $tmp = $this->base . '.' . bin2hex(random_bytes(12));
            $stream = fopen($tmp, 'xb');
            self::check(is_resource($stream));
            try {
                self::check(fwrite($stream, $bytes) === strlen($bytes) && fsync($stream)
                    && rename($tmp, "$this->base.json"));
            } finally {
                fclose($stream);
                if (is_file($tmp)) unlink($tmp);
            }
            return $result;
        } finally {
            if (is_resource($lock)) fclose($lock);
            umask($previous);
        }
    }

    public function audit(int $end,int $total,int $failed,int $risks): int {
        self::check($end>0 && $total>0 && $failed>=0 && $failed<=$total && $risks>=0);
        return $this->queue('audit','report','',null,compact('end','total','failed','risks'));
    }

    public function report(int $end, int $ok, int $bad, int $probes, int $bytes): int {
        $summary = compact('end','ok','bad','probes','bytes');
        self::check(min($summary) >= 0);
        return $this->queue('report', 'report', '', null, $summary);
    }

    // Never persist or log arbitrary exception messages, remote responses, ids, addresses or tokens.
    public function enqueue(string $action, string $reason, string $provider = '', ?string $testChannel = null): int {
        self::check(!in_array($action,['report','audit'],true));
        return $this->queue($action, $reason, $provider, $testChannel, null);
    }

    private function queue(string $action, string $reason, string $provider, ?string $testChannel, ?array $summary): int {
        $category = match ($action) {
            'report','audit' => 'report',
            'create' => 'backup', 'completed', 'schedule', 'history', 'probe' => $action,
            'upload','resume','download','rotate','list' => 'cloud',
            'test' => 'test',
            default => throw new RuntimeException('notify')
        };
        if ($category === 'test') {
            self::check(in_array($testChannel, self::CHANNELS, true) && $this->recipient($testChannel) !== '');
        } elseif (!in_array($category, $this->categories, true)) {
            return 0;
        }
        if (!$summary && !in_array($reason, ['disk','database','verify','revoked','quota','paused','key','busy','missed','late','rotation'], true)) $reason = 'error';
        if ($category === 'completed') $reason = 'ok';
        if (!in_array($provider, ['yandex','google','dropbox','s3','minio','webdav','sftp'], true)) $provider = '';
        $now = $this->now();
        $count = 0;
        foreach ($category === 'test' ? [$testChannel] : self::CHANNELS as $channel) {
            try {
                $to = $this->recipient($channel);
            } catch (Throwable) {
                error_log('OCN Backup: invalid notification recipient');
                continue;
            }
            if ($to === '') continue;
            $target = hash('sha256', $to);
            $key = hash('sha256', implode('|', [$channel, $target, $action, $reason, $provider])
                . ($summary ? '|'.gmdate($action==='audit'?'Y-m-d':'o-W', $summary['end']) : ''));
            $item = compact('channel','target','category','action','reason','provider','key')
                + ['attempt'=>0,'due'=>$now,'at'=>$now,'state'=>'queued','ru'=>$this->ru];
            if ($summary) $item['totals'] = $summary;
            $count += $this->change(static function (array &$data) use ($item, $now, $key) {
                if (isset($data['pending'][$key])) return 0;
                foreach ($data['history'] as $entry) {
                    if ($entry['key'] === $key && $entry['at'] > $now - self::TIMEOUT) return 0;
                }
                self::check(count($data['pending']) < self::MAX_PENDING);
                $data['pending'][$key] = $item;
                return 1;
            });
        }
        return $count;
    }

    private static function message(array $item): array {
        $ru = $item['ru'];
        $title = 'OCN Backup';
        if ($item['category'] === 'report') {
            $n = $item['totals'];
            $date = gmdate('Y-m-d H:i', (int)$n['end']).' UTC';
            if ($item['action']==='audit') {
                $format=$ru?'%s. Хранилищ проверено — %d. Без подтверждения — %d. Замечаний на сервере — %d.'
                    :'%s. Destinations checked: %d. Unverified: %d. Server issues: %d.';
                return [$title,sprintf($format,$date,$n['total'],$n['failed'],$n['risks'])];
            }
            $format = $ru
                ? 'За 7 дней по %s. Успешных задач — %d. Ошибок — %d. Пробных восстановлений — %d. Объём копий — %.2f МиБ.'
                : '7 days ending %s. Successful jobs — %d. Failures — %d. Successful trials — %d. Backup size — %.2f MiB.';
            return [$title, sprintf($format, $date, $n['ok'], $n['bad'], $n['probes'], $n['bytes']/1048576)];
        }
        $body = match ($item['category']) {
            'completed' => $ru ? 'Локальная копия создана и проверена.' : 'Local backup created and verified.',
            'test' => $ru ? 'Проверка доставки уведомлений.' : 'Notification delivery test.',
            'history' => $ru ? 'Не удалось сохранить историю кода.' : 'Automatic code snapshot failed.',
            'schedule' => match ($item['reason']) {
                'missed','late' => $ru ? 'Нарушено расписание. Проверьте cron.' : 'Backup overdue. Check cron.',
                'busy' => $ru ? 'Копирование отложено из-за активной задачи.' : 'Backup deferred due to another active job.',
                'rotation' => $ru ? 'Не удалось выполнить ротацию копий.' : 'Backup rotation failed.',
                default => $ru ? 'Не удалось создать копию по расписанию.' : 'Scheduled backup failed.'
            },
            default => null
        };
        if ($body !== null) return [$title, $body];
        return BackupAlert::message($item['action'], $item['reason'], $item['provider'], $ru);
    }

    private static function summary(array $entry): array {
        return array_intersect_key($entry, array_flip(['channel','category','state','attempt','due','at']));
    }

    public function status(): array {
        $data = $this->read();
        $channels = [];
        foreach (self::CHANNELS as $channel) {
            try { $channels[$channel] = $this->recipient($channel) === '' ? 'off' : 'configured'; }
            catch (Throwable) { $channels[$channel] = 'invalid'; }
        }
        return ['channels'=>$channels, 'categories'=>$this->categories, 'live'=>getenv('OCN_NOTIFY_LIVE') === '1',
            'pending'=>array_values(array_map([self::class, 'summary'], $data['pending'])),
            'history'=>array_map([self::class, 'summary'], $data['history'])];
    }

    public function worker(): array {
        self::check(PHP_SAPI === 'cli' && ($this->transport || getenv('OCN_NOTIFY_LIVE') === '1'));
        $lock = ControlFile::open("$this->base.worker.lock", 'c', 'notify');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB));
            for ($i=0; $i<8; $i++) {
                $now = $this->now();
                $item = $this->change(static function (array &$data) use ($now) {
                    foreach ($data['pending'] as &$job) {
                        if ($job['due'] > $now) continue;
                        $job['due'] = $now + self::TIMEOUT;
                        $job['state'] = 'processing';
                        $job['attempt']++;
                        return $job;
                    }
                    return null;
                });
                if (!$item) break;
                // Network I/O must not hold the producer lock or block another backup.
                try {
                    $recipient = $this->recipient($item['channel']);
                    if ($recipient === '' || !hash_equals($item['target'], hash('sha256', $recipient))
                        || ($item['category'] !== 'test' && !in_array($item['category'], $this->categories, true))) {
                        $result = 'cancelled';
                    } elseif ($item['attempt'] > 4) {
                        $result = 'failed';
                    } else {
                        [$title, $body] = self::message($item);
                        if (!in_array($item['category'], ['test','report'], true)) {
                            $body .= "\n" . gmdate('Y-m-d H:i:s', $item['at']) . ' UTC';
                        }
                        $result = $this->transport
                            ? ($this->transport)($item['channel'], $recipient, $title, $body)
                            : NotifyDelivery::send($item['channel'], $recipient, $title, $body, $this->web, dirname($this->base));
                    }
                } catch (Throwable) {
                    $result = 'failed';
                }
                $this->change(static function (array &$data) use ($item, $result, $now) {
                    $key = $item['key'];
                    if ($result === 'retry' && $item['attempt'] < 4) {
                        $data['pending'][$key]['due'] = $now + 60 * (1 << ($item['attempt'] - 1));
                        $data['pending'][$key]['state'] = 'retry';
                    } else {
                        unset($data['pending'][$key], $item['due']);
                        $item['at'] = $now;
                        $item['state'] = in_array($result, ['sent','cancelled'], true) ? $result : 'failed';
                        array_unshift($data['history'], $item);
                        $data['history'] = array_slice($data['history'], 0, self::MAX_HISTORY);
                    }
                });
            }
            return $this->status();
        } finally {
            fclose($lock);
        }
    }
}
