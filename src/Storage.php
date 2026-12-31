<?php
declare(strict_types=1);

namespace Bt;

use RuntimeException;

/**
 * Maps the torrent's linear byte space onto the files on disk.
 * Handles single-file and multi-file torrents, sparse writes and resume verification.
 */
final class Storage
{
    /** @var array<int, resource> */
    private array $readHandles = [];
    /** @var array<int, resource> */
    private array $writeHandles = [];
    private ?int $cachedPiece = null;
    private string $cachedData = '';

    public function __construct(
        private Torrent $torrent,
        private string $dir
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function pathFor(int $fileIndex): string
    {
        return $this->torrent->resolvePath($this->dir, $fileIndex);
    }

    public function baseDir(): string
    {
        return $this->dir;
    }

    /**
     * Quick check (no hashing): are all bytes of this piece covered by existing files
     * that are large enough? Used to avoid reading data that is obviously absent.
     */
    public function hasPieceData(int $index): bool
    {
        [$start, $end] = $this->pieceRange($index);
        foreach ($this->torrent->files as $fi => $file) {
            if ($file['length'] <= 0) {
                continue;
            }
            $fileStart = $file['offset'];
            $fileEnd = $file['offset'] + $file['length'];
            if ($fileEnd <= $start || $fileStart >= $end) {
                continue;
            }
            $path = $this->pathFor($fi);
            if (!is_file($path)) {
                return false;
            }
            $from = max($start, $fileStart) - $fileStart;
            $need = min($end, $fileEnd) - max($start, $fileStart);
            $size = @filesize($path);
            if ($size === false || $size < $from + $need) {
                return false;
            }
        }
        return true;
    }

    /**
     * Verifies a piece by SHA-1. When $force is false the quick existence check runs first.
     */
    public function verifyPiece(int $index, bool $force = false): bool
    {
        if (!$force && !$this->hasPieceData($index)) {
            return false;
        }
        $size = $this->torrent->pieceSize($index);
        $data = $this->readPiece($index);
        if (strlen($data) !== $size) {
            return false;
        }
        return hash_equals($this->torrent->pieceHashes[$index], sha1($data, true));
    }

    public function readPiece(int $index): string
    {
        return $this->readRange($this->torrent->pieceOffset($index), $this->torrent->pieceSize($index));
    }

    /** Reads a piece and caches the last one (speeds up seeding a lot). */
    public function readPieceCached(int $index): string
    {
        if ($this->cachedPiece === $index) {
            return $this->cachedData;
        }
        $data = $this->readPiece($index);
        $this->cachedPiece = $index;
        $this->cachedData = $data;
        return $data;
    }

    /**
     * Reads a global byte range from the torrent. May return fewer bytes than requested
     * when files are missing or short (callers compare lengths).
     */
    public function readRange(int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $out = '';
        $end = $offset + $length;
        foreach ($this->torrent->files as $fi => $file) {
            if ($file['length'] <= 0) {
                continue;
            }
            $fileStart = $file['offset'];
            $fileEnd = $file['offset'] + $file['length'];
            if ($fileEnd <= $offset || $fileStart >= $end) {
                continue;
            }
            $from = max($offset, $fileStart) - $fileStart;
            $to = min($end, $fileEnd) - $fileStart;
            $fh = $this->readHandle($fi);
            if ($fh === null) {
                return $out;
            }
            if (fseek($fh, $from) !== 0) {
                return $out;
            }
            $need = $to - $from;
            while ($need > 0) {
                $chunk = fread($fh, $need);
                if ($chunk === false || $chunk === '') {
                    return $out;
                }
                $out .= $chunk;
                $need -= strlen($chunk);
            }
            if (strlen($out) >= $length) {
                break;
            }
        }
        return $out;
    }

    /**
     * Writes a complete, hash-verified piece to disk. Creates directories lazily.
     */
    public function writePiece(int $index, string $data): void
    {
        $size = $this->torrent->pieceSize($index);
        if (strlen($data) !== $size) {
            throw new RuntimeException(sprintf(
                'Refusing to write piece %d: got %d bytes, expected %d',
                $index,
                strlen($data),
                $size
            ));
        }
        $this->writeRange($this->torrent->pieceOffset($index), $data);
        if ($this->cachedPiece === $index) {
            $this->cachedData = $data;
        }
    }

    /**
     * Creates zero-length files declared by the torrent. They hold no bytes, so no
     * piece write ever touches them; materialize them once the download completes.
     */
    public function materializeEmptyFiles(): void
    {
        foreach ($this->torrent->files as $fi => $file) {
            if ($file['length'] !== 0) {
                continue;
            }
            $path = $this->pathFor($fi);
            if (is_file($path)) {
                continue;
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create directory: {$dir}");
            }
            if (@file_put_contents($path, '') === false) {
                throw new RuntimeException("Cannot create empty file: {$path}");
            }
        }
    }

    public function close(): void
    {
        foreach ($this->readHandles as $fh) {
            if (is_resource($fh)) {
                @fclose($fh);
            }
        }
        foreach ($this->writeHandles as $fh) {
            if (is_resource($fh)) {
                @fflush($fh);
                @fclose($fh);
            }
        }
        $this->readHandles = [];
        $this->writeHandles = [];
        $this->cachedPiece = null;
        $this->cachedData = '';
    }

    /** @return array{0:int, 1:int} [start, end) in torrent byte space */
    private function pieceRange(int $index): array
    {
        $start = $this->torrent->pieceOffset($index);
        return [$start, $start + $this->torrent->pieceSize($index)];
    }

    /** @return resource|null */
    private function readHandle(int $fileIndex)
    {
        if (isset($this->readHandles[$fileIndex])) {
            return $this->readHandles[$fileIndex];
        }
        // Make sure data written through our write handle is visible.
        if (isset($this->writeHandles[$fileIndex])) {
            @fflush($this->writeHandles[$fileIndex]);
        }
        $path = $this->pathFor($fileIndex);
        if (!is_file($path)) {
            return null;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $this->readHandles[$fileIndex] = $fh;
        return $fh;
    }

    /** @return resource */
    private function writeHandle(int $fileIndex)
    {
        if (isset($this->writeHandles[$fileIndex])) {
            return $this->writeHandles[$fileIndex];
        }
        $path = $this->pathFor($fileIndex);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create directory: {$dir}");
        }
        $fh = @fopen($path, 'c+b');
        if ($fh === false) {
            throw new RuntimeException("Cannot open file for writing: {$path}");
        }
        $this->writeHandles[$fileIndex] = $fh;
        return $fh;
    }

    private function writeRange(int $offset, string $data): void
    {
        $length = strlen($data);
        $dataPos = 0;
        $end = $offset + $length;
        foreach ($this->torrent->files as $fi => $file) {
            if ($dataPos >= $length) {
                break;
            }
            if ($file['length'] <= 0) {
                continue;
            }
            $fileStart = $file['offset'];
            $fileEnd = $file['offset'] + $file['length'];
            if ($fileEnd <= $offset || $fileStart >= $end) {
                continue;
            }
            $from = max($offset, $fileStart) - $fileStart;
            $need = min($end, $fileEnd) - max($offset, $fileStart);
            $fh = $this->writeHandle($fi);
            if (fseek($fh, $from) !== 0) {
                throw new RuntimeException("Seek failed while writing {$this->pathFor($fi)}");
            }
            $chunk = substr($data, $dataPos, $need);
            $chunkLen = strlen($chunk);
            $done = 0;
            while ($done < $chunkLen) {
                $written = @fwrite($fh, substr($chunk, $done));
                if ($written === false || $written === 0) {
                    throw new RuntimeException("Write failed: {$this->pathFor($fi)}");
                }
                $done += $written;
            }
            $dataPos += $need;
        }
        if ($dataPos !== $length) {
            throw new RuntimeException('Internal error: byte range does not map onto torrent files');
        }
        $this->cachedPiece = null;
        $this->cachedData = '';
    }
}
