<?php
declare(strict_types=1);

namespace Bt;

use RuntimeException;
use Throwable;

/**
 * Single-process, non-blocking BitTorrent client engine (download + seed).
 *
 * The event loop monitors the listening socket and all peer sockets with
 * stream_select(); protocol handling is driven by socket readiness and timers.
 */
final class Downloader
{
    private Torrent $torrent;
    private Storage $storage;
    private DownloadState $state;
    private TrackerClient $trackerClient;
    private string $peerId;
    private string $downloadDir;
    private int $listenPort;

    /** @var resource|null */
    private $listenSocket = null;

    /** @var array<int, Peer> keyed by spl_object_id() */
    private array $peers = [];

    /** @var array<string, array{ip:string, port:int, lastAttempt:float, failures:int}> */
    private array $knownPeers = [];

    /** @var array<string, true> endpoints currently connecting/connected (outgoing) */
    private array $connectedEndpoints = [];

    /** @var array<int, array{url:string, nextAt:float, interval:int, failures:int}> */
    private array $trackers = [];

    private bool $seed;
    private bool $seedOnly;
    private bool $quiet;
    private bool $verbose;
    private bool $forceCheck;
    private bool $useTrackers;
    private int $maxPeers;
    private int $maxUploads;
    private int $pipeline;
    private int $numwant;
    private int $endgameThreshold;
    private int $bitfieldLen = 0;
    private string $localIp = '';

    /** @var string[] raw --peer specs */
    private array $extraPeerSpecs = [];

    private float $startTime = 0.0;
    private float $lastHousekeeping = 0.0;
    private float $lastProgressAt = 0.0;
    private float $lastSpeedAt = 0.0;
    private float $lastUnchokeRotateAt = 0.0;
    private int $lastSpeedDownloaded = 0;
    private int $lastSpeedUploaded = 0;
    private float $dlSpeed = 0.0;
    private float $ulSpeed = 0.0;
    private int $downloaded = 0;
    private int $uploaded = 0;
    private int $connectionsTotal = 0;
    private int $rejectedIncoming = 0;
    private int $lastLineLen = 0;

    private bool $complete = false;
    private bool $startedAnnounced = false;
    private bool $completedAnnounced = false;
    private bool $stoppedAnnounced = false;
    private bool $stopRequested = false;
    private bool $shutdownDone = false;

    /**
     * @param array{
     *   dir?:string, port?:int, seed?:bool, seedOnly?:bool, quiet?:bool, verbose?:bool,
     *   maxPeers?:int, maxUploads?:int, pipeline?:int, numwant?:int,
     *   check?:bool, peers?:string[], noTracker?:bool
     * } $options
     */
    public function __construct(Torrent $torrent, array $options = [])
    {
        $this->torrent = $torrent;
        $this->downloadDir = (string) ($options['dir'] ?? getcwd() ?: '.');
        $port = (int) ($options['port'] ?? 6881);
        if ($port < 0 || $port > 65535) {
            throw new RuntimeException("Invalid port: {$port}");
        }
        $this->listenPort = $port;
        $this->seed = (bool) ($options['seed'] ?? false);
        $this->seedOnly = (bool) ($options['seedOnly'] ?? false);
        $this->quiet = (bool) ($options['quiet'] ?? false);
        $this->verbose = (bool) ($options['verbose'] ?? false);
        $this->forceCheck = (bool) ($options['check'] ?? false);
        $this->useTrackers = !($options['noTracker'] ?? false);
        $this->maxPeers = max(1, min(50, (int) ($options['maxPeers'] ?? 30)));
        $this->maxUploads = max(1, min(50, (int) ($options['maxUploads'] ?? 6)));
        $this->pipeline = max(1, min(64, (int) ($options['pipeline'] ?? 16)));
        $this->numwant = max(0, min(200, (int) ($options['numwant'] ?? 50)));
        $this->endgameThreshold = 4;
        $this->extraPeerSpecs = array_values(array_map('strval', $options['peers'] ?? []));
        $this->trackerClient = new TrackerClient();

        // Azureus-style peer id: "-PB0100-" + 12 random alphanumerics = 20 bytes
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $suffix = '';
        for ($i = 0; $i < 12; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $this->peerId = '-PB0100-' . $suffix;
    }

    public function peerId(): string
    {
        return $this->peerId;
    }

    public function run(): int
    {
        $this->startTime = microtime(true);
        try {
            $this->init();
            $this->loop();
        } finally {
            $this->shutdown();
        }
        return 0;
    }

    // ------------------------------------------------------------------ setup

    private function init(): void
    {
        $this->storage = new Storage($this->torrent, $this->downloadDir);
        $this->bitfieldLen = intdiv($this->torrent->pieceCount + 7, 8);
        $this->localIp = (string) gethostbyname(gethostname() ?: 'localhost');
        $this->lastSpeedAt = microtime(true);
        $this->lastUnchokeRotateAt = microtime(true);

        // 1. Verify existing data on disk (resume support).
        $have = [];
        $candidates = 0;
        for ($i = 0; $i < $this->torrent->pieceCount; $i++) {
            if (!$this->forceCheck && !$this->storage->hasPieceData($i)) {
                continue;
            }
            $candidates++;
            if ($this->storage->verifyPiece($i, true)) {
                $have[] = $i;
            }
        }
        if ($candidates > 0 || $this->forceCheck) {
            $this->log(sprintf(
                'Existing data: %d/%d pieces verified (%.1f%%) in %s',
                count($have),
                $this->torrent->pieceCount,
                100.0 * count($have) / max(1, $this->torrent->pieceCount),
                $this->downloadDir
            ));
        }

        $this->state = new DownloadState($this->torrent, $have);

        // 2. Listen socket (also opened while downloading so others can connect to us).
        $actualPort = 0;
        $this->listenSocket = $this->createListenSocket($this->listenPort, $actualPort);
        $this->listenPort = $actualPort;

        // 3. Trackers & manual peers.
        if ($this->useTrackers) {
            foreach ($this->torrent->trackers as $url) {
                $this->trackers[] = ['url' => $url, 'nextAt' => 0.0, 'interval' => 1800, 'failures' => 0];
            }
        }
        foreach ($this->extraPeerSpecs as $spec) {
            $this->addExtraPeer($spec);
        }

        $this->complete = $this->state->isComplete();

        if ($this->seedOnly && !$this->complete) {
            throw new RuntimeException(sprintf(
                'Cannot seed: data is incomplete (%d/%d pieces verified in %s). Download it first or check --dir.',
                $this->state->verifiedCount,
                $this->torrent->pieceCount,
                $this->downloadDir
            ));
        }
        if (!$this->seed && !$this->complete && $this->trackers === [] && $this->knownPeers === []) {
            throw new RuntimeException('No trackers in this torrent and no --peer given; cannot find peers. Add --peer ip:port.');
        }

        $this->log(sprintf(
            'Torrent: %s  [%s]  %s in %d piece(s) of %s',
            $this->torrent->name,
            $this->torrent->infoHashHex,
            $this->formatBytes($this->torrent->totalLength),
            $this->torrent->pieceCount,
            $this->formatBytes($this->torrent->pieceLength)
        ));
        $this->log(sprintf('Peer ID: %s  Listening on port %d  Max peers: %d', $this->peerId, $this->listenPort, $this->maxPeers));

        if ($this->complete) {
            if ($this->seed) {
                $this->log('All pieces verified. Seeding - press Ctrl+C to stop.');
            } else {
                $this->log('All data is already complete. Nothing to download (use "seed" to keep sharing).');
            }
        } elseif ($this->useTrackers && $this->trackers === [] && $this->knownPeers !== []) {
            $this->log('No trackers in torrent; using manual peers only.');
        }

        // 4. First announce (event=started).
        if ($this->trackers !== []) {
            $this->startedAnnounced = true;
            $this->announceAll('started');
            if (!$this->complete && $this->knownPeers === []) {
                $this->log('No peers known yet; waiting for tracker updates...');
            }
        }
        if ($this->seed && $this->trackers === [] && !$this->quiet) {
            $this->log('No trackers; waiting for incoming peer connections.');
        }

        $this->setupSignalHandler();
    }

    /** @return resource */
    private function createListenSocket(int $port, ?int &$actualPort)
    {
        $context = stream_context_create(['socket' => ['backlog' => 128]]);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_server(
            "tcp://0.0.0.0:{$port}",
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context
        );
        if ($sock === false) {
            throw new RuntimeException("Cannot listen on TCP port {$port}: {$errstr} (try another port with --port)");
        }
        stream_set_blocking($sock, false);
        $name = (string) stream_socket_get_name($sock, false);
        $pos = strrpos($name, ':');
        $actualPort = $pos === false ? $port : (int) substr($name, $pos + 1);
        return $sock;
    }

    private function setupSignalHandler(): void
    {
        if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(function (int $event): bool {
                $this->stopRequested = true;
                return true;
            });
            return;
        }
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $handler = function (): void {
                $this->stopRequested = true;
            };
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
    }

    // ---------------------------------------------------------------- main loop

    private function loop(): void
    {
        while (true) {
            if ($this->stopRequested) {
                break;
            }
            if ($this->state->isComplete()) {
                if (!$this->complete) {
                    $this->onComplete();
                }
                if (!$this->seed) {
                    break;
                }
            }

            $now = microtime(true);
            if ($now - $this->lastHousekeeping >= 0.25) {
                $this->housekeeping($now);
                $this->lastHousekeeping = $now;
            }
            foreach (array_keys($this->trackers) as $idx) {
                if ($this->trackers[$idx]['nextAt'] <= $now) {
                    $this->announceTracker($idx, null);
                }
            }

            $this->fillPeerSlots();
            $this->fillAllPipelines();
            $this->renderProgress($now);

            // Build select sets. Closed peers are skipped; they are removed at the end.
            $read = [];
            $write = [];
            if ($this->listenSocket !== null) {
                $read['listen'] = $this->listenSocket;
            }
            foreach ($this->peers as $pid => $peer) {
                if ($peer->state === Peer::STATE_CLOSED || $peer->stream === null) {
                    continue;
                }
                if ($peer->state !== Peer::STATE_CONNECTING) {
                    $read[$pid] = $peer->stream;
                }
                if ($peer->state === Peer::STATE_CONNECTING || $peer->outBuf !== '') {
                    $write[$pid] = $peer->stream;
                }
            }
            if ($read === [] && $write === []) {
                usleep(100000);
                $this->cleanupClosedPeers();
                continue;
            }
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 100000);
            if ($ready === false || $ready === 0) {
                $this->cleanupClosedPeers();
                continue;
            }

            // Writable first: completes non-blocking connects and flushes output buffers.
            foreach ($write as $pid => $stream) {
                if ($pid === 'listen') {
                    continue;
                }
                $peer = $this->peers[$pid] ?? null;
                if ($peer === null || $peer->state === Peer::STATE_CLOSED) {
                    continue;
                }
                $this->handleWritable($peer);
            }
            foreach ($read as $pid => $stream) {
                if ($pid === 'listen') {
                    $this->acceptIncoming();
                    continue;
                }
                $peer = $this->peers[$pid] ?? null;
                if ($peer === null || $peer->state === Peer::STATE_CLOSED) {
                    continue;
                }
                $this->handleReadable($peer);
            }
            $this->cleanupClosedPeers();
        }
    }

    // ---------------------------------------------------------------- trackers

    private function announceAll(?string $event, bool $onlyDue = false): void
    {
        $now = microtime(true);
        foreach (array_keys($this->trackers) as $idx) {
            if ($onlyDue && $this->trackers[$idx]['nextAt'] > $now) {
                continue;
            }
            $this->announceTracker($idx, $event);
        }
    }

    private function announceTracker(int $idx, ?string $event): void
    {
        if (!isset($this->trackers[$idx])) {
            return;
        }
        $url = $this->trackers[$idx]['url'];
        $params = [
            'info_hash' => $this->torrent->infoHash,
            'peer_id' => $this->peerId,
            'port' => $this->listenPort,
            'uploaded' => $this->uploaded,
            'downloaded' => $this->downloaded,
            'left' => $this->state->remainingBytes(),
            'numwant' => $this->numwant,
        ];
        if ($event !== null) {
            $params['event'] = $event;
        }
        try {
            $resp = $this->trackerClient->announce($url, $params);
            $this->trackers[$idx]['interval'] = max(2, $resp['interval']);
            $this->trackers[$idx]['nextAt'] = microtime(true) + $this->trackers[$idx]['interval'];
            $wasFailing = $this->trackers[$idx]['failures'] > 0;
            $this->trackers[$idx]['failures'] = 0;

            $new = 0;
            foreach ($resp['peers'] as $p) {
                if ($this->addCandidate($p['ip'], $p['port'])) {
                    $new++;
                }
            }
            if ($this->verbose || $new > 0 || $wasFailing) {
                $extra = '';
                if ($resp['seeders'] !== null || $resp['leechers'] !== null) {
                    $extra = sprintf(' (seeders=%s leechers=%s)', $resp['seeders'] ?? '?', $resp['leechers'] ?? '?');
                }
                $this->log(sprintf(
                    'Tracker %s: %d peer(s) returned, %d new, next announce in %ds%s',
                    $url,
                    count($resp['peers']),
                    $new,
                    $this->trackers[$idx]['interval'],
                    $extra
                ));
            }
        } catch (Throwable $e) {
            $this->trackers[$idx]['failures']++;
            $failures = $this->trackers[$idx]['failures'];
            $delay = min(300, 15 * $failures);
            $this->trackers[$idx]['nextAt'] = microtime(true) + $delay;
            if ($this->verbose || $failures <= 1 || $failures % 5 === 0) {
                $this->log(sprintf('Tracker %s error: %s (retry in %ds)', $url, $e->getMessage(), $delay));
            }
        }
    }

    private function addCandidate(string $ip, int $port): bool
    {
        $ip = trim($ip, "[]");
        if ($ip === '' || $port <= 0 || $port > 65535) {
            return false;
        }
        if ($this->isOwnEndpoint($ip, $port)) {
            return false;
        }
        $key = Peer::formatHostPort($ip, $port);
        if (isset($this->connectedEndpoints[$key]) || isset($this->knownPeers[$key])) {
            return false;
        }
        if (count($this->knownPeers) >= 2000) {
            return false;
        }
        $this->knownPeers[$key] = ['ip' => $ip, 'port' => $port, 'lastAttempt' => 0.0, 'failures' => 0];
        return true;
    }

    private function addExtraPeer(string $spec): void
    {
        $spec = trim($spec);
        $host = '';
        $port = 0;
        if (preg_match('/^\[([0-9a-fA-F:]+)\]:(\d+)$/', $spec, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        } elseif (preg_match('/^([^:]+):(\d+)$/', $spec, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        } else {
            throw new RuntimeException("Invalid peer address \"{$spec}\" (expected ip:port)");
        }
        if ($port <= 0 || $port > 65535) {
            throw new RuntimeException("Invalid port in peer address \"{$spec}\"");
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $resolved = gethostbyname($host);
            if ($resolved === $host) {
                throw new RuntimeException("Cannot resolve peer host \"{$host}\"");
            }
            $host = $resolved;
        }
        if (!$this->isOwnEndpoint($host, $port)) {
            $this->addCandidate($host, $port);
        }
    }

    private function isOwnEndpoint(string $ip, int $port): bool
    {
        if ($port !== $this->listenPort) {
            return false;
        }
        return in_array($ip, ['127.0.0.1', '::1', '0.0.0.0', '::', $this->localIp], true);
    }

    // ------------------------------------------------------------ peer lifecycle

    private function fillPeerSlots(): void
    {
        if ($this->state->isComplete() && !$this->seed) {
            return;
        }
        $open = 0;
        $connecting = 0;
        foreach ($this->peers as $peer) {
            if ($peer->state !== Peer::STATE_CLOSED) {
                $open++;
                if ($peer->state === Peer::STATE_CONNECTING) {
                    $connecting++;
                }
            }
        }
        if ($open >= $this->maxPeers || $connecting >= 8) {
            return;
        }
        $slots = $this->maxPeers - $open;
        $maxNew = min($slots, 8 - $connecting, 4);
        $now = microtime(true);

        foreach (array_keys($this->knownPeers) as $key) {
            if ($maxNew <= 0) {
                break;
            }
            if (isset($this->connectedEndpoints[$key])) {
                continue;
            }
            $kp = $this->knownPeers[$key];
            $delay = $kp['failures'] > 0
                ? min(300.0, 10.0 * (2 ** min(5, $kp['failures'] - 1)))
                : 5.0;
            if ($now - $kp['lastAttempt'] < $delay) {
                continue;
            }
            $this->knownPeers[$key]['lastAttempt'] = $now;
            $peer = Peer::connect($kp['ip'], $kp['port']);
            if ($peer === null) {
                $this->knownPeers[$key]['failures']++;
                continue;
            }
            $peer->bitfield = str_repeat("\0", $this->bitfieldLen);
            $this->peers[spl_object_id($peer)] = $peer;
            $this->connectedEndpoints[$key] = true;
            $this->connectionsTotal++;
            $maxNew--;
            if ($this->verbose) {
                $this->log("Connecting to {$key}");
            }
        }
    }

    private function acceptIncoming(): void
    {
        while (true) {
            $remote = '';
            $stream = @stream_socket_accept($this->listenSocket, 0, $remote);
            if ($stream === false) {
                break;
            }
            $open = 0;
            foreach ($this->peers as $peer) {
                if ($peer->state !== Peer::STATE_CLOSED) {
                    $open++;
                }
            }
            if ($open >= $this->maxPeers) {
                $this->rejectedIncoming++;
                @fclose($stream);
                continue;
            }
            stream_set_blocking($stream, false);
            @stream_set_write_buffer($stream, 0);
            [$ip, $port] = $this->parseRemoteAddress((string) $remote);
            $peer = new Peer($ip, $port, false);
            $peer->stream = $stream;
            $peer->state = Peer::STATE_HANDSHAKE;
            $peer->bitfield = str_repeat("\0", $this->bitfieldLen);
            $peer->connectedAt = microtime(true);
            $peer->lastRecvAt = $peer->connectedAt;
            $this->peers[spl_object_id($peer)] = $peer;
            if ($this->verbose) {
                $this->log("Incoming connection from {$peer->endpoint}");
            }
        }
    }

    /** @return array{0:string, 1:int} */
    private function parseRemoteAddress(string $remote): array
    {
        $pos = strrpos($remote, ':');
        if ($pos === false) {
            return [$remote, 0];
        }
        $ip = trim(substr($remote, 0, $pos), '[]');
        $port = (int) substr($remote, $pos + 1);
        return [$ip, $port];
    }

    private function handleWritable(Peer $peer): void
    {
        if ($peer->state === Peer::STATE_CONNECTING) {
            $name = @stream_socket_get_name($peer->stream, true);
            if ($name === false) {
                $this->closePeer($peer, 'connect failed');
                return;
            }
            $now = microtime(true);
            $peer->state = Peer::STATE_HANDSHAKE;
            $peer->connectedAt = $now;
            $peer->lastRecvAt = $now;
            $peer->lastSendAt = $now;
            if (isset($this->knownPeers[$peer->endpoint])) {
                $this->knownPeers[$peer->endpoint]['failures'] = 0;
            }
            if ($this->verbose) {
                $this->log("TCP connected to {$peer->endpoint}");
            }
            // Outgoing: send our handshake right away.
            $this->sendHandshake($peer);
        }
        $this->flush($peer);
    }

    private function handleReadable(Peer $peer): void
    {
        if ($peer->stream === null) {
            return;
        }
        $data = '';
        while (strlen($data) < 1048576) {
            $chunk = @fread($peer->stream, 65536);
            if ($chunk === false) {
                $this->closePeer($peer, 'read error');
                return;
            }
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if ($data === '') {
            if (feof($peer->stream)) {
                $this->closePeer($peer, 'connection closed by peer');
            }
            return;
        }
        $peer->lastRecvAt = microtime(true);
        $peer->inBuf .= $data;
        $this->processPeerBuffer($peer);
        if ($peer->state !== Peer::STATE_CLOSED) {
            $this->flush($peer);
        }
    }

    private function processPeerBuffer(Peer $peer): void
    {
        $buf = $peer->inBuf;
        $total = strlen($buf);
        $off = 0;
        while ($peer->state !== Peer::STATE_CLOSED) {
            if (!$peer->handshakeReceived) {
                if ($total - $off < 68) {
                    break;
                }
                $hs = substr($buf, $off, 68);
                $off += 68;
                if (!$this->processHandshake($peer, $hs)) {
                    break;
                }
                continue;
            }
            if ($total - $off < 4) {
                break;
            }
            $len = unpack('N', substr($buf, $off, 4))[1];
            if ($len > Peer::MAX_MESSAGE_LENGTH) {
                $this->closePeer($peer, "message too large ({$len} bytes)");
                break;
            }
            if ($total - $off < 4 + $len) {
                break;
            }
            $off += 4;
            if ($len === 0) {
                continue; // keep-alive
            }
            $id = ord($buf[$off]);
            $payload = substr($buf, $off + 1, $len - 1);
            $off += $len;
            $this->handleMessage($peer, $id, $payload);
        }
        if ($peer->state === Peer::STATE_CLOSED) {
            $peer->inBuf = '';
        } else {
            $peer->inBuf = $off >= $total ? '' : substr($buf, $off);
        }
    }

    private function processHandshake(Peer $peer, string $hs): bool
    {
        if (ord($hs[0]) !== 19 || substr($hs, 1, 19) !== 'BitTorrent protocol') {
            $this->closePeer($peer, 'invalid handshake');
            return false;
        }
        $infoHash = substr($hs, 28, 20);
        $peerId = substr($hs, 48, 20);
        if ($infoHash !== $this->torrent->infoHash) {
            $this->closePeer($peer, 'info hash mismatch');
            return false;
        }
        if ($peerId === $this->peerId) {
            $this->closePeer($peer, 'connected to self');
            return false;
        }

        // Resolve duplicate connections to the same peer deterministically: both sides
        // keep the connection initiated by the peer with the lexicographically smaller
        // peer id, so they never end up closing both connections.
        foreach ($this->peers as $other) {
            if ($other === $peer || $other->state !== Peer::STATE_CONNECTED || $other->peerId !== $peerId) {
                continue;
            }
            $newInitiator = $peer->outgoing ? $this->peerId : $peerId;
            $oldInitiator = $other->outgoing ? $this->peerId : $peerId;
            if (strcmp($newInitiator, $oldInitiator) < 0) {
                $this->closePeer($other, 'duplicate connection (new one wins)');
            } else {
                $this->closePeer($peer, 'duplicate connection');
                return false;
            }
        }

        $now = microtime(true);
        $peer->peerId = $peerId;
        $peer->handshakeReceived = true;
        $peer->connectedAt = $peer->connectedAt > 0 ? $peer->connectedAt : $now;
        $peer->lastRecvAt = $now;

        if (!$peer->handshakeSent) {
            $this->sendHandshake($peer);
        }
        if ($this->state->verifiedCount > 0) {
            $this->queue($peer, Peer::msgBitfield($this->state->buildBitfield()));
        }
        $peer->state = Peer::STATE_CONNECTED;
        $this->flush($peer);

        if ($this->verbose) {
            $this->log(sprintf('Handshake complete with %s (%s)', $peer->endpoint, $this->formatPeerId($peer->peerId)));
        }
        $this->updateInterest($peer);
        return true;
    }

    private function sendHandshake(Peer $peer): void
    {
        if ($peer->handshakeSent) {
            return;
        }
        $peer->handshakeSent = true;
        $this->queue($peer, Peer::handshake($this->torrent->infoHash, $this->peerId));
    }

    private function queue(Peer $peer, string $bytes): void
    {
        if ($peer->state === Peer::STATE_CLOSED) {
            return;
        }
        $peer->outBuf .= $bytes;
    }

    private function flush(Peer $peer): void
    {
        if ($peer->state === Peer::STATE_CLOSED || $peer->stream === null) {
            return;
        }
        while ($peer->outBuf !== '') {
            $n = @fwrite($peer->stream, $peer->outBuf, min(strlen($peer->outBuf), 65536));
            if ($n === false) {
                $this->closePeer($peer, 'write error');
                return;
            }
            if ($n === 0) {
                if (feof($peer->stream)) {
                    $this->closePeer($peer, 'connection closed while writing');
                }
                return;
            }
            $peer->outBuf = $n >= strlen($peer->outBuf) ? '' : substr($peer->outBuf, $n);
            $peer->lastSendAt = microtime(true);
        }
    }

    private function flushAll(): void
    {
        foreach ($this->peers as $peer) {
            if ($peer->state !== Peer::STATE_CLOSED && $peer->outBuf !== '') {
                $this->flush($peer);
            }
        }
    }

    private function closePeer(Peer $peer, string $reason): void
    {
        if ($peer->state === Peer::STATE_CLOSED) {
            return;
        }
        $wasConnected = $peer->state === Peer::STATE_CONNECTED;
        $peer->state = Peer::STATE_CLOSED;
        $peer->closeReason = $reason;
        if ($peer->stream !== null) {
            @fclose($peer->stream);
            $peer->stream = null;
        }
        $this->releaseOutstanding($peer);
        if ($peer->bitfield !== '') {
            $this->setPeerBitfield($peer, str_repeat("\0", strlen($peer->bitfield)));
        }
        $peer->inBuf = '';
        $peer->outBuf = '';
        unset($this->connectedEndpoints[$peer->endpoint]);
        if (isset($this->knownPeers[$peer->endpoint]) && !$wasConnected) {
            $this->knownPeers[$peer->endpoint]['failures']++;
        }
        if ($this->verbose) {
            $this->log("Peer {$peer->endpoint} closed: {$reason}" . ($wasConnected ? ' (was connected)' : ''));
        }
    }

    private function cleanupClosedPeers(): void
    {
        foreach ($this->peers as $pid => $peer) {
            if ($peer->state === Peer::STATE_CLOSED) {
                unset($this->peers[$pid]);
            }
        }
    }

    private function releaseOutstanding(Peer $peer): void
    {
        foreach ($peer->outstanding as $req) {
            $this->state->removePending($req['index'], $req['block']);
        }
        $peer->outstanding = [];
    }

    // --------------------------------------------------------------- protocol

    /** Replaces the peer's bitfield and keeps global availability counters in sync. */
    private function setPeerBitfield(Peer $peer, string $newBits): void
    {
        $old = $peer->bitfield;
        if ($old === '' || strlen($old) !== strlen($newBits)) {
            $old = str_repeat("\0", strlen($newBits));
        }
        $pc = $this->torrent->pieceCount;
        $len = strlen($newBits);
        for ($byte = 0; $byte < $len; $byte++) {
            $o = ord($old[$byte]);
            $n = ord($newBits[$byte]);
            if ($o === $n) {
                continue;
            }
            $diff = $o ^ $n;
            for ($bit = 0; $bit < 8; $bit++) {
                $mask = 0x80 >> $bit;
                if (($diff & $mask) === 0) {
                    continue;
                }
                $idx = $byte * 8 + $bit;
                if ($idx >= $pc) {
                    continue;
                }
                $this->state->addAvailability($idx, ($n & $mask) !== 0 ? 1 : -1);
            }
        }
        $peer->bitfield = $newBits;
    }

    private function updateInterest(Peer $peer): void
    {
        if ($peer->state !== Peer::STATE_CONNECTED) {
            return;
        }
        $need = false;
        if (!$this->state->isComplete()) {
            $missing = $this->state->buildMissingBitfield();
            if (strlen($peer->bitfield) === strlen($missing)) {
                $and = $peer->bitfield & $missing;
                $need = strspn($and, "\0") !== strlen($and);
            }
        }
        if ($need && !$peer->amInterested) {
            $peer->amInterested = true;
            $this->queue($peer, Peer::msgSimple(2)); // interested
        } elseif (!$need && $peer->amInterested) {
            $peer->amInterested = false;
            $this->queue($peer, Peer::msgSimple(3)); // not interested
        }
    }

    private function updateAllInterests(): void
    {
        foreach ($this->peers as $peer) {
            $this->updateInterest($peer);
        }
    }

    private function handleMessage(Peer $peer, int $id, string $payload): void
    {
        switch ($id) {
            case 0: // choke
                $peer->peerChoking = true;
                $this->releaseOutstanding($peer);
                break;

            case 1: // unchoke
                $peer->peerChoking = false;
                $this->fillPipeline($peer);
                break;

            case 2: // interested
                $peer->peerInterested = true;
                $this->updateUnchoke();
                break;

            case 3: // not interested
                $peer->peerInterested = false;
                $this->updateUnchoke();
                break;

            case 4: // have
                $this->handleHave($peer, $payload);
                break;

            case 5: // bitfield
                if (strlen($payload) !== $this->bitfieldLen) {
                    $this->closePeer($peer, 'invalid bitfield length');
                    return;
                }
                $peer->hasBitfield = true;
                $this->setPeerBitfield($peer, $payload);
                $this->updateInterest($peer);
                $this->fillPipeline($peer);
                break;

            case 6: // request
                $this->handleRequest($peer, $payload);
                break;

            case 7: // piece
                $this->handlePiece($peer, $payload);
                break;

            case 8: // cancel - we answer requests synchronously, nothing to cancel
            case 9: // port (DHT) - not supported, ignore
            case 20: // extended (BEP 10) - not advertised, ignore
                break;

            default:
                // Unknown message ids must be ignored for forward compatibility.
                break;
        }
    }

    private function handleHave(Peer $peer, string $payload): void
    {
        if (strlen($payload) !== 4) {
            $this->closePeer($peer, 'malformed have message');
            return;
        }
        $index = unpack('N', $payload)[1];
        if ($index >= $this->torrent->pieceCount) {
            $this->closePeer($peer, 'have index out of range');
            return;
        }
        if (!DownloadState::bitfieldHas($peer->bitfield, $index)) {
            $byte = $index >> 3;
            $bit = 0x80 >> ($index & 7);
            $peer->bitfield[$byte] = chr(ord($peer->bitfield[$byte]) | $bit);
            $this->state->addAvailability($index, 1);
            $this->updateInterest($peer);
            $this->fillPipeline($peer);
        }
    }

    private function handleRequest(Peer $peer, string $payload): void
    {
        if (strlen($payload) !== 12) {
            $this->closePeer($peer, 'malformed request message');
            return;
        }
        if ($peer->amChoking) {
            return; // ignore requests while choking
        }
        ['index' => $index, 'begin' => $begin, 'length' => $length] = unpack('Nindex/Nbegin/Nlength', $payload);
        if ($length <= 0 || $length > Peer::MAX_REQUEST_LENGTH || $index >= $this->torrent->pieceCount) {
            $this->closePeer($peer, 'invalid request parameters');
            return;
        }
        $pieceSize = $this->torrent->pieceSize($index);
        if ($begin + $length > $pieceSize) {
            $this->closePeer($peer, 'request exceeds piece size');
            return;
        }
        if (!$this->state->hasPiece($index)) {
            return; // we do not have this piece (yet): ignore
        }
        if (strlen($peer->outBuf) > 4 * 1024 * 1024) {
            return; // back-pressure: let the peer retry later
        }
        $piece = $this->storage->readPieceCached($index);
        if (strlen($piece) < $begin + $length) {
            $this->log("Upload read failed for piece {$index}");
            return;
        }
        $block = substr($piece, $begin, $length);
        $this->queue($peer, Peer::msgPiece($index, $begin, $block));
        $peer->uploaded += $length;
        $this->uploaded += $length;
    }

    private function handlePiece(Peer $peer, string $payload): void
    {
        if (strlen($payload) < 8) {
            $this->closePeer($peer, 'malformed piece message');
            return;
        }
        ['index' => $index, 'begin' => $begin] = unpack('Nindex/Nbegin', substr($payload, 0, 8));
        $block = substr($payload, 8);
        if ($index >= $this->torrent->pieceCount || ($begin & (DownloadState::BLOCK_SIZE - 1)) !== 0) {
            $this->closePeer($peer, 'invalid piece message');
            return;
        }
        $blockIndex = intdiv($begin, DownloadState::BLOCK_SIZE);
        $key = $index . ':' . $blockIndex;
        if (!isset($peer->outstanding[$key])) {
            return; // unsolicited or late duplicate block: ignore
        }
        $req = $peer->outstanding[$key];
        unset($peer->outstanding[$key]);
        $this->state->removePending($index, $req['block']);
        if ($begin !== $req['begin'] || strlen($block) !== $req['length']) {
            $this->closePeer($peer, 'piece block does not match request');
            return;
        }

        $peer->downloaded += strlen($block);
        $peer->lastBlockAt = microtime(true);
        $this->downloaded += strlen($block);

        $result = $this->state->receiveBlock($index, $req['block'], $begin, $block);
        if ($result['status'] === 'completed') {
            $data = $result['data'];
            // Hash passed. Persist first, then mark as ours and tell everyone.
            $this->storage->writePiece($index, $data);
            $this->state->markHave($index);
            if ($this->verbose) {
                $this->log(sprintf(
                    'Piece %d/%d complete (%s)',
                    $this->state->verifiedCount,
                    $this->torrent->pieceCount,
                    $this->formatBytes(strlen($data))
                ));
            }
            $haveMsg = Peer::msgHave($index);
            foreach ($this->peers as $other) {
                if ($other->state === Peer::STATE_CONNECTED) {
                    $this->queue($other, $haveMsg);
                }
            }
            $this->updateAllInterests();
        } elseif ($result['status'] === 'failed') {
            $this->log("Piece {$index} failed hash verification; discarded and will be re-downloaded");
        }

        if ($peer->state !== Peer::STATE_CLOSED) {
            $this->fillPipeline($peer);
        }
    }

    private function fillPipeline(Peer $peer): void
    {
        if ($peer->state !== Peer::STATE_CONNECTED || $peer->peerChoking || !$peer->amInterested) {
            return;
        }
        if ($this->state->isComplete()) {
            return;
        }
        $now = microtime(true);
        while (count($peer->outstanding) < $this->pipeline) {
            $req = $this->state->pickBlock($peer->bitfield, $peer->outstanding, $this->endgameThreshold);
            if ($req === null) {
                break;
            }
            $key = $req['index'] . ':' . $req['block'];
            $peer->outstanding[$key] = $req;
            $peer->lastRequestAt = $now;
            $this->queue($peer, Peer::msgRequest($req['index'], $req['begin'], $req['length']));
        }
    }

    private function fillAllPipelines(): void
    {
        foreach ($this->peers as $peer) {
            if ($peer->state === Peer::STATE_CONNECTED
                && !$peer->peerChoking
                && $peer->amInterested
                && count($peer->outstanding) < $this->pipeline
            ) {
                $this->fillPipeline($peer);
            }
        }
    }

    // ---------------------------------------------------------------- uploads

    private function updateUnchoke(): void
    {
        $now = microtime(true);
        $keep = [];
        $rest = [];
        foreach ($this->peers as $pid => $peer) {
            if ($peer->state !== Peer::STATE_CONNECTED || !$peer->peerInterested) {
                continue;
            }
            if (!$peer->amChoking) {
                $keep[] = $pid;
            } else {
                $rest[] = $pid;
            }
        }
        usort($keep, fn (int $a, int $b): int => $this->peers[$a]->lastUnchokeAt <=> $this->peers[$b]->lastUnchokeAt);
        $selected = array_slice(array_merge($keep, $rest), 0, $this->maxUploads);
        $selectedSet = array_flip($selected);

        foreach ($this->peers as $pid => $peer) {
            if ($peer->state !== Peer::STATE_CONNECTED) {
                continue;
            }
            if (isset($selectedSet[$pid])) {
                if ($peer->amChoking) {
                    $peer->amChoking = false;
                    $peer->lastUnchokeAt = $now;
                    $this->queue($peer, Peer::msgSimple(1)); // unchoke
                }
            } elseif (!$peer->amChoking) {
                $peer->amChoking = true;
                $this->queue($peer, Peer::msgSimple(0)); // choke
            }
        }
        $this->flushAll();
    }

    private function rotateUnchoke(): void
    {
        $waiting = 0;
        /** @var Peer|null $victim */
        $victim = null;
        foreach ($this->peers as $peer) {
            if ($peer->state !== Peer::STATE_CONNECTED || !$peer->peerInterested) {
                continue;
            }
            if ($peer->amChoking) {
                $waiting++;
            } elseif ($victim === null || $peer->lastUnchokeAt < $victim->lastUnchokeAt) {
                $victim = $peer;
            }
        }
        if ($waiting === 0 || $victim === null) {
            return;
        }
        $victim->amChoking = true;
        $this->queue($victim, Peer::msgSimple(0));
        $this->updateUnchoke();
    }

    // ------------------------------------------------------------ housekeeping

    private function housekeeping(float $now): void
    {
        foreach ($this->peers as $peer) {
            if ($peer->state === Peer::STATE_CLOSED) {
                continue;
            }
            if ($peer->state === Peer::STATE_CONNECTING) {
                if ($now - $peer->createdAt > 15.0) {
                    $this->closePeer($peer, 'connect timeout');
                }
                continue;
            }
            if ($peer->state === Peer::STATE_HANDSHAKE) {
                if ($now - max($peer->createdAt, $peer->connectedAt) > 15.0) {
                    $this->closePeer($peer, 'handshake timeout');
                }
                continue;
            }
            // Connected:
            if ($now - $peer->lastRecvAt > 300.0) {
                $this->closePeer($peer, 'receive timeout');
                continue;
            }
            if ($peer->outstanding !== []) {
                $lastActivity = max($peer->lastBlockAt, $peer->lastRequestAt);
                if ($now - $lastActivity > 45.0) {
                    $this->closePeer($peer, 'request timeout (peer is not delivering blocks)');
                    continue;
                }
            }
            if ($peer->lastSendAt > 0.0 && $now - $peer->lastSendAt >= 100.0) {
                $this->queue($peer, Peer::msgKeepAlive());
                $this->flush($peer);
            }
        }

        if ($now - $this->lastUnchokeRotateAt >= 10.0) {
            $this->lastUnchokeRotateAt = $now;
            $this->rotateUnchoke();
        }

        $elapsed = $now - $this->lastSpeedAt;
        if ($elapsed >= 1.0) {
            $this->dlSpeed = ($this->downloaded - $this->lastSpeedDownloaded) / $elapsed;
            $this->ulSpeed = ($this->uploaded - $this->lastSpeedUploaded) / $elapsed;
            $this->lastSpeedAt = $now;
            $this->lastSpeedDownloaded = $this->downloaded;
            $this->lastSpeedUploaded = $this->uploaded;
        }
    }

    private function onComplete(): void
    {
        if ($this->complete) {
            return;
        }
        $this->complete = true;
        $this->storage->materializeEmptyFiles();
        $elapsed = max(0.001, microtime(true) - $this->startTime);
        if (!$this->quiet && $this->lastLineLen > 0) {
            echo "\n";
            $this->lastLineLen = 0;
        }
        $this->log(sprintf(
            'Download complete: %s in %s (avg %s/s), uploaded %s. Ratio: %s',
            $this->formatBytes($this->torrent->totalLength),
            $this->formatDuration($elapsed),
            $this->formatBytes($this->torrent->totalLength / $elapsed),
            $this->formatBytes($this->uploaded),
            $this->uploaded > 0 ? number_format($this->downloaded / $this->uploaded, 2) : 'inf'
        ));
        foreach ($this->peers as $peer) {
            if ($peer->state === Peer::STATE_CONNECTED) {
                $this->updateInterest($peer);
                $this->fillPipeline($peer);
            }
        }
        $this->flushAll();
        if (!$this->completedAnnounced && $this->trackers !== []) {
            $this->completedAnnounced = true;
            $this->announceAll('completed');
        }
        if ($this->seed) {
            $this->log('Seeding: press Ctrl+C to stop.');
        }
    }

    private function shutdown(): void
    {
        if ($this->shutdownDone) {
            return;
        }
        $this->shutdownDone = true;

        foreach ($this->peers as $peer) {
            if ($peer->state !== Peer::STATE_CLOSED) {
                $this->closePeer($peer, 'shutting down');
            }
        }
        $this->peers = [];

        if ($this->startedAnnounced && !$this->stoppedAnnounced && $this->trackers !== []) {
            $this->stoppedAnnounced = true;
            $this->announceAll('stopped');
        }
        if ($this->listenSocket !== null) {
            @fclose($this->listenSocket);
            $this->listenSocket = null;
        }
        if (isset($this->storage)) {
            $this->storage->close();
        }
        if (!$this->quiet && $this->lastLineLen > 0) {
            echo "\n";
            $this->lastLineLen = 0;
        }
    }

    // ------------------------------------------------------------------- output

    private function log(string $message): void
    {
        $line = '[' . date('H:i:s') . '] ' . $message;
        if ($this->lastLineLen > 0) {
            echo "\r" . str_repeat(' ', $this->lastLineLen) . "\r";
            $this->lastLineLen = 0;
        }
        echo $line . "\n";
        if (function_exists('flush')) {
            @flush();
        }
    }

    private function renderProgress(float $now): void
    {
        if ($this->quiet) {
            return;
        }
        if ($now - $this->lastProgressAt < 0.2) {
            return;
        }
        $this->lastProgressAt = $now;

        $total = max(1, $this->torrent->totalLength);
        $done = $this->state->verifiedBytes;
        $ratio = min(1.0, $done / $total);
        $width = 24;
        $filled = (int) floor($ratio * $width);
        $bar = str_repeat('#', $filled) . str_repeat('-', $width - $filled);

        $connected = 0;
        $halfOpen = 0;
        foreach ($this->peers as $peer) {
            if ($peer->state === Peer::STATE_CONNECTED) {
                $connected++;
            } elseif ($peer->state === Peer::STATE_CONNECTING || $peer->state === Peer::STATE_HANDSHAKE) {
                $halfOpen++;
            }
        }
        $remaining = max(0, $total - $done);
        if ($this->state->isComplete()) {
            $eta = 'done';
        } elseif ($this->dlSpeed > 0.5) {
            $eta = 'ETA ' . $this->formatDuration($remaining / $this->dlSpeed);
        } else {
            $eta = 'ETA --:--';
        }

        $line = sprintf(
            '[%s] %5.1f%% %s/%s  DL %s/s  UL %s/s  peers %d (+%d)  %s',
            $bar,
            100.0 * $ratio,
            $this->formatBytes($done),
            $this->formatBytes($total),
            $this->formatBytes($this->dlSpeed),
            $this->formatBytes($this->ulSpeed),
            $connected,
            $halfOpen,
            $eta
        );
        if (!$this->state->isComplete()) {
            $line .= sprintf('  pieces %d/%d', $this->state->verifiedCount, $this->torrent->pieceCount);
        }
        $pad = max(0, $this->lastLineLen - strlen($line));
        echo "\r" . $line . str_repeat(' ', $pad);
        $this->lastLineLen = strlen($line);
        if (function_exists('flush')) {
            @flush();
        }
    }

    private function formatBytes(float|int $bytes, int $precision = 1): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $i = 0;
        while ($value >= 1024.0 && $i < count($units) - 1) {
            $value /= 1024.0;
            $i++;
        }
        if ($i === 0) {
            return sprintf('%d %s', (int) round($value), $units[0]);
        }
        return sprintf('%.' . $precision . 'f %s', $value, $units[$i]);
    }

    private function formatDuration(float $seconds): string
    {
        $seconds = (int) round(max(0.0, $seconds));
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return sprintf('%dm%02ds', intdiv($seconds, 60), $seconds % 60);
        }
        return sprintf('%dh%02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }

    private function formatPeerId(string $peerId): string
    {
        $printable = '';
        for ($i = 0; $i < strlen($peerId); $i++) {
            $c = $peerId[$i];
            $printable .= (ord($c) >= 32 && ord($c) < 127) ? $c : '.';
        }
        return $printable;
    }
}
