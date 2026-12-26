<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

// The engine verifies the manifest and excludes parent-dependent snapshots.
// This layer never interprets an original shop path or a JSON field as a filename.
final class CloudArchive {
    private const MAGIC = "OCNBK\x01";
    private const CHUNK = 65536;
    private const ROOT = ['manifest.json', 'files.ndjson', 'data.sql', 'data.sql.gz', 'analysis.csv', 'analysis.json'];

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('Invalid or unreadable backup archive');
        }
    }

    private static function canonical(string $path): bool {
        $actual = realpath($path);
        return $actual !== false && $actual === (DIRECTORY_SEPARATOR === '\\' ? str_replace('/', '\\', $path) : $path)
            && !is_link($path);
    }

    private static function openInput(string $path) {
        self::check(self::canonical($path) && is_file($path));
        $file = fopen($path, 'rb');
        self::check(is_resource($file) && fstat($file)['nlink'] === 1);
        return $file;
    }

    private static function create(string $path) {
        self::check(!is_link($path) && !file_exists($path));
        $mask = umask(0077);
        try {
            $file = fopen($path, 'xb');
            self::check(is_resource($file));
            return $file;
        } finally {
            umask($mask);
        }
    }

    private static function write($file, string $bytes): void {
        self::check(fwrite($file, $bytes) === strlen($bytes));
    }

    private static function read($file, int $length): string {
        $bytes = stream_get_contents($file, $length);
        self::check($bytes !== false && strlen($bytes) === $length);
        return $bytes;
    }

    // Each frame has a four-byte big-endian ciphertext length and one authenticated record.
    private static function send($file, string &$state, string $record, bool $final = false): void {
        $tag = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
            : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
        $encrypted = sodium_crypto_secretstream_xchacha20poly1305_push($state, $record, self::MAGIC, $tag);
        self::write($file, pack('N', strlen($encrypted)) . $encrypted);
    }

    private static function names(string $dir): \Generator {
        self::check(self::canonical($dir) && is_dir($dir));
        $directory = opendir($dir);
        try {
            while (($name = readdir($directory)) !== false) {
                if ($name !== '.' && $name !== '..') {
                    yield $name;
                }
            }
        } finally {
            closedir($directory);
        }
    }

    private static function emitFile($output, string &$state, string $root, string $name): void {
        $input = self::openInput("$root/$name");
        try {
            self::send($output, $state, 'F' . $name);
            $size = fstat($input)['size'];
            while (!feof($input)) {
                $chunk = fread($input, self::CHUNK);
                self::check($chunk !== false && ($chunk !== '' || feof($input)));
                if ($chunk !== '') {
                    self::send($output, $state, 'D' . $chunk);
                }
            }
            self::check(ftell($input) === $size && fstat($input)['size'] === $size);
            self::send($output, $state, 'E');
        } finally {
            fclose($input);
        }
    }

    public static function pack(string $sourceDir, string $output, string $key): void {
        self::check(strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
            && self::canonical($sourceDir) && self::canonical(dirname($output))
            && !str_starts_with(realpath(dirname($output)) . DIRECTORY_SEPARATOR, realpath($sourceDir) . DIRECTORY_SEPARATOR));
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $file = self::create($output);
        $complete = false;
        try {
            self::write($file, self::MAGIC . $header);
            foreach (self::names($sourceDir) as $name) {
                if ($name === 'files') {
                    self::send($file, $state, 'A');
                    foreach (self::names("$sourceDir/files") as $object) {
                        self::check((bool)preg_match('/^[a-f0-9]{64}$/D', $object));
                        self::emitFile($file, $state, $sourceDir, "files/$object");
                    }
                } else {
                    self::check(in_array($name, self::ROOT, true));
                    self::emitFile($file, $state, $sourceDir, $name);
                    $seen[$name] = true;
                }
            }
            self::check(isset($seen['manifest.json'], $seen['data.sql']));
            self::send($file, $state, '', true);
            self::check(fsync($file));
            $complete = true;
        } finally {
            fclose($file);
            if (!$complete) {
                unlink($output);
            }
        }
    }

    // Caller owns the empty staging area and must discard it on any exception.
    public static function unpack(string $input, string $targetDir, string $key): void {
        self::check(strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
            && self::canonical(dirname($targetDir)) && !file_exists($targetDir) && !is_link($targetDir));
        $file = self::openInput($input);
        $output = null;
        $objects = false;
        try {
            self::check(self::read($file, strlen(self::MAGIC)) === self::MAGIC);
            $header = self::read($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            self::check(mkdir($targetDir, 0700) && self::canonical($targetDir));
            $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            while (true) {
                $length = unpack('N', self::read($file, 4))[1];
                self::check($length >= $overhead && $length <= self::CHUNK + 1 + $overhead);
                $frame = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($file, $length), self::MAGIC);
                self::check($frame !== false);
                [$record, $tag] = $frame;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    self::check($record === '' && !$output && isset($seen['manifest.json'], $seen['data.sql'])
                        && fgetc($file) === false && feof($file));
                    return;
                }
                self::check($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                if ($output) {
                    if ($record === 'E') {
                        self::check(fsync($output) && fclose($output));
                        $output = null;
                    } else {
                        self::check(strlen($record) > 1 && $record[0] === 'D');
                        self::write($output, substr($record, 1));
                    }
                } elseif ($record === 'A') {
                    self::check(!$objects && mkdir("$targetDir/files", 0700));
                    $objects = true;
                } else {
                    self::check(str_starts_with($record, 'F'));
                    $name = substr($record, 1);
                    if (in_array($name, self::ROOT, true)) {
                        $seen[$name] = true;
                    } else {
                        self::check($objects && preg_match('~^files/[a-f0-9]{64}$~D', $name));
                    }
                    // Exclusive creation rejects duplicate records without a growing name index.
                    $output = self::create("$targetDir/$name");
                }
            }
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            fclose($file);
        }
    }
}
