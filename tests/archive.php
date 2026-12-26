<?php
declare(strict_types=1);

use OcnBackup\CloudArchive;

require_once __DIR__ . '/../ocn_backup.ocmod/system/library/cloud_archive.php';

(static function (): void {
    $check = static function (bool $ok): void {
        if (!$ok) {
            throw new LogicException('Archive test failed');
        }
    };
    $reject = static function (callable $action): void {
        try {
            $action();
        } catch (RuntimeException) {
            return;
        }
        throw new LogicException('Unsafe archive accepted');
    };
    $clean = static function (string $path) use (&$clean): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $child) {
                $clean("$path/$child");
            }
            rmdir($path);
        }
    };
    $dir = realpath(sys_get_temp_dir()) . '/ocn-archive-' . bin2hex(random_bytes(12));
    $check(mkdir($dir, 0700));
    try {
        $source = "$dir/source";
        $check(mkdir($source, 0700) && mkdir("$source/files", 0700));
        $object = 'files/' . hash('sha256', 'web/image/catalog/demo.png');
        file_put_contents("$source/manifest.json", '{"sample":"synthetic"}');
        file_put_contents("$source/data.sql", str_repeat('Synthetic-DB-row', 65536));
        file_put_contents("$source/analysis.json", '');
        file_put_contents("$source/$object", random_bytes(65537));
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $archive = "$dir/data.bin";
        CloudArchive::pack($source, $archive, $key);
        $check(!str_contains(file_get_contents($archive), 'Synthetic-DB-row'));
        CloudArchive::unpack($archive, "$dir/result", $key);
        foreach (['data.sql', 'manifest.json', 'analysis.json', $object] as $name) {
            $check(hash_file('sha256', "$source/$name") === hash_file('sha256', "$dir/result/$name"));
        }
        $reject(fn () => CloudArchive::unpack($archive, "$dir/result", $key));
        $reject(fn () => CloudArchive::pack($source, $archive, $key));
        $reject(fn () => CloudArchive::unpack($archive, "$dir/wrong", random_bytes(32)));
        $bytes = file_get_contents($archive);
        $flipped = $bytes;
        $flipped[64] = $flipped[64] ^ "\x01";
        foreach ([$flipped, substr($bytes, 0, -1), substr($bytes, 0, -21), $bytes . 'x'] as $n => $bad) {
            file_put_contents("$dir/bad", $bad);
            $reject(fn () => CloudArchive::unpack("$dir/bad", "$dir/bad-$n", $key));
        }

        // Authenticate malformed record sequences so that extraction checks really run.
        foreach (['../escaped', '/etc/passwd', 'files/../../escaped', 'files/..\\escaped', 'manifest.json', $object] as $n => $name) {
            $magic = "OCNBK\x01";
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $data = $magic . $header;
            foreach (['Fmanifest.json', 'E', 'Fdata.sql', 'E', 'A', "F$object", 'E', "F$name", 'E', ''] as $record) {
                $tag = $record === '' ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $record, $magic, $tag);
                $data .= pack('N', strlen($cipher)) . $cipher;
            }
            file_put_contents("$dir/bad", $data);
            $reject(fn () => CloudArchive::unpack("$dir/bad", "$dir/malformed-$n", $key));
            $check(!file_exists("$dir/escaped"));
        }
        if (DIRECTORY_SEPARATOR === '/') {
            $check(symlink("$source/data.sql", "$source/analysis.csv"));
            $reject(fn () => CloudArchive::pack($source, "$dir/links", $key));
            $check(!file_exists("$dir/links"));
        }
        echo "PASS archive round trip, tamper, wrong key, truncation, trailing bytes, traversal and duplicates\n";
    } finally {
        $clean($dir);
    }
})();
