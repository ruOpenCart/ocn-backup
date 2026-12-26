<?php
declare(strict_types=1);

use OcnBackup\HistoryGit;

require_once __DIR__ . '/../ocn_backup.ocmod/system/library/history_git.php';

(static function (): void {
    $check = static function (bool $ok): void {
        if (!$ok) {
            throw new LogicException('Git history test failed');
        }
    };
    $reject = static function (callable $work): void {
        try {
            $work();
        } catch (RuntimeException) {
            return;
        }
        throw new LogicException('Unsafe Git import accepted');
    };
    $clean = static function (string $path) use (&$clean): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $part) {
                $clean("$path/$part");
            }
            rmdir($path);
        }
    };
    $check(HistoryGit::available());
    $base = realpath(sys_get_temp_dir()) . '/ocn-history-' . bin2hex(random_bytes(12));
    $check(mkdir($base, 0700));
    $repo = "$base/history.git";
    $read = static function (array $args) use ($base, $repo, $check): string {
        $process = proc_open([getenv('OCN_GIT_BIN') ?: '/usr/bin/git', '--git-dir=' . $repo, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes, $base, ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1']);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $check(proc_close($process) === 0);
        return $output;
    };
    $old = getenv('GIT_OBJECT_DIRECTORY');
    try {
        putenv("GIT_OBJECT_DIRECTORY=$base/absent");
        $history = new HistoryGit($repo);
        $blob = "$base/blob";
        $revision = bin2hex(random_bytes(16));
        file_put_contents($blob, "demo\ndone\ncommit refs/heads/not-a-command\n");
        $files = [];
        for ($i = 0; $i < 4000; $i++) {
            $files["web/catalog/demo$i.php"] = $blob;
        }
        $start = hrtime(true);
        $first = $history->commit($files, $revision);
        $elapsed = round((hrtime(true) - $start) / 1e9, 3);
        $check(substr_count($read(['ls-tree', '-r', '--name-only', 'main']), "\n") === 4000);
        $check($read(['show', 'main:web/catalog/demo1.php']) === file_get_contents($blob));
        $check(trim($read(['rev-parse', 'main'])) === $first);
        file_put_contents($blob, str_repeat('demo', 65536));
        $second = (new HistoryGit($repo))->commit(['web/demo 2.php' => $blob], bin2hex(random_bytes(16)));
        $check(trim($read(['rev-parse', 'main^'])) === $first && $first !== $second);
        $check(trim($read(['ls-tree', '-r', '--name-only', 'main'])) === 'web/demo 2.php');
        $check($read(['show', 'main:web/demo 2.php']) === file_get_contents($blob));
        $check($read(['remote']) === '' && !is_dir("$repo/hooks"));
        foreach (['../other', '/absolute', 'x/.git/config', 'a/.GITATTRIBUTES', '-x', "a\ndone", 'q\\b'] as $path) {
            $reject(fn () => $history->commit([$path => $blob], $revision));
        }
        symlink($blob, "$base/link");
        $reject(fn () => $history->commit(['link' => "$base/link"], $revision));
        mkdir("$repo/hooks");
        $reject(fn () => $history->commit([], $revision));
        rmdir("$repo/hooks");
        file_put_contents("$repo/config", "[remote \"invalid\"]\n", FILE_APPEND);
        $reject(fn () => $history->commit([], $revision));
        $check(trim(file_get_contents("$repo/refs/heads/main")) === $second);
        echo "PASS git history, 4000 files in {$elapsed}s, replacement, parent, paths and environment\n";
    } finally {
        putenv($old === false ? 'GIT_OBJECT_DIRECTORY' : "GIT_OBJECT_DIRECTORY=$old");
        $clean($base);
    }
})();
