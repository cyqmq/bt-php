<?php
declare(strict_types=1);

namespace Bt;

/**
 * Piece/block bookkeeping for a download: verified pieces, in-progress piece buffers,
 * per-block pending request counts, peer availability and the block picker.
 *
 * This class has no I/O and no networking, so it can be unit tested directly.
 */
final class DownloadState
{
    public const BLOCK_SIZE = 16384;

    public int $verifiedCount = 0;
    public int $verifiedBytes = 0;

    /** @var array<int, true> piece index => true */
    private array $have = [];

    /** @var array<int, int> piece index => number of connected peers that have it */
    private array $availability = [];

    /**
     * @var array<int, array{buf:string, have:array<int,bool>, blocks:int, size:int, received:int}>
     */
    private array $active = [];

    /** @var array<int, array<int, int>> piece => block => number of outstanding requests */
    private array $pending = [];

    private int $maxActive;

    /**
     * @param int[] $initialHave Piece indexes already present and verified on disk
     * @param int   $activeMemoryBudget Soft cap (bytes) for in-progress piece buffers
     */
    public function __construct(
        private Torrent $torrent,
        array $initialHave = [],
        int $activeMemoryBudget = 67108864
    ) {
        foreach ($initialHave as $index) {
            $index = (int) $index;
            if ($index < 0 || $index >= $torrent->pieceCount || isset($this->have[$index])) {
                continue;
            }
            $this->have[$index] = true;
            $this->verifiedCount++;
            $this->verifiedBytes += $torrent->pieceSize($index);
        }
        $this->maxActive = max(4, min(48, intdiv($activeMemoryBudget, max(1, $torrent->pieceLength))));
    }

    public function hasPiece(int $index): bool
    {
        return isset($this->have[$index]);
    }

    public function isComplete(): bool
    {
        return $this->verifiedCount >= $this->torrent->pieceCount;
    }

    public function remainingPieces(): int
    {
        return $this->torrent->pieceCount - $this->verifiedCount;
    }

    public function remainingBytes(): int
    {
        return $this->torrent->totalLength - $this->verifiedBytes;
    }

    public function maxActivePieces(): int
    {
        return $this->maxActive;
    }

    public function activeCount(): int
    {
        return count($this->active);
    }

    public function isActive(int $index): bool
    {
        return isset($this->active[$index]);
    }

    /** Marks a piece as verified & stored (called after the piece passed SHA-1 and was written). */
    public function markHave(int $index): void
    {
        if (isset($this->have[$index])) {
            return;
        }
        $this->have[$index] = true;
        $this->verifiedCount++;
        $this->verifiedBytes += $this->torrent->pieceSize($index);
        unset($this->active[$index], $this->pending[$index]);
    }

    public static function bitfieldHas(string $bitfield, int $piece): bool
    {
        if ($bitfield === '') {
            return false;
        }
        $byte = ord($bitfield[$piece >> 3] ?? "\0");
        return ($byte & (0x80 >> ($piece & 7))) !== 0;
    }

    /** Builds our "have" bitfield message payload (MSB first, spare bits zero). */
    public function buildBitfield(): string
    {
        $pc = $this->torrent->pieceCount;
        $len = intdiv($pc + 7, 8);
        $bits = str_repeat("\0", $len);
        foreach ($this->have as $index => $_) {
            $bits[$index >> 3] = chr(ord($bits[$index >> 3]) | (0x80 >> ($index & 7)));
        }
        return $bits;
    }

    /** Bitfield of pieces we still need (spare bits are zero). */
    public function buildMissingBitfield(): string
    {
        $pc = $this->torrent->pieceCount;
        $len = intdiv($pc + 7, 8);
        $out = '';
        for ($byte = 0; $byte < $len; $byte++) {
            $have = 0;
            $base = $byte * 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $idx = $base + $bit;
                if ($idx >= $pc) {
                    break;
                }
                if (isset($this->have[$idx])) {
                    $have |= 0x80 >> $bit;
                }
            }
            $mask = 0xFF;
            if ($byte === $len - 1 && ($pc & 7) !== 0) {
                $mask = (0xFF << (8 - ($pc & 7))) & 0xFF;
            }
            $out .= chr((~$have) & $mask & 0xFF);
        }
        return $out;
    }

    public function addAvailability(int $piece, int $delta): void
    {
        $this->availability[$piece] = max(0, ($this->availability[$piece] ?? 0) + $delta);
    }

    public function availability(int $piece): int
    {
        return $this->availability[$piece] ?? 0;
    }

    public function addPending(int $piece, int $block): void
    {
        $this->pending[$piece][$block] = ($this->pending[$piece][$block] ?? 0) + 1;
    }

    public function removePending(int $piece, int $block): void
    {
        if (!isset($this->pending[$piece][$block])) {
            return;
        }
        $this->pending[$piece][$block]--;
        if ($this->pending[$piece][$block] <= 0) {
            unset($this->pending[$piece][$block]);
            if ($this->pending[$piece] === []) {
                unset($this->pending[$piece]);
            }
        }
    }

    public function pendingCount(int $piece, int $block): int
    {
        return $this->pending[$piece][$block] ?? 0;
    }

    /**
     * Picks the next block to request from a peer.
     *
     * Strategy:
     *  1. Finish pieces already in progress (fewest missing blocks first) using blocks
     *     nobody is currently fetching (pending == 0).
     *  2. Start a new piece the peer has, rarest first (random tie-break), while the
     *     in-progress buffer budget allows.
     *  3. Endgame: when very few pieces are missing, allow duplicate requests for blocks
     *     that are already pending elsewhere, unless this peer already requested them.
     *
     * The returned block is already counted as pending (call removePending() when the
     * request resolves or the peer disconnects).
     *
     * @param string                $peerBitfield       Peer's have-bitfield
     * @param array<string,mixed>   $peerRequestedKeys  Keys "piece:block" currently outstanding at this peer
     * @return array{index:int, block:int, begin:int, length:int}|null
     */
    public function pickBlock(string $peerBitfield, array $peerRequestedKeys, int $endgameThreshold = 4): ?array
    {
        if ($peerBitfield === '' || $this->isComplete()) {
            return null;
        }

        // 1. Continue in-progress pieces (prefer the one closest to completion).
        $best = null;
        $bestBlock = -1;
        $bestRemaining = PHP_INT_MAX;
        foreach ($this->active as $index => $st) {
            if (isset($this->have[$index]) || !self::bitfieldHas($peerBitfield, $index)) {
                continue;
            }
            for ($b = 0; $b < $st['blocks']; $b++) {
                if ($st['have'][$b] || ($this->pending[$index][$b] ?? 0) > 0) {
                    continue;
                }
                $remaining = $st['blocks'] - $st['received'];
                if ($remaining < $bestRemaining) {
                    $bestRemaining = $remaining;
                    $best = $index;
                    $bestBlock = $b;
                }
                break;
            }
        }
        if ($best !== null) {
            return $this->makeRequest($best, $bestBlock);
        }

        // 2. Start a new piece, rarest first.
        if (count($this->active) < $this->maxActive) {
            $chosen = null;
            $chosenAvail = PHP_INT_MAX;
            $ties = 0;
            $pc = $this->torrent->pieceCount;
            for ($i = 0; $i < $pc; $i++) {
                if (isset($this->have[$i]) || isset($this->active[$i])) {
                    continue;
                }
                if (!self::bitfieldHas($peerBitfield, $i)) {
                    continue;
                }
                $avail = $this->availability[$i] ?? 0;
                if ($avail < $chosenAvail) {
                    $chosenAvail = $avail;
                    $chosen = $i;
                    $ties = 1;
                } elseif ($avail === $chosenAvail) {
                    $ties++;
                    if (random_int(1, $ties) === 1) {
                        $chosen = $i;
                    }
                }
            }
            if ($chosen !== null) {
                $this->initActive($chosen);
                return $this->makeRequest($chosen, 0);
            }
        }

        // 3. Endgame duplicate requests.
        if ($this->remainingPieces() <= $endgameThreshold) {
            foreach ($this->active as $index => $st) {
                if (isset($this->have[$index]) || !self::bitfieldHas($peerBitfield, $index)) {
                    continue;
                }
                for ($b = 0; $b < $st['blocks']; $b++) {
                    if ($st['have'][$b]) {
                        continue;
                    }
                    if (isset($peerRequestedKeys[$index . ':' . $b])) {
                        continue;
                    }
                    return $this->makeRequest($index, $b);
                }
            }
        }

        return null;
    }

    /**
     * Feeds a received block into the in-progress piece buffer.
     *
     * @return array{status:string, data?:string}
     *         status: "invalid" | "duplicate" | "progress" | "completed" | "failed"
     *         "completed" carries the full piece in "data"; the caller must persist it and
     *         then call markHave(). "failed" means SHA-1 mismatch (state was discarded).
     */
    public function receiveBlock(int $index, int $block, int $begin, string $data): array
    {
        if (isset($this->have[$index])) {
            return ['status' => 'duplicate'];
        }
        if (!isset($this->active[$index])) {
            return ['status' => 'invalid'];
        }
        $st = &$this->active[$index];
        if ($block < 0 || $block >= $st['blocks']) {
            return ['status' => 'invalid'];
        }
        $expectedBegin = $block * self::BLOCK_SIZE;
        $expectedLen = min(self::BLOCK_SIZE, $st['size'] - $expectedBegin);
        if ($begin !== $expectedBegin || strlen($data) !== $expectedLen) {
            return ['status' => 'invalid'];
        }
        if ($st['have'][$block]) {
            return ['status' => 'duplicate'];
        }
        $st['buf'] = substr_replace($st['buf'], $data, $begin, $expectedLen);
        $st['have'][$block] = true;
        $st['received']++;
        if ($st['received'] < $st['blocks']) {
            return ['status' => 'progress'];
        }
        $pieceData = $st['buf'];
        unset($this->active[$index], $this->pending[$index]);
        if (!hash_equals($this->torrent->pieceHashes[$index], sha1($pieceData, true))) {
            return ['status' => 'failed'];
        }
        return ['status' => 'completed', 'data' => $pieceData];
    }

    private function initActive(int $index): void
    {
        $size = $this->torrent->pieceSize($index);
        $blocks = intdiv($size + self::BLOCK_SIZE - 1, self::BLOCK_SIZE);
        $this->active[$index] = [
            'buf' => str_repeat("\0", $size),
            'have' => array_fill(0, $blocks, false),
            'blocks' => $blocks,
            'size' => $size,
            'received' => 0,
        ];
    }

    /** @return array{index:int, block:int, begin:int, length:int} */
    private function makeRequest(int $index, int $block): array
    {
        $size = $this->torrent->pieceSize($index);
        $begin = $block * self::BLOCK_SIZE;
        $length = min(self::BLOCK_SIZE, $size - $begin);
        $this->pending[$index][$block] = ($this->pending[$index][$block] ?? 0) + 1;
        return ['index' => $index, 'block' => $block, 'begin' => $begin, 'length' => $length];
    }
}
