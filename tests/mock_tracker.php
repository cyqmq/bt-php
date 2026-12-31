<?php
declare(strict_types=1);

/**
 * Minimal HTTP BitTorrent tracker used only by tests/e2e.php.
 *
 * Usage: php tests/mock_tracker.php <port> [interval=3]
 * Binds 127.0.0.1:<port>, keeps swarms in memory and returns compact IPv4 peers.
 */

require __DIR__ . '/../src/autoload.php';

use Bt\Bencode;

$port = (int) ($argv[1] ?? 0);
$interval = max(1, (int) ($argv[2] ?? 3));
if ($port <= 0) {
    fwrite(STDERR, "usage: mock_tracker.php <port> [interval]\n");
    exit(2);
}

$errno = 0;
$errstr = '';
$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if ($server === false) {
    fwrite(STDERR, "mock_tracker: bind failed: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);
echo "LISTENING {$port}\n";
flush();

/** @var array<string, array<string, array{port:int, left:int, lastSeen:int}>> $swarms */
$swarms = [];

function mock_parse_query(string $qs): array
{
    $out = [];
    foreach (explode('&', $qs) as $pair) {
        if ($pair === '') {
            continue;
        }
        $parts = explode('=', $pair, 2);
        $out[urldecode($parts[0])] = urldecode($parts[1] ?? '');
    }
    return $out;
}

function mock_respond($conn, array $data): void
{
    $body = Bencode::encode($data);
    $resp = "HTTP/1.0 200 OK\r\n"
        . "Content-Type: text/plain\r\n"
        . 'Content-Length: ' . strlen($body) . "\r\n"
        . "Connection: close\r\n\r\n"
        . $body;
    @fwrite($conn, $resp);
}

$lastCleanup = time();
while (true) {
    $read = [$server];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 0, 200000);
    if (time() - $lastCleanup >= 60) {
        $lastCleanup = time();
        foreach ($swarms as $ih => $peers) {
            foreach ($peers as $pid => $p) {
                if ($lastCleanup - $p['lastSeen'] > 600) {
                    unset($swarms[$ih][$pid]);
                }
            }
        }
    }
    if ($ready === false || $ready === 0) {
        continue;
    }
    $conn = @stream_socket_accept($server, 0);
    if ($conn === false) {
        continue;
    }
    stream_set_blocking($conn, true);
    stream_set_timeout($conn, 2);
    $request = '';
    $deadline = microtime(true) + 2.0;
    while (!str_contains($request, "\r\n\r\n") && strlen($request) < 65536 && microtime(true) < $deadline) {
        $chunk = fread($conn, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
    }
    $line = strtok($request, "\r\n");
    if (!is_string($line) || !preg_match('#^GET\s+(\S+)\s+HTTP/#', $line, $m)) {
        @fwrite($conn, "HTTP/1.0 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($conn);
        continue;
    }
    $target = $m[1];
    $qpos = strpos($target, '?');
    $q = mock_parse_query($qpos === false ? '' : substr($target, $qpos + 1));
    $infoHash = $q['info_hash'] ?? '';
    $peerId = $q['peer_id'] ?? '';
    $peerPort = (int) ($q['port'] ?? 0);
    if (strlen($infoHash) !== 20 || strlen($peerId) !== 20 || $peerPort <= 0) {
        mock_respond($conn, ['failure reason' => 'bad request']);
        fclose($conn);
        echo "[tracker] bad request\n";
        flush();
        continue;
    }
    $ihHex = bin2hex($infoHash);
    $pidHex = bin2hex($peerId);
    $event = $q['event'] ?? '';
    $swarms[$ihHex] ??= [];
    if ($event === 'stopped') {
        unset($swarms[$ihHex][$pidHex]);
    } else {
        $swarms[$ihHex][$pidHex] = [
            'port' => $peerPort,
            'left' => (int) ($q['left'] ?? -1),
            'lastSeen' => time(),
        ];
    }
    echo sprintf(
        "[tracker] event=%-9s swarm=%s port=%d left=%s peers_now=%d\n",
        $event === '' ? 'regular' : $event,
        substr($ihHex, 0, 8),
        $peerPort,
        $q['left'] ?? '?',
        count($swarms[$ihHex])
    );
    flush();

    $compact = '';
    $now = time();
    foreach ($swarms[$ihHex] as $pidKey => $p) {
        if ($pidKey === $pidHex || $now - $p['lastSeen'] > 120 || $p['port'] <= 0) {
            continue;
        }
        $compact .= "\x7F\x00\x00\x01" . pack('n', $p['port']);
    }
    mock_respond($conn, ['interval' => $interval, 'peers' => $compact]);
    fclose($conn);
}
