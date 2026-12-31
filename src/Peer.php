<?php
declare(strict_types=1);

namespace Bt;

/**
 * State of a single peer TCP connection plus wire-format helpers (BEP 3).
 */
final class Peer
{
    public const MAX_MESSAGE_LENGTH = 262144; // 256 KiB, plenty for 16-32 KiB blocks
    public const MAX_REQUEST_LENGTH = 32768;

    public const STATE_CONNECTING = 0;  // TCP connect in progress (outgoing only)
    public const STATE_HANDSHAKE = 1;   // waiting for the 68-byte BitTorrent handshake
    public const STATE_CONNECTED = 2;
    public const STATE_CLOSED = 3;

    /** @var resource|null */
    public $stream = null;

    public string $ip;
    public int $port;
    public string $endpoint;
    public bool $outgoing;

    public int $state = self::STATE_CONNECTING;

    public string $peerId = '';
    public float $createdAt;
    public float $connectedAt = 0.0;
    public float $lastRecvAt = 0.0;
    public float $lastSendAt = 0.0;
    public float $lastBlockAt = 0.0;
    public float $lastRequestAt = 0.0;

    public string $inBuf = '';
    public string $outBuf = '';
    public bool $handshakeSent = false;
    public bool $handshakeReceived = false;

    public bool $amChoking = true;
    public bool $amInterested = false;
    public bool $peerChoking = true;
    public bool $peerInterested = false;

    public bool $hasBitfield = false;
    public string $bitfield = '';

    /** @var array<string, array{index:int, block:int, begin:int, length:int}> key "piece:block" */
    public array $outstanding = [];

    public int $downloaded = 0; // payload bytes received from this peer
    public int $uploaded = 0;   // payload bytes sent to this peer

    public float $lastUnchokeAt = 0.0;
    public ?string $closeReason = null;

    public function __construct(string $ip, int $port, bool $outgoing)
    {
        $this->ip = $ip;
        $this->port = $port;
        $this->endpoint = self::formatHostPort($ip, $port);
        $this->outgoing = $outgoing;
        $this->createdAt = microtime(true);
    }

    /**
     * Starts a non-blocking outgoing TCP connection. Returns null when the attempt
     * cannot even be initiated.
     */
    public static function connect(string $ip, int $port): ?self
    {
        $uri = 'tcp://' . self::formatHostPort($ip, $port);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            $uri,
            $errno,
            $errstr,
            5,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
        );
        if ($stream === false) {
            return null;
        }
        stream_set_blocking($stream, false);
        @stream_set_write_buffer($stream, 0);

        $peer = new self($ip, $port, true);
        $peer->stream = $stream;
        $peer->state = self::STATE_CONNECTING;
        return $peer;
    }

    public static function formatHostPort(string $ip, int $port): string
    {
        if (str_contains($ip, ':') && $ip[0] !== '[') {
            return '[' . $ip . ']:' . $port;
        }
        return $ip . ':' . $port;
    }

    public static function handshake(string $infoHash, string $peerId): string
    {
        return chr(19) . 'BitTorrent protocol' . "\x00\x00\x00\x00\x00\x00\x00\x00" . $infoHash . $peerId;
    }

    // ---- Message constructors (length prefix + id + payload) ----

    public static function msgKeepAlive(): string
    {
        return "\x00\x00\x00\x00";
    }

    public static function msgSimple(int $id): string
    {
        return pack('NC', 1, $id);
    }

    public static function msgHave(int $piece): string
    {
        return pack('NC', 5, 4) . pack('N', $piece);
    }

    public static function msgBitfield(string $bits): string
    {
        return pack('NC', 1 + strlen($bits), 5) . $bits;
    }

    public static function msgRequest(int $index, int $begin, int $length): string
    {
        return pack('NC', 13, 6) . pack('NNN', $index, $begin, $length);
    }

    public static function msgPiece(int $index, int $begin, string $block): string
    {
        return pack('NC', 9 + strlen($block), 7) . pack('NN', $index, $begin) . $block;
    }

    public static function msgCancel(int $index, int $begin, int $length): string
    {
        return pack('NC', 13, 8) . pack('NNN', $index, $begin, $length);
    }
}
