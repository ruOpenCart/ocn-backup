<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

final class HistoryGit {
    private const CONFIG = "[core]\n\trepositoryformatversion = 0\n\tbare = true\n";
    private const HEAD = "ref: refs/heads/main\n";
    private const MARK = "OCN Backup history v1\n";
    private const ENV = [
        'PATH' => '/usr/bin:/bin', 'HOME' => '/dev/null', 'LC_ALL' => 'C',
        'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_ATTR_NOSYSTEM' => '1', 'GIT_TERMINAL_PROMPT' => '0',
        'GIT_ALLOW_PROTOCOL' => '', 'GIT_NO_REPLACE_OBJECTS' => '1'
    ];

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('git');
        }
    }

    private static function binary(): string {
        return getenv('OCN_GIT_BIN') ?: '/usr/bin/git';
    }

    public static function available(): bool {
        $bin = self::binary();
        return PHP_OS_FAMILY === 'Linux' && function_exists('proc_open') && str_starts_with($bin, '/')
            && is_file($bin) && is_executable($bin);
    }

    public function __construct(private string $directory) {
        $parent = dirname($directory);
        self::check(self::available() && realpath($parent) === $parent && !(fileperms($parent) & 0077)
            && !is_link($directory) && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', basename($directory))
            && $directory === $parent . '/' . basename($directory));
        foreach ([defined('DIR_OPENCART') ? DIR_OPENCART : '', getenv('OCN_WEBROOT'), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $web) {
            if ($web && realpath($web)) {
                self::check(!str_starts_with($directory . '/', rtrim(realpath($web), '/') . '/'));
            }
        }
        if (!file_exists($directory)) {
            $old = umask(0077);
            try {
                foreach (['', '/objects', '/objects/info', '/objects/pack', '/refs', '/refs/heads'] as $suffix) {
                    self::check(mkdir($directory . $suffix, 0700));
                }
                foreach (['config' => self::CONFIG, 'HEAD' => self::HEAD, 'ocn-owner' => self::MARK] as $path => $data) {
                    self::check(file_put_contents("$directory/$path", $data) === strlen($data));
                }
            } finally {
                umask($old);
            }
        }
        self::check($this->regular("$directory/ocn-owner") && file_get_contents("$directory/ocn-owner") === self::MARK);
    }

    private function regular(string $path): bool {
        return is_file($path) && realpath($path) === $path && stat($path)['nlink'] === 1;
    }

    // Only our fixed bare layout is accepted. This excludes config includes,
    // attributes, alternates, replacement refs, hooks and remotes.
    private function verify(): string {
        clearstatcache(true);
        $dir = $this->directory;
        self::check(realpath($dir) === $dir && !(fileperms($dir) & 0077));
        $layout = [
            '' => ['HEAD', 'config', 'ocn-owner', 'objects', 'refs'],
            '/refs' => ['heads'], '/refs/heads' => ['main'], '/objects/info' => []
        ];
        foreach ($layout as $suffix => $names) {
            $path = $dir . $suffix;
            self::check(realpath($path) === $path && is_dir($path) && !array_diff(scandir($path), ['.', '..'], $names));
        }
        foreach (['HEAD' => self::HEAD, 'config' => self::CONFIG, 'ocn-owner' => self::MARK] as $file => $value) {
            self::check($this->regular("$dir/$file") && file_get_contents("$dir/$file") === $value);
        }
        foreach (array_diff(scandir("$dir/objects"), ['.', '..', 'info']) as $folder) {
            $path = "$dir/objects/$folder";
            self::check(($folder === 'pack' || preg_match('/^[a-f0-9]{2}$/D', $folder))
                && realpath($path) === $path && is_dir($path));
            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                $pattern = $folder === 'pack' ? '/^pack-[a-f0-9]{40}\.(pack|idx|rev)$/D' : '/^[a-f0-9]{38}$/D';
                self::check(preg_match($pattern, $name) && $this->regular("$path/$name"));
            }
        }
        $head = "$dir/refs/heads/main";
        if (!file_exists($head) && !is_link($head)) {
            return '';
        }
        self::check($this->regular($head));
        $oid = file_get_contents($head);
        self::check((bool)preg_match('/^[a-f0-9]{40}\n$/D', $oid));
        return trim($oid);
    }

    private static function send($pipe, string $bytes): void {
        while ($bytes !== '') {
            $n = fwrite($pipe, $bytes);
            self::check($n !== false && $n > 0);
            $bytes = substr($bytes, $n);
        }
    }

    public function commit(array $files, string $revision): string {
        self::check((bool)preg_match('/^[0-9a-f]{32}$/D', $revision));
        foreach ($files as $name => $file) {
            self::check(is_string($name) && strlen($name) <= 4096 && is_string($file) && $this->regular($file));
            foreach (explode('/', $name) as $part) {
                self::check((bool)preg_match('/^[A-Za-z0-9_@+][A-Za-z0-9_.@+ -]{0,254}$/D', $part)
                    && !str_ends_with($part, ' ') && !str_ends_with($part, '.'));
            }
            $parent = dirname($name);
            while ($parent !== '.') {
                self::check(!isset($files[$parent]));
                $parent = dirname($parent);
            }
        }
        $lock = fopen("$this->directory/ocn-owner", 'rb');
        try {
            self::check(flock($lock, LOCK_EX | LOCK_NB));
            $previous = $this->verify();
            $command = [self::binary(), '--bare', '--git-dir=' . $this->directory,
                '-c', 'core.hooksPath=/dev/null', '-c', 'core.attributesFile=/dev/null',
                '-c', 'gc.auto=0', '-c', 'maintenance.auto=false', '-c', 'fastimport.unpackLimit=0',
                'fast-import', '--quiet', '--done'];
            $env = self::ENV;
            if ($command[0] === '/usr/bin/git' && is_executable('/usr/lib/git-core/git-fast-import')) {
                $env['GIT_EXEC_PATH'] = '/usr/lib/git-core';
            }
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w']], $pipes, $this->directory, $env);
            self::check(is_resource($process));
            try {
                $pipe = $pipes[0];
                self::send($pipe, "commit refs/heads/main\ncommitter OCN Backup <backup@localhost> "
                    . time() . " +0000\ndata 32\n$revision\n");
                if ($previous !== '') {
                    self::send($pipe, "from $previous\n");
                }
                self::send($pipe, "deleteall\n");
                foreach ($files as $name => $file) {
                    $stream = fopen($file, 'rb');
                    try {
                        $size = fstat($stream)['size'];
                        self::send($pipe, "M 100644 inline \"$name\"\ndata $size\n");
                        if ($size > 0) {
                            self::check(stream_copy_to_stream($stream, $pipe, $size) === $size);
                        }
                        self::check(fgetc($stream) === false && feof($stream));
                        self::send($pipe, "\n");
                    } finally {
                        fclose($stream);
                    }
                }
                self::send($pipe, "\ndone\n");
            } finally {
                fclose($pipes[0]);
                $status = proc_close($process);
            }
            self::check($status === 0);
            $oid = $this->verify();
            self::check($oid !== '' && $oid !== $previous);
            return $oid;
        } finally {
            fclose($lock);
        }
    }
}
