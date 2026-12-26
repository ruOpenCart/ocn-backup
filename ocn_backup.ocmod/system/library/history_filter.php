<?php
declare(strict_types=1);

namespace OcnBackup;

use Generator;
use RuntimeException;

/** Conservative allowlist for history. The snapshot inventory is intentionally broader. */
final class HistoryFilter {
    private const MAX_BYTES = 1048576;
    private const APP = ['controller', 'model', 'view', 'language'];
    private const SYSTEM = ['engine', 'helper', 'library'];
    private const OMIT = [
        'config', 'configs', 'configuration', 'credentials', 'secrets', 'keys', 'private', 'certs', 'env',
        'storage', 'vendor', 'node_modules', 'git', 'uploads', 'upload', 'downloads', 'download', 'media',
        'image', 'images', 'backup', 'backups', 'dumps', 'logs', 'log', 'sessions', 'session', 'cache',
        'caches', 'tmp', 'temp', 'db', 'database', 'sql', 'data', 'fixtures', 'tests', 'test', 'install'
    ];

    private static function safeName(string $name): bool {
        return preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,199}$/D', $name)
            && !str_contains($name, '..') && !str_ends_with($name, '.')
            && !in_array(strtolower($name), self::OMIT, true);
    }

    private static function source(string $name): bool {
        return self::safeName($name)
            && preg_match('/\.(?:php|js|mjs|css|scss|twig)$/D', $name)
            && !preg_match('/(?:^|[._-])(?:config(?:uration)?s?|credentials?|secrets?|private|key|keys|passwords?|tokens?|env|sql|sqlite3?|db|dump|bak|log|pem|p12|crt|old|orig|map)(?:[._-]|$)/i', $name);
    }

    private static function canonical(string $path): bool {
        clearstatcache(true, $path);
        return realpath($path) === $path && !is_link($path);
    }

    private static function metadata(string $file): ?array {
        if (!self::canonical($file) || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $stat = stat($file);
        return $stat && $stat['nlink'] === 1 && $stat['size'] <= self::MAX_BYTES ? $stat : null;
    }

    public static function paths(string $web, string $admin): Generator {
        $web = rtrim($web, DIRECTORY_SEPARATOR);
        $admin = rtrim($admin, DIRECTORY_SEPARATOR);
        if ($web === '' || !is_dir($web) || !self::canonical($web) || dirname($admin) !== $web
            || !is_dir($admin) || !self::canonical($admin) || !self::safeName(basename($admin))
            || in_array(basename($admin), ['extension', 'catalog', 'system'], true)) {
            throw new RuntimeException('history-root');
        }
        foreach (['index.php', 'cron.php', basename($admin) . '/index.php', 'system/startup.php', 'system/framework.php'] as $path) {
            $file = $web . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
            if (self::metadata($file)) {
                yield $path => $file;
            }
        }
        foreach ([basename($admin) => self::APP, 'catalog' => self::APP, 'system' => self::SYSTEM] as $base => $subdirs) {
            yield from self::walk($web, $base, $subdirs);
        }
        $extension = $web . DIRECTORY_SEPARATOR . 'extension';
        if (self::canonical($extension) && is_dir($extension)) {
            foreach (new \DirectoryIterator($extension) as $entry) {
                $name = $entry->getFilename();
                if (self::safeName($name) && !$entry->isLink() && $entry->isDir()) {
                    foreach (['admin' => self::APP, 'catalog' => self::APP, 'system' => self::SYSTEM] as $base => $subdirs) {
                        yield from self::walk($web, "extension/$name/$base", $subdirs);
                    }
                }
            }
        }
    }

    private static function walk(string $web, string $relative, ?array $subdirs = null): Generator {
        $dir = $web . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!self::canonical($dir) || !is_dir($dir)) {
            return;
        }
        foreach (new \DirectoryIterator($dir) as $entry) {
            $name = $entry->getFilename();
            if (!self::safeName($name) || $entry->isLink() || ($subdirs !== null && !in_array($name, $subdirs, true))) {
                continue;
            }
            $path = "$relative/$name";
            if (strlen($path) > 512 || substr_count($path, '/') > 24) {
                continue;
            }
            if ($entry->isDir()) {
                yield from self::walk($web, $path);
            } elseif (self::source($name) && self::metadata($entry->getPathname())) {
                yield $path => $entry->getPathname();
            }
        }
    }

    private static function sensitive(string $text): bool {
        $rules = [
            // Key material, credential-bearing URLs, HTTP headers and common token formats.
            '~-----BEGIN [^-]{0,64}(?:PRIVATE KEY|CERTIFICATE|PGP [^-]+)-----~i',
            '~[a-z][a-z0-9+.-]{1,20}://[^/\s:@]+:[^/\s@]+@~i',
            '~\b(?:Bearer|Basic|OAuth)\s+[A-Za-z0-9._+/=-]{4,}~i',
            '~(?:AKIA|ASIA)[A-Z0-9]{16}|AIza[A-Za-z0-9_-]{30,}|(?:gh[pousr]_|github_pat_|glpat-|xox[baprs]-|sk-(?:proj-)?|[sr]k_(?:live|test)_|ya29\.|y0_)[a-zA-Z0-9_.-]{12,}~',
            '~\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+~',
            '~["\'`][a-zA-Z0-9/+=_.-]{40,}["\'`]~',
            '~^(?:-- (?:MySQL|MariaDB)|CREATE TABLE |INSERT INTO |COPY \w+ FROM )~im',
            // Respect ordinary OpenCart labels such as entry_password and text_api_key.
            // Match assignments, query strings, array keys, define(), headers and markup.
            <<<'RULE'
~(?<![a-z0-9_])
(?!(?:entry|text|help|button|column|error|tab|heading|placeholder)_)
(?:[a-z0-9]{1,32}[_-]){0,6}
(?:(?:set|db|mysql|smtp|mail|proxy|admin|ftp|oauth|google|aws|x|app|auth|access|refresh|client|private|public|secret|encryption|webhook|user|session|bot|api|service|signing)\.?){0,5}
(?:password|passwd|passphrase|pwd|pass|secret|key|key[_-]?id|token|auth(?:orization)?|cookie|signature|credential|jwt|dsn)
(?:["'\x60]\s*\]?)?\s*(?:=>|:=|=(?!=)|:|,|>|\()\s*
(?:
  ["'\x60](?!\s*["'\x60]|\$|\{\{|\{\$|Bearer\s*["'\x60])[^"'\x60\r\n]+
  |(?!null\b|true\b|false\b|undefined\b|getenv\s*\(|process\.env\.|Bearer\s*["'\x60])[a-z0-9._+/%-]{3,}
)
~ix
RULE,
        ];
        foreach ($rules as $rule) {
            // Treat a pattern execution error as a reason to omit the entire file.
            if (preg_match($rule, $text) !== 0) {
                return true;
            }
        }
        return false;
    }

    public static function read(string $absolute): ?string {
        if (!self::source(basename($absolute)) || !($stat = self::metadata($absolute))) {
            return null;
        }
        $file = fopen($absolute, 'rb');
        if (!$file) {
            return null;
        }
        try {
            $opened = fstat($file);
            if (!$opened || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
                || $opened['nlink'] !== 1 || $opened['size'] !== $stat['size']) {
                return null;
            }
            $text = stream_get_contents($file, self::MAX_BYTES + 1);
        } finally {
            fclose($file);
        }
        $after = self::metadata($absolute);
        if (!$after || $text === false || strlen($text) !== $stat['size']
            || array_diff_assoc(array_intersect_key($stat, array_flip(['dev','ino','mtime','ctime','size'])), $after)
            || !preg_match('//u', $text) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) !== 0
            || self::sensitive($text)) {
            return null;
        }
        return $text;
    }
}
