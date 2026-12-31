<?php
declare(strict_types=1);

/**
 * Minimal UDP BitTorrent tracker (BEP 15) used only by tests/e2e.php.
 *
 * Usage: php tests/mock_udp_tracker.php <port> [interval=3]
 * Binds 127.0.0.1:<port> (UDP), accepts connect + announce packets, returns compact IPv4 peers.
 */

$port = (int) ($argv[1] ?? 0);
$interval = max(1, (int) ($argv[2] ?? 3));
if ($port <= 0) {
    fwrite(STDERR, "usage: mock_udp_tracker.php <port> [interval]\n");
    exit(2);
}

$errno = 0;
$errstr = '';
$sock = @stream_socket_server("udp://127.0.0.1:{$port}", $errno, $errstr, STREAM_SERVER_BIND);
if ($sock === false) {
    fwrite(STDERR, "mock_udp_tracker: bind failed: {$errstr}\n");
    exit(1);
}
stream_set_blocking($sock, false);
echo "LISTENING {$port}\n";
flush();

$connectionId = random_bytes(8);
/** @var array<string, array<string, array{port:int, seen:int}>> $swarms */
$swarms = [];

while (true) {
    $read = [$sock];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 200000);
    if ($ready === false || $ready === 0) {
        continue;
    }
    $peer = '';
    $pkt = @stream_socket_recvfrom($sock, 4096, 0, $peer);
    if ($pkt === false || strlen($pkt) < 16 || !is_string($peer) || $peer === '') {
        continue;
    }
    $action = unpack('N', substr($pkt, 8, 4))[1];
    $tid = substr($pkt, 12, 4);

    if ($action === 0) {
        // Connect
        $resp = pack('N', 0) . $tid . $connectionId;
        @stream_socket_sendto($sock, $resp, 0, $peer);
        echo "[udp-tracker] connect\n";
        flush();
        continue;
    }

    if ($action === 1) {
        // Announce
        if (strlen($pkt) < 98) {
            continue;
        }
        $connId = substr($pkt, 0, 8);
        if ($connId !== $connectionId) {
            @stream_socket_sendto($sock, pack('N', 3) . $tid . 'bad connection id', 0, $peer);
            continue;
        }
        $infoHash = substr($pkt, 16, 20);
        $peerId = substr($pkt, 36, 20);
        $event = unpack('N', substr($pkt, 80, 4))[1];
        $peerPort = unpack('n', substr($pkt, 96, 2))[1];
        $ihHex = bin2hex($infoHash);
        $pidHex = bin2hex($peerId);
        $swarms[$ihHex] ??= [];
        if ($event === 3) {
            unset($swarms[$ihHex][$pidHex]);
        } else {
            $swarms[$ihHex][$pidHex] = ['port' => $peerPort, 'seen' => time()];
        }
        echo sprintf(
            "[udp-tracker] event=%d swarm=%s port=%d peers_now=%d\n",
            $event,
            substr($ihHex, 0, 8),
            $peerPort,
            count($swarms[$ihHex])
        );
        flush();

        $compact = '';
        $now = time();
        foreach ($swarms[$ihHex] as $pidKey => $p) {
            if ($pidKey === $pidHex || $now - $p['seen'] > 120 || $p['port'] <= 0) {
                continue;
            }
            $compact .= "\x7F\x00\x00\x01" . pack('n', $p['port']);
        }
        $resp = pack('N', 1) . $tid
            . pack('N', $interval) . pack('N', 1) . pack('N', 1)
            . $compact;
        @stream_socket_sendto($sock, $resp, 0, $peer);
    }
}
