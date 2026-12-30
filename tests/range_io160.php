<?php
declare(strict_types=1);

use OcnBackup\SqlRanges;

require __DIR__.'/../ocn_backup.ocmod/system/library/snapshot.php';

function checkStream(string $old, int $limit, array $parts, int $expectedReuse): void {
    $file = tmpfile();
    try {
        fwrite($file, $old);
        rewind($file);
        $ranges = new SqlRanges($file, $limit);
        $expected = implode('', $parts);
        foreach ($parts as $part) $ranges->append($part);
        $ranges->checkpoint(static function ($tables,$bytes,$progress) use ($expected,$expectedReuse) {
            if ($bytes !== strlen($expected) || $progress['reused_bytes'] !== $expectedReuse) {
                throw new RuntimeException('Invalid checkpoint');
            }
        }, 0, 0);
        $ranges->finish();
        rewind($file);
        if (stream_get_contents($file) !== $expected) throw new RuntimeException('SQL mismatch');
    } finally {
        fclose($file);
    }
}
$size = 524288;
$chunk = str_repeat('a', $size);
checkStream($chunk.'discard', $size, [$chunk, 'tail'], $size);
checkStream($chunk, $size*2, [$chunk, 'more'], $size);
checkStream($chunk.$chunk, $size*2, ['a', 'bc'], 0);
checkStream('ab', 2, [$chunk.'123', '456'], 0);
checkStream($chunk.$chunk, $size*2, [$chunk.'b', 'cd'], $size);
checkStream($chunk.$chunk, $size*2, ['x', substr($chunk,1), $chunk], $size);
checkStream($chunk, 0, ['new'], 0);
echo "PASS 7 stream cases: limit, short file, shrink, crossing, partial, altered, restart\n";
