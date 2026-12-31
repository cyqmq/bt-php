<?php
declare(strict_types=1);

namespace Bt;

use OutOfBoundsException;
use RuntimeException;

/**
 * Parsed BitTorrent v1 metainfo (.torrent).
 */
final class Torrent
{
    public string $announce = '';
    /** @var string[] */
    public array $trackers = [];
    public string $name = '';
    public string $infoHash = '';      // 20 raw bytes
    public string $infoHashHex = '';
    public int $pieceLength = 0;
    public int $pieceCount = 0;
    /** @var string[] 20 raw bytes each */
    public array $pieceHashes = [];
    /**
     * @var array<int, array{offset:int, length:int, path:string}>
     *      "path" is relative to the download directory and already sanitized.
     */
    public array $files = [];
    public int $totalLength = 0;
    public bool $multiFile = false;
    public bool $isPrivate = false;
    public ?string $comment = null;
    public ?string $createdBy = null;
    public ?int $creationDate = null;
    public string $source = '';

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("Torrent file not found: {$path}");
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new RuntimeException("Cannot read torrent file: {$path}");
        }
        $torrent = self::fromData($data);
        $torrent->source = $path;
        return $torrent;
    }

    public static function fromData(string $data): self
    {
        try {
            $decoded = Bencode::decode($data);
            $rawInfo = Bencode::rawDictValue($data, 'info');
        } catch (RuntimeException $e) {
            throw new RuntimeException('Invalid torrent file: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid torrent file: top-level value is not a dictionary');
        }
        if ($rawInfo === null || !isset($decoded['info']) || !is_array($decoded['info'])) {
            throw new RuntimeException('Invalid torrent file: missing "info" dictionary');
        }
        $info = $decoded['info'];

        $t = new self();
        $t->infoHash = sha1($rawInfo, true);
        $t->infoHashHex = bin2hex($t->infoHash);

        // --- Trackers (BEP 12 announce-list + plain announce) ---
        $trackers = [];
        if (isset($decoded['announce-list']) && is_array($decoded['announce-list'])) {
            foreach ($decoded['announce-list'] as $tier) {
                if (!is_array($tier)) {
                    continue;
                }
                foreach ($tier as $url) {
                    if (is_string($url) && $url !== '') {
                        $trackers[] = $url;
                    }
                }
            }
        }
        if (isset($decoded['announce']) && is_string($decoded['announce']) && $decoded['announce'] !== '') {
            $t->announce = $decoded['announce'];
            array_unshift($trackers, $t->announce);
        }
        $trackers = array_values(array_unique($trackers));
        $t->trackers = $trackers;
        if ($t->announce === '' && $trackers !== []) {
            $t->announce = $trackers[0];
        }

        if (isset($decoded['comment']) && is_string($decoded['comment'])) {
            $t->comment = $decoded['comment'];
        }
        if (isset($decoded['created by']) && is_string($decoded['created by'])) {
            $t->createdBy = $decoded['created by'];
        }
        if (isset($decoded['creation date']) && is_int($decoded['creation date'])) {
            $t->creationDate = $decoded['creation date'];
        }

        $t->isPrivate = isset($info['private']) && (int) $info['private'] === 1;

        // --- Info dictionary ---
        $name = $info['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new RuntimeException('Invalid torrent file: missing info.name');
        }
        $t->name = $name;
        $safeName = self::sanitizeComponent($name, 'torrent');

        $pieceLength = $info['piece length'] ?? null;
        if (!is_int($pieceLength) || $pieceLength <= 0) {
            throw new RuntimeException('Invalid torrent file: bad info."piece length"');
        }
        $t->pieceLength = $pieceLength;

        $pieces = $info['pieces'] ?? null;
        if (!is_string($pieces) || strlen($pieces) % 20 !== 0) {
            throw new RuntimeException('Invalid torrent file: info.pieces must be a multiple of 20 bytes');
        }
        $t->pieceHashes = $pieces === '' ? [] : str_split($pieces, 20);
        $t->pieceCount = count($t->pieceHashes);

        $files = [];
        if (array_key_exists('length', $info)) {
            // Single-file mode
            $length = $info['length'];
            if (!is_int($length) || $length < 0) {
                throw new RuntimeException('Invalid torrent file: bad info.length');
            }
            $t->multiFile = false;
            $t->totalLength = $length;
            $files[] = ['offset' => 0, 'length' => $length, 'path' => $safeName];
        } elseif (isset($info['files']) && is_array($info['files']) && $info['files'] !== []) {
            // Multi-file mode
            $t->multiFile = true;
            $offset = 0;
            foreach ($info['files'] as $i => $file) {
                if (!is_array($file)
                    || !isset($file['length'], $file['path'])
                    || !is_int($file['length'])
                    || $file['length'] < 0
                    || !is_array($file['path'])
                    || $file['path'] === []
                ) {
                    throw new RuntimeException("Invalid torrent file: bad info.files[$i]");
                }
                $parts = [];
                foreach ($file['path'] as $part) {
                    if (!is_string($part)) {
                        throw new RuntimeException("Invalid torrent file: bad path component in info.files[$i]");
                    }
                    $parts[] = self::sanitizeComponent($part, '_');
                }
                $files[] = [
                    'offset' => $offset,
                    'length' => $file['length'],
                    'path' => $safeName . '/' . implode('/', $parts),
                ];
                $offset += $file['length'];
            }
            $t->totalLength = $offset;
        } else {
            throw new RuntimeException('Invalid torrent file: info must contain "length" or "files"');
        }

        if ($t->totalLength <= 0) {
            throw new RuntimeException('Torrent contains no data');
        }

        $expected = (int) ceil($t->totalLength / $t->pieceLength);
        if ($expected !== $t->pieceCount) {
            throw new RuntimeException(sprintf(
                'Corrupt torrent: %d piece hashes given, %d expected for %d bytes with %d byte pieces',
                $t->pieceCount,
                $expected,
                $t->totalLength,
                $t->pieceLength
            ));
        }

        $t->files = $files;
        return $t;
    }

    public function pieceSize(int $index): int
    {
        if ($index < 0 || $index >= $this->pieceCount) {
            throw new OutOfBoundsException("Piece index out of range: {$index}");
        }
        if ($index === $this->pieceCount - 1) {
            return $this->totalLength - ($this->pieceCount - 1) * $this->pieceLength;
        }
        return $this->pieceLength;
    }

    public function pieceOffset(int $index): int
    {
        if ($index < 0 || $index >= $this->pieceCount) {
            throw new OutOfBoundsException("Piece index out of range: {$index}");
        }
        return $index * $this->pieceLength;
    }

    /** Absolute path of a file inside the download directory. */
    public function resolvePath(string $downloadDir, int $fileIndex): string
    {
        if (!isset($this->files[$fileIndex])) {
            throw new OutOfBoundsException("File index out of range: {$fileIndex}");
        }
        return rtrim($downloadDir, "/\\") . '/' . $this->files[$fileIndex]['path'];
    }

    /**
     * Makes a single path component safe on Windows and POSIX:
     * strips separators / drive letters / control chars / Windows-reserved names.
     */
    public static function sanitizeComponent(string $name, string $fallback = '_'): string
    {
        $name = str_replace(["\0", '/', '\\'], '_', $name);
        $name = preg_replace('/[\x00-\x1F\x7F<>:"|?*]/', '_', $name) ?? $name;
        $name = trim($name, " .");
        if ($name === '' || $name === '.' || $name === '..') {
            $name = $fallback;
        }
        if (preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i', $name)) {
            $name = '_' . $name;
        }
        return $name;
    }
}
