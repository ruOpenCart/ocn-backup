<?php
declare(strict_types=1);
namespace OcnBackup;

use RuntimeException;

require_once __DIR__ . '/history_filter.php';
require_once __DIR__ . '/control_file.php';
require_once __DIR__ . '/history_git.php';

final class History {
    private string $dir;
    private const RESERVE = 16777216;

    public function __construct(private string $web, private string $admin, private string $vault) {
        $this->dir = "$vault/.history";
        self::check(realpath($vault) === $vault && is_dir($vault) && !(fileperms($vault) & 0077)
            && realpath($web) === $web && !str_starts_with("$vault/", "$web/")
            && !str_starts_with("$web/", "$vault/") && !is_link($this->dir));
        if (file_exists($this->dir)) {
            self::check(is_dir($this->dir) && !(fileperms($this->dir) & 0077));
        }
    }

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('history');
        }
    }

    private static function read(string $file, int $limit): string {
        self::check(realpath($file) === $file && is_file($file) && stat($file)['nlink'] === 1 && filesize($file) <= $limit);
        $text = file_get_contents($file);
        self::check($text !== false);
        return $text;
    }

    private static function write(string $file, string $bytes): void {
        $tmp = dirname($file) . '/.' . bin2hex(random_bytes(12));
        $stream = fopen($tmp, 'xb');
        try {
            self::check(fwrite($stream, $bytes) === strlen($bytes) && fsync($stream) && rename($tmp, $file));
        } finally {
            fclose($stream);
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private static function usage(string $dir): int {
        $bytes = 0;
        foreach (new \DirectoryIterator($dir) as $entry) {
            if (!$entry->isDot()) {
                self::check(!$entry->isLink());
                $bytes += $entry->isDir() ? self::usage($entry->getPathname()) : $entry->getSize();
            }
        }
        return $bytes;
    }

    public function status(): array {
        $file = "$this->dir/revisions.json";
        return [
            'gitEnabled' => getenv('OCN_HISTORY_GIT') === '1',
            'gitAvailable' => HistoryGit::available(),
            'revisions' => is_file($file) ? json_decode(self::read($file, 8388608), true, 8, JSON_THROW_ON_ERROR) : []
        ];
    }

    private function index(string $id): array {
        self::check((bool)preg_match('/^[a-f0-9]{32}$/D', $id));
        $revision = array_column($this->status()['revisions'], null, 'id')[$id] ?? null;
        self::check($revision !== null);
        $raw = self::read("$this->dir/index/$id.json", 16777216);
        self::check(hash_equals($revision['indexHash'], hash('sha256', $raw)));
        return json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    }

    private function blob(string $hash): string {
        if ($hash === '') {
            return '';
        }
        self::check((bool)preg_match('/^[a-f0-9]{64}$/D', $hash));
        $text = self::read("$this->dir/objects/$hash", 1048576);
        self::check(hash_equals($hash, hash('sha256', $text)));
        return $text;
    }

    public function capture(bool $git, ?array $event = null): array {
        if ($event !== null) {
            self::check(in_array($event['operation'], ['install','uninstall','update'], true)
                && in_array($event['stage'], ['before','after','failed'], true)
                && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $event['code']) === 1);
            $event = array_intersect_key($event, array_flip(['operation','stage','code'])) + ['at'=>time()];
        }
        $lock = ControlFile::open("$this->vault/.lock", 'c', 'history');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB));
            $state = $this->status();
            self::check(!$git || ($state['gitAvailable'] && $state['gitEnabled']));
            $start = hrtime(true);
            foreach ([$this->dir, "$this->dir/objects", "$this->dir/index"] as $dir) {
                self::check(!is_link($dir) && (is_dir($dir) || mkdir($dir, 0700))
                    && realpath($dir) === $dir && !(fileperms($dir) & 0077));
            }
            $revisions = $state['revisions'];
            $previous = $revisions ? $this->index($revisions[0]['id']) : [];
            $id = bin2hex(random_bytes(16));
            $index = $blobs = [];
            $skipped = $sourceBytes = 0;
            foreach (HistoryFilter::paths($this->web, $this->admin) as $relative => $absolute) {
                $contents = HistoryFilter::read($absolute);
                if ($contents === null) {
                    $skipped++;
                    continue;
                }
                $hash = hash('sha256', $contents);
                $object = "$this->dir/objects/$hash";
                if (file_exists($object)) {
                    $this->blob($hash);
                } else {
                    self::check(!is_link($object) && disk_free_space($this->dir) > self::RESERVE + strlen($contents));
                    self::write($object, $contents);
                }
                $index[$relative] = $hash;
                $blobs[$relative] = $object;
                $sourceBytes += strlen($contents);
            }
            ksort($index);
            $files = count($index);
            $raw = json_encode($index, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            self::check($files > 0 && strlen($raw) <= 16777216
                && disk_free_space($this->dir) > self::RESERVE + strlen($raw) + ($git ? $sourceBytes : 0));
            $indexHash = hash('sha256', $raw);
            // Preserve a bounded audit trail without repeating the index and Git commit.
            if ($event && ($revisions[0]['indexHash'] ?? null) === $indexHash && (!$git || $revisions[0]['commit'])) {
                $revisions[0]['event'] = $event;
                $revisions[0]['events'] = array_slice(array_merge([$event], $revisions[0]['events'] ?? []), 0, 20);
                $this->saveRevisions($revisions);
                return $this->status();
            }
            $added = count(array_diff_key($index, $previous));
            $deleted = count(array_diff_key($previous, $index));
            $modified = count(array_diff_assoc($index, $previous)) - $added;
            $file = "$this->dir/index/$id.json";
            self::write($file, $raw);
            try {
                $bytes = self::usage("$this->dir/objects") + self::usage("$this->dir/index");
                $timing = (int)round((hrtime(true) - $start) / 1e6);
                $commit = '';
                $gitMs = $gitBytes = 0;
                if ($git) {
                    $start = hrtime(true);
                    $repo = "$this->dir/history.git";
                    $commit = (new HistoryGit($repo))->commit($blobs, $id);
                    $gitBytes = self::usage($repo);
                    $gitMs = (int)round((hrtime(true) - $start) / 1e6);
                }
                $at = time();
                array_unshift($revisions, compact('id','at','files','indexHash','skipped','added','modified','deleted',
                    'bytes','timing','gitBytes','gitMs','commit'));
                if ($event) {
                    $revisions[0]['event'] = $event;
                    $revisions[0]['events'] = [$event];
                }
                $this->saveRevisions($revisions);
            } catch (\Throwable $error) {
                unlink($file);
                throw $error;
            }
            return $this->status();
        } finally {
            fclose($lock);
        }
    }

    private function saveRevisions(array $revisions): void {
        $list = json_encode($revisions, JSON_THROW_ON_ERROR);
        self::check(strlen($list) <= 8388608);
        self::write("$this->dir/revisions.json", $list);
    }

    public function changes(string $id, string $base): array {
        $from = $base === '' ? [] : $this->index($base);
        $to = $this->index($id);
        $changes = [];
        foreach ($to + $from as $path => $_) {
            $before = $from[$path] ?? '';
            $after = $to[$path] ?? '';
            if ($before !== $after) {
                $kind = !$before ? 'added' : (!$after ? 'deleted' : 'modified');
                $changes[] = compact('path', 'kind', 'before', 'after');
            }
        }
        return compact('changes');
    }

    public function diff(string $id, string $base, string $path): array {
        // A request path is only a lookup key. Files are opened solely by verified digest.
        $before = $base === '' ? '' : ($this->index($base)[$path] ?? '');
        $after = $this->index($id)[$path] ?? '';
        self::check($before !== $after);
        $old = $this->blob($before);
        $new = $this->blob($after);
        return self::compare($old, $new);
    }

    private static function compare(string $old, string $new): array {
        $lines = [];
        $truncated = false;
        $emit = static function (string $type, string $text) use (&$lines, &$truncated): void {
            if (count($lines) >= 400) {
                $truncated = true;
                return;
            }
            if (strlen($text) > 1024) {
                $text = substr($text, 0, 1024);
                while (!preg_match('//u', $text)) {
                    $text = substr($text, 0, -1);
                }
                $text .= '…';
                $truncated = true;
            }
            $lines[] = compact('type','text');
        };
        // Skip identical edges before bounding the LCS matrix, including on large files.
        $split = static fn(string $s) => $s === '' ? [] : explode("\n", str_replace("\r", '␍', $s), 20001);
        $a = $split($old);
        $b = $split($new);
        $m = count($a);
        $n = count($b);
        $truncated = $m > 20000 || $n > 20000;
        $start = 0;
        while ($start < min($m,$n) && $a[$start] === $b[$start]) $start++;
        while (min($m,$n) > $start && $a[$m-1] === $b[$n-1]) {
            $m--;
            $n--;
        }
        for ($i = max(0,$start-3); $i < $start; $i++) $emit('context',$a[$i]);
        $endA = min($m, $start+200);
        $endB = min($n, $start+200);
        $truncated = $truncated || $endA < $m || $endB < $n;
        $length = [];
        for ($i=$endA-1; $i >= $start; $i--) {
            for ($j=$endB-1; $j >= $start; $j--) {
                $length[$i][$j] = $a[$i] === $b[$j] ? 1 + ($length[$i+1][$j+1] ?? 0)
                    : max($length[$i+1][$j] ?? 0, $length[$i][$j+1] ?? 0);
            }
        }
        $i = $j = $start;
        while ($i < $endA || $j < $endB) {
            if ($i < $endA && $j < $endB && $a[$i] === $b[$j]) {
                $emit('context',$a[$i++]);
                $j++;
            } elseif ($j >= $endB || ($i < $endA && ($length[$i+1][$j] ?? 0) >= ($length[$i][$j+1] ?? 0))) {
                $emit('remove',$a[$i++]);
            } else {
                $emit('add',$b[$j++]);
            }
        }
        if (!$truncated) {
            for ($i=$m; $i < min(count($a),$m+3); $i++) $emit('context',$a[$i]);
        }
        return compact('lines','truncated');
    }
}
