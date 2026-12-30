<?php
declare(strict_types=1);

namespace OcnBackup;

/**
 * Reuse storage, never a transaction cursor. Each byte comes from the current
 * snapshot or has compared equal to it. Buffered comparisons stay bounded.
 */
final class SqlRanges {
    private const BUFFER = 524288;
    private string $buffer = '';
    private int $position = 0;
    private int $confirmed = 0;
    private int $reused = 0;
    private int $ranges = 0;
    private int $rows = 0;

    public function __construct(private $stream, private int $limit) {
        $stat = fstat($stream);
        if (!$stat || $this->limit < 0) throw new \RuntimeException('snapshot');
        $this->limit = min($this->limit, $stat['size']);
        // Ignore a torn or unsynchronised tail even if it contains complete INSERTs.
        if ($stat['size'] !== $this->limit && !ftruncate($stream, $this->limit)) {
            throw new \RuntimeException('disk');
        }
    }

    public function append(string $sql): void {
        $length = strlen($sql);
        if ($this->buffer === '' && $this->position >= $this->limit) {
            if (fwrite($this->stream, $sql) !== $length) throw new \RuntimeException('disk');
            $this->position += $length;
            return;
        }
        for ($i = 0; $i < $length; $i += $take) {
            $take = min($length - $i, self::BUFFER - strlen($this->buffer));
            $this->buffer .= substr($sql, $i, $take);
            if (strlen($this->buffer) === self::BUFFER) $this->flush();
        }
    }

    private function flush(): void {
        $length = strlen($this->buffer);
        if (!$length) return;
        $end = $this->position + $length;
        if ($end <= $this->limit && stream_get_contents($this->stream, $length) === $this->buffer) {
            $this->reused += $length;
        } else {
            if (fseek($this->stream, $this->position) !== 0 || fwrite($this->stream, $this->buffer) !== $length) {
                throw new \RuntimeException('disk');
            }
        }
        // Synchronise the read/write direction on the update stream.
        if (fseek($this->stream, $end) !== 0) throw new \RuntimeException('disk');
        $this->position = $end;
        $this->buffer = '';
    }

    public function boundary(int $tableRows): bool {
        $this->rows++;
        return $tableRows % 4096 === 0 || $this->position + strlen($this->buffer) - $this->confirmed >= Snapshot::BLOCK;
    }

    public function checkpoint(callable $progress, int $tables, int $tableRows): void {
        $this->flush();
        if ($this->position !== $this->confirmed) {
            if (!fsync($this->stream)) throw new \RuntimeException('disk');
            $this->confirmed = $this->position;
            $this->ranges++;
        }
        $progress($tables, $this->confirmed, [
            'confirmed_bytes'=>$this->confirmed, 'reused_bytes'=>$this->reused,
            'ranges'=>$this->ranges, 'rows'=>$this->rows, 'table_rows'=>$tableRows
        ]);
    }

    public function finish(): void {
        if ($this->buffer !== '' || $this->position !== $this->confirmed
            || !ftruncate($this->stream, $this->confirmed)) throw new \RuntimeException('disk');
    }
}
