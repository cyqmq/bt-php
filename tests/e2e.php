<?php
declare(strict_types=1);

/**
 * End-to-end test over loopback TCP/UDP:
 *   - builds a multi-file payload and a .torrent
 *   - runs the mock HTTP tracker, a seeding client and a downloading client as separate processes
 *   - verifies tracker download, direct --peer download, resume from partial data, and UDP tracker download
 *
 * Run: php tests/e2e.php
 */

require __DIR__ . '/../src/autoload.php';

use Bt\Torrent;

$php = PHP_BINARY;
$bt = realpath(__DIR__ . '/../bin/bt.php');
$mockTracker = __DIR__ . '/mock_tracker.php';
$mockUdpTracker = __DIR__ . '/mock_udp_tracker.php';
$root = rtrim(sys_get_temp_dir(), "/\\") . '/bt-php-e2e-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($root, 0777, true) && !is_dir($root)) {
    fwrite(STDERR, "Cannot create temp dir {$root}\n");
    exit(1);
}

$GLOBALS['e2e_background'] = [];
$GLOBALS['e2e_logs'] = [];
$GLOBALS['e2e_failed'] = false;
$stepStart = microtime(true);

register_shutdown_function(static function () use ($root): void {
    foreach (array_keys($GLOBALS['e2e_background']) as $name) {
        e2e_bg_stop($name);
    }
    if ($GLOBALS['e2e_failed']) {
        foreach ($GLOBALS['e2e_logs'] as $name => $file) {
            if (is_file($file)) {
                $text = (string) @file_get_contents($file);
                if (trim($text) === '') {
                    continue;
                }
                echo "----- {$name} (last 2500 bytes) -----\n";
                echo substr($text, -2500) . "\n";
            }
        }
    }
    e2e_rrmdir($root);
});

// ---------------------------------------------------------------- helpers

function e2e_rrmdir(string $path): void
{
    if (is_link($path) || is_file($path)) {
        for ($i = 0; $i < 20; $i++) {
            if (@unlink($path)) {
                return;
            }
            usleep(50000);
        }
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        e2e_rrmdir($path . '/' . $entry);
    }
    for ($i = 0; $i < 20; $i++) {
        if (@rmdir($path)) {
            return;
        }
        usleep(50000);
    }
}

function put_file(string $path, string $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create dir: {$dir}");
    }
    if (file_put_contents($path, $data) === false) {
        throw new RuntimeException("Cannot write: {$path}");
    }
}

function pseudo_data(int $length, int $seed = 1): string
{
    $out = '';
    $i = 0;
    while (strlen($out) < $length) {
        $out .= hash('sha256', $seed . ':' . $i, true);
        $i++;
    }
    return substr($out, 0, $length);
}

function e2e_assert(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function e2e_ok(string $message, float &$stepStart): void
{
    printf("[ok] %-62s (%.2fs)\n", $message, microtime(true) - $stepStart);
    $stepStart = microtime(true);
    if (function_exists('flush')) {
        flush();
    }
}

function e2e_free_tcp_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("Cannot allocate a free TCP port: {$errstr}");
    }
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function e2e_free_udp_port(): int
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $sock = @stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
        if ($sock !== false) {
            $name = (string) stream_socket_get_name($sock, false);
            fclose($sock);
            $port = (int) substr($name, strrpos($name, ':') + 1);
            if ($port > 0) {
                return $port;
            }
        }
        // Fallback: pick a random high port (checked for bindability by the caller).
        $port = random_int(20000, 60000);
        $probe = @stream_socket_server("udp://127.0.0.1:{$port}", $errno, $errstr, STREAM_SERVER_BIND);
        if ($probe !== false) {
            fclose($probe);
            return $port;
        }
    }
    throw new RuntimeException('Cannot allocate a free UDP port');
}

/** Starts a background process writing stdout/stderr to log files. */
function e2e_bg_start(string $name, array $cmd): void
{
    global $root;
    $dir = $root . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $out = $dir . '/' . $name . '.out.log';
    $err = $dir . '/' . $name . '.err.log';
    $desc = [0 => ['pipe', 'r'], 1 => ['file', $out, 'a'], 2 => ['file', $err, 'a']];
    $proc = proc_open($cmd, $desc, $pipes, null, null);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open failed for ' . $name . ': ' . implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $GLOBALS['e2e_background'][$name] = ['proc' => $proc, 'out' => $out, 'err' => $err, 'stopped' => false];
    $GLOBALS['e2e_logs'][$name . '.out'] = $out;
    $GLOBALS['e2e_logs'][$name . '.err'] = $err;
}

function e2e_bg_stop(string $name): void
{
    if (!isset($GLOBALS['e2e_background'][$name])) {
        return;
    }
    $bg = &$GLOBALS['e2e_background'][$name];
    if ($bg['stopped']) {
        return;
    }
    $bg['stopped'] = true;
    $proc = $bg['proc'];
    if (is_resource($proc)) {
        $status = @proc_get_status($proc);
        if ($status && $status['running']) {
            @proc_terminate($proc);
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $status = @proc_get_status($proc);
                if (!$status || !$status['running']) {
                    break;
                }
                usleep(50000);
            }
            $status = @proc_get_status($proc);
            if ($status && $status['running']) {
                @proc_terminate($proc);
            }
        }
        @proc_close($proc);
    }
}

function e2e_bg_alive(string $name): bool
{
    if (!isset($GLOBALS['e2e_background'][$name])) {
        return false;
    }
    $bg = $GLOBALS['e2e_background'][$name];
    if ($bg['stopped']) {
        return false;
    }
    $status = @proc_get_status($bg['proc']);
    return $status && $status['running'];
}

function e2e_log_text(string $name): string
{
    $bg = $GLOBALS['e2e_background'][$name] ?? null;
    if ($bg === null) {
        return '';
    }
    return (string) @file_get_contents($bg['out']) . (string) @file_get_contents($bg['err']);
}

function e2e_wait(callable $cond, float $timeout, string $what): void
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        if ($cond()) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException("Timed out waiting for {$what}");
}

/**
 * Runs a command to completion, capturing stdout/stderr via temporary files.
 * (No pipes + stream_select: that combination is unreliable on Windows.)
 */
function e2e_run(array $cmd, float $timeout, ?string &$out = null, ?string &$err = null): int
{
    global $root;
    static $seq = 0;
    $seq++;
    $dir = $root . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $base = $dir . '/run-' . getmypid() . '-' . $seq;
    $outFile = $base . '.out';
    $errFile = $base . '.err';
    $desc = [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'a'], 2 => ['file', $errFile, 'a']];
    $proc = proc_open($cmd, $desc, $pipes, null, null);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open failed: ' . implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $exit = null;
    $deadline = microtime(true) + $timeout;
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            @proc_terminate($proc);
            for ($i = 0; $i < 40; $i++) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
            @proc_close($proc);
            $out = (string) @file_get_contents($outFile);
            $err = (string) @file_get_contents($errFile);
            @unlink($outFile);
            @unlink($errFile);
            throw new RuntimeException(
                "Command timed out after {$timeout}s: " . implode(' ', $cmd)
                . "\n--- stdout ---\n" . substr($out, -2000)
                . "\n--- stderr ---\n" . substr($err, -2000)
            );
        }
        usleep(50000);
    }
    $closeCode = @proc_close($proc);
    $out = (string) @file_get_contents($outFile);
    $err = (string) @file_get_contents($errFile);
    @unlink($outFile);
    @unlink($errFile);
    return ($exit !== null && $exit !== -1) ? $exit : $closeCode;
}

/** @return array<string, string> relative path => sha256 */
function e2e_tree(string $dir): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    /** @var SplFileInfo $file */
    foreach ($it as $file) {
        if ($file->isFile()) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $files[$rel] = hash_file('sha256', $file->getPathname());
        }
    }
    ksort($files);
    return $files;
}

function e2e_assert_same_tree(string $srcDir, string $dstDir): void
{
    e2e_assert(is_dir($dstDir), "destination directory missing: {$dstDir}");
    $a = e2e_tree($srcDir);
    $b = e2e_tree($dstDir);
    if ($a !== $b) {
        throw new RuntimeException(
            "File trees differ.\nExpected: " . json_encode($a, JSON_PRETTY_PRINT)
            . "\nActual: " . json_encode($b, JSON_PRETTY_PRINT)
        );
    }
}

// ---------------------------------------------------------------- scenario

try {
    // 1. Payload
    $payload = $root . '/payload';
    put_file($payload . '/alpha.bin', pseudo_data(2000000, 101));
    put_file($payload . '/nested/beta.bin', pseudo_data(600000, 202));
    put_file($payload . '/nested/deep/gamma.txt', "bt-php end-to-end test\n" . pseudo_data(1234, 303));
    put_file($payload . '/empty.bin', '');
    $totalSize = 2000000 + 600000 + strlen("bt-php end-to-end test\n") + 1234;
    e2e_ok('created multi-file payload (' . number_format($totalSize) . ' bytes, 4 files)', $stepStart);

    // 2. HTTP tracker + torrent
    $httpPort = e2e_free_tcp_port();
    $httpTorrent = $root . '/http.torrent';
    $code = e2e_run(
        [$php, $bt, 'create', $payload, '-o', $httpTorrent, '-t', "http://127.0.0.1:{$httpPort}/announce", '--piece-length', '32768'],
        60,
        $out,
        $err
    );
    e2e_assert($code === 0, "create failed (exit {$code})\n{$out}\n{$err}");
    $torrent = Torrent::fromFile($httpTorrent);
    e2e_assert($torrent->pieceCount === 80, "expected 80 pieces, got {$torrent->pieceCount}");
    e2e_assert(count($torrent->files) === 4, 'expected 4 files in torrent');
    e2e_assert($torrent->totalLength === $totalSize, 'torrent total length mismatch');

    $code = e2e_run([$php, $bt, 'info', $httpTorrent], 30, $out, $err);
    e2e_assert($code === 0 && str_contains($out, $torrent->infoHashHex) && str_contains($out, 'Pieces:       80'), "info command failed:\n{$out}\n{$err}");

    e2e_bg_start('http-tracker', [$php, $mockTracker, (string) $httpPort, '3']);
    e2e_wait(
        fn (): bool => str_contains(e2e_log_text('http-tracker'), 'LISTENING'),
        10,
        'HTTP tracker to start'
    );
    e2e_ok('created torrent, info command works, HTTP tracker listening', $stepStart);

    // 3. Seeder #1
    $seedPort = e2e_free_tcp_port();
    e2e_bg_start('seeder-http', [$php, $bt, 'seed', $httpTorrent, '-d', $root, '-p', (string) $seedPort, '--verbose']);
    e2e_wait(
        function () use ($seedPort): bool {
            $seedLog = e2e_log_text('seeder-http');
            $trackerLog = e2e_log_text('http-tracker');
            return str_contains($seedLog, 'Seeding') && str_contains($trackerLog, "port={$seedPort}");
        },
        15,
        'seeder to verify data and announce to the tracker'
    );
    e2e_assert(e2e_bg_alive('seeder-http'), 'seeder exited unexpectedly: ' . e2e_log_text('seeder-http'));
    e2e_ok('seeder verified existing data and announced (event=started)', $stepStart);

    // 4. Download via HTTP tracker
    $dlPort = e2e_free_tcp_port();
    $dlDir = $root . '/download-http';
    $code = e2e_run(
        [$php, $bt, 'download', $httpTorrent, '-d', $dlDir, '-p', (string) $dlPort, '--quiet'],
        90,
        $out,
        $err
    );
    e2e_assert($code === 0, "HTTP download failed (exit {$code})\n--- stdout ---\n{$out}\n--- stderr ---\n{$err}");
    e2e_assert(str_contains($out, 'Download complete'), "completion message missing:\n{$out}");
    e2e_assert(str_contains($out, 'Tracker http://127.0.0.1:'), "tracker announce log missing:\n{$out}");
    e2e_assert_same_tree($payload, $dlDir . '/payload');
    e2e_assert(
        str_contains(e2e_log_text('http-tracker'), 'event=completed'),
        "tracker did not receive event=completed:\n" . e2e_log_text('http-tracker')
    );
    e2e_ok('downloaded 80 pieces via HTTP tracker; files byte-identical', $stepStart);

    // 4b. "download --seed": keeps serving after completion, so a second client can fetch from it
    $dlDirSeed = $root . '/download-seedmode';
    $seedModePort = e2e_free_tcp_port();
    e2e_bg_start('download-seed', [
        $php, $bt, 'download', $httpTorrent, '-d', $dlDirSeed,
        '-p', (string) $seedModePort, '--seed', '--no-tracker', '--peer', "127.0.0.1:{$seedPort}", '--quiet',
    ]);
    e2e_wait(
        fn (): bool => str_contains(e2e_log_text('download-seed'), 'Seeding: press Ctrl+C to stop.'),
        30,
        'download --seed to finish downloading and enter seeding mode'
    );
    e2e_assert(e2e_bg_alive('download-seed'), 'download --seed exited: ' . e2e_log_text('download-seed'));
    e2e_assert_same_tree($payload, $dlDirSeed . '/payload');

    $dlDirFromSeedMode = $root . '/download-from-seedmode';
    $code = e2e_run(
        [
            $php, $bt, 'download', $httpTorrent, '-d', $dlDirFromSeedMode,
            '--port', '0', '--no-tracker', '--peer', "127.0.0.1:{$seedModePort}", '--quiet',
        ],
        90,
        $out,
        $err
    );
    e2e_assert($code === 0, "download from --seed client failed (exit {$code})\n--- stdout ---\n{$out}\n--- stderr ---\n{$err}");
    e2e_assert(str_contains($out, 'Download complete'), "completion message missing:\n{$out}");
    e2e_assert_same_tree($payload, $dlDirFromSeedMode . '/payload');
    e2e_bg_stop('download-seed');
    e2e_ok('download --seed kept serving; second client completed from it', $stepStart);

    // 5. Download via direct peer (no tracker at all); --port 0 lets the OS pick the listen port
    $dlDirDirect = $root . '/download-direct';
    $code = e2e_run(
        [
            $php, $bt, 'download', $httpTorrent, '-d', $dlDirDirect,
            '--port', '0', '--no-tracker', '--peer', "127.0.0.1:{$seedPort}", '--quiet',
        ],
        90,
        $out,
        $err
    );
    e2e_assert($code === 0, "direct download failed (exit {$code})\n--- stdout ---\n{$out}\n--- stderr ---\n{$err}");
    e2e_assert(str_contains($out, 'Download complete'), "completion message missing:\n{$out}");
    e2e_assert(!str_contains($out, 'Tracker http'), "--no-tracker still contacted the tracker:\n{$out}");
    e2e_assert(preg_match('/Listening on port (\d+)/', $out, $pm) === 1 && (int) $pm[1] > 0, "port 0 was not resolved to a real port:\n{$out}");
    e2e_assert_same_tree($payload, $dlDirDirect . '/payload');
    e2e_ok('downloaded via --no-tracker --peer --port 0; files byte-identical', $stepStart);

    // 6. Resume from partially present data
    $dlDirResume = $root . '/download-resume';
    $alpha = (string) file_get_contents($payload . '/alpha.bin');
    put_file(
        $dlDirResume . '/payload/alpha.bin',
        substr($alpha, 0, 1000000) . str_repeat("\0", 1000000)
    );
    $code = e2e_run(
        [
            $php, $bt, 'download', $httpTorrent, '-d', $dlDirResume,
            '-p', (string) e2e_free_tcp_port(), '--no-tracker', '--peer', "127.0.0.1:{$seedPort}", '--quiet',
        ],
        90,
        $out,
        $err
    );
    e2e_assert($code === 0, "resume download failed (exit {$code})\n--- stdout ---\n{$out}\n--- stderr ---\n{$err}");
    e2e_assert(
        preg_match('/Existing data: (\d+)\/80 pieces verified/', $out, $m) === 1,
        "resume verification line missing:\n{$out}"
    );
    $verified = (int) $m[1];
    e2e_assert($verified > 20 && $verified < 80, "unexpected number of pre-verified pieces: {$verified}");
    e2e_assert_same_tree($payload, $dlDirResume . '/payload');
    e2e_ok("resumed from partial data ({$verified}/80 valid pieces reused)", $stepStart);

    // 7. Stop seeder #1, then run the UDP tracker scenario
    e2e_bg_stop('seeder-http');
    $udpPort = e2e_free_udp_port();
    $udpTorrent = $root . '/udp.torrent';
    $code = e2e_run(
        [$php, $bt, 'create', $payload, '-o', $udpTorrent, '-t', "udp://127.0.0.1:{$udpPort}/announce", '--piece-length', '32768'],
        60,
        $out,
        $err
    );
    e2e_assert($code === 0, "create (UDP) failed (exit {$code})\n{$out}\n{$err}");
    e2e_bg_start('udp-tracker', [$php, $mockUdpTracker, (string) $udpPort, '3']);
    e2e_wait(
        fn (): bool => str_contains(e2e_log_text('udp-tracker'), 'LISTENING'),
        10,
        'UDP tracker to start'
    );

    $seedPort2 = e2e_free_tcp_port();
    e2e_bg_start('seeder-udp', [$php, $bt, 'seed', $udpTorrent, '-d', $root, '-p', (string) $seedPort2, '--quiet']);
    e2e_wait(
        function () use ($seedPort2): bool {
            return str_contains(e2e_log_text('seeder-udp'), 'Seeding')
                && str_contains(e2e_log_text('udp-tracker'), "port={$seedPort2}");
        },
        15,
        'UDP seeder to verify data and announce'
    );
    e2e_assert(e2e_bg_alive('seeder-udp'), 'UDP seeder exited unexpectedly: ' . e2e_log_text('seeder-udp'));

    $dlDirUdp = $root . '/download-udp';
    $code = e2e_run(
        [$php, $bt, 'download', $udpTorrent, '-d', $dlDirUdp, '-p', (string) e2e_free_tcp_port(), '--quiet'],
        90,
        $out,
        $err
    );
    e2e_assert($code === 0, "UDP download failed (exit {$code})\n--- stdout ---\n{$out}\n--- stderr ---\n{$err}");
    e2e_assert(str_contains($out, 'Download complete'), "completion message missing:\n{$out}");
    e2e_assert_same_tree($payload, $dlDirUdp . '/payload');
    e2e_ok('downloaded via UDP tracker (BEP 15); files byte-identical', $stepStart);

    echo "\nE2E PASSED\n";
    exit(0);
} catch (Throwable $e) {
    $GLOBALS['e2e_failed'] = true;
    fwrite(STDERR, "\nE2E FAILED: " . $e->getMessage() . "\n");
    fwrite(STDERR, 'at ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
