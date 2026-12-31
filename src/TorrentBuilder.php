<?php
declare(strict_types=1);

namespace Bt;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Builds BitTorrent v1 .torrent files (single file or directory).
 */
final class TorrentBuilder
{
    public const MIN_PIECE_LENGTH = 16384;
    public const MAX_PIECE_LENGTH = 4194304; // 4 MiB

    /**
     * @param string   $path       File or directory to share
     * @param string[] $trackers   Announce URLs (the first one becomes "announce")
     * @param int      $pieceLength 0 = choose automatically
     * @return string Raw bencoded torrent
     */
    public static function create(
        string $path,
        array $trackers,
        int $pieceLength = 0,
        bool $private = false,
        ?string $comment = null
    ): string {
        $real = realpath($path);
        if ($real === false || !file_exists($real)) {
            throw new RuntimeException("Path not found: {$path}");
        }
        $trackers = array_values(array_unique(array_filter(
            array_map(static fn ($t) => trim((string) $t), $trackers),
            static fn (string $t) => $t !== ''
        )));
        if ($trackers === []) {
            throw new RuntimeException('At least one tracker URL is required (use -t URL)');
        }
        foreach ($trackers as $url) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https', 'udp'], true)) {
                throw new RuntimeException("Unsupported tracker URL (need http/https/udp): {$url}");
            }
        }

        $name = basename($real);
        /** @var array<int, array{0:string, 1:int}> $sourceFiles [absolute path, length] */
        $sourceFiles = [];
        $fileEntries = [];

        if (is_file($real)) {
            $length = filesize($real);
            if ($length === false || $length <= 0) {
                throw new RuntimeException("File is empty or unreadable: {$real}");
            }
            $sourceFiles[] = [$real, $length];
            $multiFile = false;
            $total = $length;
        } elseif (is_dir($real)) {
            $multiFile = true;
            $dirIter = new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS);
            $iter = new RecursiveIteratorIterator($dirIter);
            $entries = [];
            /** @var SplFileInfo $file */
            foreach ($iter as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $full = $file->getPathname();
                $relative = substr($full, strlen($real) + 1);
                $relative = str_replace('\\', '/', $relative);
                $entries[] = ['full' => $full, 'rel' => $relative, 'length' => $file->getSize()];
            }
            if ($entries === []) {
                throw new RuntimeException("Directory contains no files: {$real}");
            }
            usort($entries, static fn (array $a, array $b): int => strcmp($a['rel'], $b['rel']));
            $total = 0;
            foreach ($entries as $entry) {
                $components = explode('/', $entry['rel']);
                $sourceFiles[] = [$entry['full'], $entry['length']];
                $fileEntries[] = ['length' => $entry['length'], 'path' => $components];
                $total += $entry['length'];
            }
            if ($total <= 0) {
                throw new RuntimeException("Directory contains only empty files: {$real}");
            }
        } else {
            throw new RuntimeException("Unsupported path: {$real}");
        }

        if ($pieceLength === 0) {
            $pieceLength = self::choosePieceLength($total);
        }
        self::validatePieceLength($pieceLength);

        $pieces = self::hashPieces($sourceFiles, $pieceLength);

        $info = [
            'name' => $name,
            'piece length' => $pieceLength,
            'pieces' => $pieces,
        ];
        if ($multiFile) {
            $info['files'] = $fileEntries;
        } else {
            $info['length'] = $total;
        }
        if ($private) {
            $info['private'] = 1;
        }

        $root = [
            'announce' => $trackers[0],
            'announce-list' => array_map(static fn (string $t): array => [$t], $trackers),
            'info' => $info,
            'creation date' => time(),
            'created by' => 'PHP-BT 1.0',
        ];
        if ($comment !== null && $comment !== '') {
            $root['comment'] = $comment;
        }

        return Bencode::encode($root);
    }

    public static function validatePieceLength(int $pieceLength): void
    {
        if ($pieceLength < self::MIN_PIECE_LENGTH
            || $pieceLength > self::MAX_PIECE_LENGTH
            || ($pieceLength & ($pieceLength - 1)) !== 0
        ) {
            throw new RuntimeException(sprintf(
                'Piece length must be a power of two between %d and %d bytes',
                self::MIN_PIECE_LENGTH,
                self::MAX_PIECE_LENGTH
            ));
        }
    }

    /**
     * Aims for roughly 1000-2000 pieces, clamped to [16 KiB, 4 MiB], always a power of two.
     */
    public static function choosePieceLength(int $totalLength): int
    {
        $pieceLength = self::MIN_PIECE_LENGTH;
        while ($pieceLength < self::MAX_PIECE_LENGTH
            && (int) ceil($totalLength / $pieceLength) > 1500
        ) {
            $pieceLength *= 2;
        }
        return $pieceLength;
    }

    /**
     * Streams all files as one concatenated byte stream and hashes each piece.
     *
     * @param array<int, array{0:string, 1:int}> $sourceFiles
     */
    private static function hashPieces(array $sourceFiles, int $pieceLength): string
    {
        $hashes = '';
        $buffer = '';
        foreach ($sourceFiles as [$filePath, $length]) {
            $fh = @fopen($filePath, 'rb');
            if ($fh === false) {
                throw new RuntimeException("Cannot open file for reading: {$filePath}");
            }
            $remaining = $length;
            while ($remaining > 0) {
                $chunk = fread($fh, min(1048576, $remaining));
                if ($chunk === false || $chunk === '') {
                    fclose($fh);
                    throw new RuntimeException("Read error while hashing: {$filePath}");
                }
                $remaining -= strlen($chunk);
                $buffer .= $chunk;
                while (strlen($buffer) >= $pieceLength) {
                    $hashes .= sha1(substr($buffer, 0, $pieceLength), true);
                    $buffer = substr($buffer, $pieceLength);
                }
            }
            fclose($fh);
        }
        if ($buffer !== '') {
            $hashes .= sha1($buffer, true);
        }
        return $hashes;
    }
}
