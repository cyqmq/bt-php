<?php
declare(strict_types=1);

namespace Bt;

use RuntimeException;

/**
 * Trackers: HTTP/HTTPS (BEP 3, compact peers BEP 23) and UDP (BEP 15).
 */
final class TrackerClient
{
    private const UDP_MAGIC = 0x41727101980;
    private const UDP_ATTEMPTS = 3;
    private const UDP_TIMEOUT = 2; // seconds per attempt
    private const HTTP_TIMEOUT = 10;

    /**
     * @param array{
     *   info_hash:string, peer_id:string, port:int, uploaded:int, downloaded:int,
     *   left:int, event?:string, numwant?:int
     * } $params
     * @return array{interval:int, peers:array<int, array{ip:string, port:int}>, seeders:?int, leechers:?int}
     */
    public function announce(string $url, array $params): array
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === 'http' || $scheme === 'https') {
            return $this->announceHttp($url, $params);
        }
        if ($scheme === 'udp') {
            return $this->announceUdp($url, $params);
        }
        throw new RuntimeException("Unsupported tracker scheme: {$scheme}");
    }

    /**
     * @param array{info_hash:string, peer_id:string, port:int, uploaded:int, downloaded:int, left:int, event?:string, numwant?:int} $params
     * @return array{interval:int, peers:array<int, array{ip:string, port:int}>, seeders:?int, leechers:?int}
     */
    private function announceHttp(string $url, array $params): array
    {
        $query = [
            'info_hash' => $params['info_hash'],
            'peer_id' => $params['peer_id'],
            'port' => (string) $params['port'],
            'uploaded' => (string) $params['uploaded'],
            'downloaded' => (string) $params['downloaded'],
            'left' => (string) $params['left'],
            'compact' => '1',
            'numwant' => (string) ($params['numwant'] ?? 50),
        ];
        if (!empty($params['event'])) {
            $query['event'] = $params['event'];
        }
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $full = $url . (str_contains($url, '?') ? '&' : '?') . $qs;

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::HTTP_TIMEOUT,
                'ignore_errors' => true,
                'follow_location' => 1,
                'max_redirects' => 5,
                'header' => "User-Agent: PHP-BT/1.0\r\nConnection: close\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $body = @file_get_contents($full, false, $ctx);
        $headers = $http_response_header ?? [];
        $status = 0;
        if (isset($headers[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m)) {
            $status = (int) $m[1];
        }
        if ($body === false) {
            throw new RuntimeException('HTTP tracker request failed' . ($status ? " (HTTP {$status})" : ''));
        }
        if ($status !== 0 && $status !== 200) {
            throw new RuntimeException("HTTP tracker returned status {$status}");
        }
        try {
            $resp = Bencode::decode($body);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Tracker returned invalid bencode: ' . $e->getMessage());
        }
        if (!is_array($resp)) {
            throw new RuntimeException('Tracker response is not a dictionary');
        }
        if (isset($resp['failure reason'])) {
            $reason = is_string($resp['failure reason']) ? $resp['failure reason'] : 'unknown';
            throw new RuntimeException('Tracker error: ' . $reason);
        }

        $interval = isset($resp['interval']) && is_int($resp['interval']) && $resp['interval'] > 0
            ? $resp['interval']
            : 1800;
        $peers = [];

        $raw = $resp['peers'] ?? null;
        if (is_string($raw)) {
            // Compact IPv4: 6 bytes per peer
            $n = intdiv(strlen($raw), 6);
            for ($i = 0; $i < $n; $i++) {
                $chunk = substr($raw, $i * 6, 6);
                $ip = inet_ntop(substr($chunk, 0, 4));
                $port = unpack('n', substr($chunk, 4, 2))[1];
                if ($ip !== false && $port > 0) {
                    $peers[] = ['ip' => $ip, 'port' => $port];
                }
            }
        } elseif (is_array($raw)) {
            // Non-compact dictionary model
            foreach ($raw as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $ip = $p['ip'] ?? null;
                $port = $p['port'] ?? null;
                if (is_string($ip) && $ip !== '' && is_int($port) && $port > 0 && $port <= 65535) {
                    $peers[] = ['ip' => $ip, 'port' => $port];
                }
            }
        }

        $raw6 = $resp['peers6'] ?? null;
        if (is_string($raw6)) {
            // Compact IPv6: 18 bytes per peer
            $n = intdiv(strlen($raw6), 18);
            for ($i = 0; $i < $n; $i++) {
                $chunk = substr($raw6, $i * 18, 18);
                $ip = inet_ntop(substr($chunk, 0, 16));
                $port = unpack('n', substr($chunk, 16, 2))[1];
                if ($ip !== false && $port > 0) {
                    $peers[] = ['ip' => $ip, 'port' => $port];
                }
            }
        }

        return [
            'interval' => $interval,
            'peers' => $peers,
            'seeders' => isset($resp['complete']) && is_int($resp['complete']) ? $resp['complete'] : null,
            'leechers' => isset($resp['incomplete']) && is_int($resp['incomplete']) ? $resp['incomplete'] : null,
        ];
    }

    /**
     * @param array{info_hash:string, peer_id:string, port:int, uploaded:int, downloaded:int, left:int, event?:string, numwant?:int} $params
     * @return array{interval:int, peers:array<int, array{ip:string, port:int}>, seeders:?int, leechers:?int}
     */
    private function announceUdp(string $url, array $params): array
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            throw new RuntimeException("Invalid UDP tracker URL: {$url}");
        }
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? (int) $parts['port'] : 80;
        $remote = 'udp://' . (str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host) . ':' . $port;

        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($remote, $errno, $errstr, 3);
        if ($sock === false) {
            throw new RuntimeException("Cannot open UDP tracker socket: {$errstr}");
        }
        try {
            // 1. Connect request
            $tid = random_int(0, 0x7FFFFFFF);
            $packet = pack('J', self::UDP_MAGIC) . pack('N', 0) . pack('N', $tid);
            $resp = $this->udpExchange($sock, $packet, $tid, 0, 16);
            $connectionId = substr($resp, 8, 8);

            // 2. Announce request
            $tid = random_int(0, 0x7FFFFFFF);
            $event = match ($params['event'] ?? '') {
                'completed' => 1,
                'started' => 2,
                'stopped' => 3,
                default => 0,
            };
            $key = random_int(0, 0x7FFFFFFF);
            $packet = $connectionId
                . pack('N', 1)
                . pack('N', $tid)
                . $params['info_hash']
                . $params['peer_id']
                . pack('J', $params['downloaded'])
                . pack('J', $params['left'])
                . pack('J', $params['uploaded'])
                . pack('N', $event)
                . pack('N', 0)            // IP address: default (sender's IP)
                . pack('N', $key)
                . pack('N', -1)           // num_want: default
                . pack('n', $params['port']);
            $resp = $this->udpExchange($sock, $packet, $tid, 1, 20);
            $h = unpack('Ninterval/Nleechers/Nseeders', substr($resp, 8, 12));

            $peers = [];
            $raw = substr($resp, 20);
            $n = intdiv(strlen($raw), 6);
            for ($i = 0; $i < $n; $i++) {
                $chunk = substr($raw, $i * 6, 6);
                $ip = inet_ntop(substr($chunk, 0, 4));
                $p = unpack('n', substr($chunk, 4, 2))[1];
                if ($ip !== false && $p > 0) {
                    $peers[] = ['ip' => $ip, 'port' => $p];
                }
            }
            return [
                'interval' => $h['interval'] > 0 ? $h['interval'] : 1800,
                'peers' => $peers,
                'seeders' => $h['seeders'],
                'leechers' => $h['leechers'],
            ];
        } finally {
            @fclose($sock);
        }
    }

    /**
     * Sends a UDP tracker packet and waits for a response with matching transaction id.
     *
     * @param resource $sock
     */
    private function udpExchange($sock, string $packet, int $tid, int $expectedAction, int $minLength): string
    {
        for ($attempt = 0; $attempt < self::UDP_ATTEMPTS; $attempt++) {
            if (@fwrite($sock, $packet) === false) {
                throw new RuntimeException('UDP tracker send failed');
            }
            $read = [$sock];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, self::UDP_TIMEOUT);
            if ($ready === false) {
                throw new RuntimeException('UDP tracker select failed');
            }
            if ($ready === 0) {
                continue;
            }
            $resp = @stream_socket_recvfrom($sock, 4096);
            if ($resp === false || strlen($resp) < 8) {
                continue;
            }
            $u = unpack('Naction/Ntid', substr($resp, 0, 8));
            if ($u['tid'] !== $tid) {
                continue; // unrelated or stale datagram
            }
            if ($u['action'] === 3) {
                $msg = substr($resp, 8);
                throw new RuntimeException('UDP tracker error: ' . ($msg !== '' ? $msg : 'unknown'));
            }
            if ($u['action'] !== $expectedAction) {
                continue;
            }
            if (strlen($resp) < $minLength) {
                continue;
            }
            return $resp;
        }
        throw new RuntimeException('UDP tracker request timed out');
    }
}
