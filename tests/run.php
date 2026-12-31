<?php
declare(strict_types=1);

/**
 * Unit tests (no network): bencode, torrent parsing/building, storage, download state.
 *
 * Run: php tests/run.php
 */

require __DIR__ . '/../src/autoload.php';

use Bt\Bencode;
use Bt\DownloadState;
use Bt\Storage;
use Bt\Torrent;
use Bt\TorrentBuilder;

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = 0;

function test(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['t_pass']++;
        echo "PASS  {$name}\n";
    } catch (Throwable $e) {
        $GLOBALS['t_fail']++;
        echo "FAIL  {$name}\n      " . get_class($e) . ': ' . $e->getMessage() . "\n";
        echo '      at ' . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function check(bool $cond, string $msg = 'assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function same(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($msg !== '' ? $msg . ': ' : '')
            . 'expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true)
        );
    }
}

function throws(callable $fn, string $msg = 'expected an exception'): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        return;
    }
    throw new RuntimeException($msg);
}

function tempdir(string $tag): string
{
    $dir = rtrim(sys_get_temp_dir(), "/\\") . '/bt-php-' . $tag . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create temp dir: {$dir}");
    }
    return $dir;
}

function rrmdir(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        rrmdir($path . '/' . $entry);
    }
    @rmdir($path);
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

/** Deterministic pseudo-random bytes (binary safe). */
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

$tempRoots = [];
register_shutdown_function(static function () use (&$tempRoots): void {
    foreach ($tempRoots as $dir) {
        rrmdir($dir);
    }
});

/** Creates a reusable multi-file fixture directory + torrent. */
function make_fixture(): array
{
    global $tempRoots;
    $root = tempdir('fixture');
    $tempRoots[] = $root;
    $payload = $root . '/payload';
    $files = [
        'alpha.bin' => pseudo_data(200000, 11),
        'empty.txt' => '',
        'nested/beta.bin' => pseudo_data(60000, 22),
        'nested/deep/gamma.txt' => "hello bt-php\n" . pseudo_data(1234, 33),
    ];
    foreach ($files as $rel => $data) {
        put_file($payload . '/' . $rel, $data);
    }
    $raw = TorrentBuilder::create(
        $payload,
        [
            'http://tracker1.example/announce',
            'udp://tracker2.example:6969/announce',
            'http://tracker1.example/announce',
        ],
        32768,
        true,
        'unit test torrent'
    );
    $torrent = Torrent::fromData($raw);
    return ['root' => $root, 'payload' => $payload, 'files' => $files, 'raw' => $raw, 'torrent' => $torrent];
}

function concat_files(array $files, string $base): string
{
    $all = '';
    foreach ($files as $rel => $_) {
        $all .= file_get_contents($base . '/' . $rel);
    }
    return $all;
}

// ===========================================================================
// 1. Bencode
// ===========================================================================

test('bencode: encode primitives', function (): void {
    same('i0e', Bencode::encode(0));
    same('i42e', Bencode::encode(42));
    same('i-7e', Bencode::encode(-7));
    same('4:spam', Bencode::encode('spam'));
    same('0:', Bencode::encode(''));
    same('l4:spami3ee', Bencode::encode(['spam', 3]));
    same('le', Bencode::encode([]));
    same('de', Bencode::encode(new stdClass()));
});

test('bencode: dictionary keys are sorted', function (): void {
    same('d3:bar4:spam3:fooi42ee', Bencode::encode(['foo' => 42, 'bar' => 'spam']));
    same('d1:ai1e1:bi2ee', Bencode::encode(['b' => 2, 'a' => 1]));
});

test('bencode: decode values', function (): void {
    same('spam', Bencode::decode('4:spam'));
    same('', Bencode::decode('0:'));
    same(-42, Bencode::decode('i-42e'));
    same(0, Bencode::decode('i0e'));
    same(['spam', 3], Bencode::decode('l4:spami3ee'));
    same([], Bencode::decode('le'));
    same([], Bencode::decode('de'));
    same(['bar' => 'spam', 'foo' => 42], Bencode::decode('d3:bar4:spam3:fooi42ee'));
    same(['a' => [1, 'two', ['x' => 'y']], 'b' => ['list' => [], 'n' => -5]], Bencode::decode('d1:ali1e3:twod1:x1:yee1:bd4:listle1:ni-5eee'));
});

test('bencode: binary strings round trip', function (): void {
    $bin = random_bytes(64);
    $value = ['bin' => $bin, 'list' => [$bin, 1234567890123]];
    same($value, Bencode::decode(Bencode::encode($value)));
});

test('bencode: invalid input is rejected', function (): void {
    foreach (['i-0e', 'i03e', 'i1', '3:ab', 'l', 'd', 'x', 'i99999999999999999999e', '4:spamX', 'd1:ai1e', 'i1.5e'] as $bad) {
        throws(fn () => Bencode::decode($bad), "expected rejection of: {$bad}");
    }
});

test('bencode: rawDictValue extracts exact raw bytes', function (): void {
    $data = 'd3:bar4:spam4:infod1:ai1ee3:fooi7ee';
    same('d1:ai1ee', Bencode::rawDictValue($data, 'info'));
    same(null, Bencode::rawDictValue($data, 'missing'));
    throws(fn () => Bencode::rawDictValue('l3:fooe', 'info'));
});

// ===========================================================================
// 2. Torrent building & parsing
// ===========================================================================

$fixture = make_fixture();
$torrent = $fixture['torrent'];

test('torrent: parses multi-file metainfo', function () use ($fixture, $torrent): void {
    same('payload', $torrent->name);
    check($torrent->multiFile, 'multiFile');
    check($torrent->isPrivate, 'isPrivate');
    same('unit test torrent', $torrent->comment);
    same(32768, $torrent->pieceLength);
    same(200000 + 0 + 60000 + 1234 + strlen("hello bt-php\n"), $torrent->totalLength);
    same((int) ceil($torrent->totalLength / 32768), $torrent->pieceCount);
    same(4, count($torrent->files));
    same('payload/alpha.bin', $torrent->files[0]['path']);
    same(0, $torrent->files[0]['offset']);
    same(200000, $torrent->files[0]['length']);
    same('payload/empty.txt', $torrent->files[1]['path']);
    same(200000, $torrent->files[1]['offset']);
    same(0, $torrent->files[1]['length']);
    same('payload/nested/beta.bin', $torrent->files[2]['path']);
    same(200000, $torrent->files[2]['offset']);
    same(60000, $torrent->files[2]['length']);
    same('payload/nested/deep/gamma.txt', $torrent->files[3]['path']);
    same(260000, $torrent->files[3]['offset']);
    same(strlen("hello bt-php\n") + 1234, $torrent->files[3]['length']);
    same(20, strlen($torrent->infoHash));
    same(bin2hex($torrent->infoHash), $torrent->infoHashHex);
    same(40, strlen($torrent->infoHashHex));
});

test('torrent: trackers from announce + announce-list are merged and deduplicated', function () use ($torrent): void {
    same(
        ['http://tracker1.example/announce', 'udp://tracker2.example:6969/announce'],
        $torrent->trackers
    );
    same('http://tracker1.example/announce', $torrent->announce);
});

test('torrent: info hash is SHA-1 of the raw bencoded info dictionary', function () use ($fixture): void {
    $rawInfo = Bencode::rawDictValue($fixture['raw'], 'info');
    check(is_string($rawInfo) && $rawInfo !== '');
    same(bin2hex(sha1($rawInfo, true)), $fixture['torrent']->infoHashHex);
});

test('torrent: piece hashes match file contents', function () use ($fixture, $torrent): void {
    $all = concat_files($fixture['files'], $fixture['payload']);
    same($torrent->totalLength, strlen($all));
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        $piece = substr($all, $i * $torrent->pieceLength, $torrent->pieceSize($i));
        same(sha1($piece, true), $torrent->pieceHashes[$i], "piece {$i} hash");
    }
    same(32768, $torrent->pieceSize(0));
    $lastSize = $torrent->pieceSize($torrent->pieceCount - 1);
    check($lastSize > 0 && $lastSize <= 32768, 'last piece size');
});

test('torrent: single-file mode', function () use ($fixture, $torrent): void {
    $file = $fixture['payload'] . '/nested/beta.bin';
    $raw = TorrentBuilder::create($file, ['http://t.example/announce'], 16384, false);
    $t = Torrent::fromData($raw);
    same('beta.bin', $t->name);
    check(!$t->multiFile, 'multiFile should be false');
    check(!$t->isPrivate, 'isPrivate should be false');
    same(60000, $t->totalLength);
    same(1, count($t->files));
    same('beta.bin', $t->files[0]['path']);
    same(0, $t->files[0]['offset']);
    same(60000, $t->files[0]['length']);
    same(4, $t->pieceCount); // 16384*3=49152, remainder 10848
    same(10848, $t->pieceSize(3));
    same('beta.bin', basename($t->resolvePath('/tmp/dl', 0)));
    same('payload/alpha.bin', str_replace('\\', '/', substr($torrent->resolvePath('/tmp/dl', 0), strlen('/tmp/dl/'))));
});

test('torrent: piece length selection and validation', function (): void {
    same(16384, TorrentBuilder::choosePieceLength(1024));
    same(16384, TorrentBuilder::choosePieceLength(5 * 1024 * 1024));
    same(131072, TorrentBuilder::choosePieceLength(100 * 1024 * 1024));
    same(4194304, TorrentBuilder::choosePieceLength(20 * 1024 * 1024 * 1024));
    TorrentBuilder::validatePieceLength(16384);
    TorrentBuilder::validatePieceLength(4194304);
    throws(fn () => TorrentBuilder::validatePieceLength(1000));
    throws(fn () => TorrentBuilder::validatePieceLength(20000));
    throws(fn () => TorrentBuilder::validatePieceLength(8388608));
    throws(fn () => TorrentBuilder::create(__FILE__, ['http://t/announce'], 20000));
    throws(fn () => TorrentBuilder::create(__FILE__, []));
});

test('torrent: malformed metainfo is rejected', function (): void {
    throws(fn () => Torrent::fromData('not bencode'));
    throws(fn () => Torrent::fromData(Bencode::encode(['info' => ['name' => 'x']])));
    // piece count mismatch: 1 hash but 100000 bytes / 16384 = 7 pieces
    $bad = Bencode::encode([
        'info' => ['name' => 'x', 'piece length' => 16384, 'pieces' => str_repeat('a', 20), 'length' => 100000],
    ]);
    throws(fn () => Torrent::fromData($bad));
    // empty data
    $empty = Bencode::encode([
        'info' => ['name' => 'x', 'piece length' => 16384, 'pieces' => '', 'length' => 0],
    ]);
    throws(fn () => Torrent::fromData($empty));
});

test('torrent: dangerous path components are sanitized', function (): void {
    $data = str_repeat('x', 100);
    $raw = Bencode::encode([
        'announce' => 'http://t.example/announce',
        'info' => [
            'name' => '../../evil',
            'piece length' => 16384,
            'pieces' => sha1($data, true),
            'files' => [
                ['length' => 50, 'path' => ['..', '..', 'CON', 'a:b?.txt']],
                ['length' => 50, 'path' => ['sub', 'ok.txt']],
            ],
        ],
    ]);
    $t = Torrent::fromData($raw);
    same('../../evil', $t->name, 'raw torrent name is kept in memory');
    $base = '/tmp/bt-download-root';
    foreach ($t->files as $i => $file) {
        foreach (explode('/', $file['path']) as $component) {
            check($component !== '' && $component !== '.' && $component !== '..', "unsafe path component in: {$file['path']}");
        }
        $resolved = str_replace('\\', '/', $t->resolvePath($base, $i));
        check(str_starts_with($resolved, rtrim($base, '/') . '/'), "escaped base dir: {$resolved}");
        check(!str_contains($resolved, '/../') && !str_ends_with($resolved, '/..'), "resolved path traverses upward: {$resolved}");
    }
    // Traversal components became "_", Windows reserved device name got prefixed,
    // and characters that are invalid in Windows file names were replaced.
    same('_.._evil/_/_/_CON/a_b_.txt', $t->files[0]['path']);
    same('_.._evil/sub/ok.txt', $t->files[1]['path']);
});

test('torrent: fromFile error for missing file', function (): void {
    throws(fn () => Torrent::fromFile('/definitely/not/here.torrent'));
});

// ===========================================================================
// 3. Storage
// ===========================================================================

test('storage: writePiece/readPiece/verifyPiece across file boundaries', function () use ($fixture, $torrent, &$tempRoots): void {
    $all = concat_files($fixture['files'], $fixture['payload']);
    $dest = tempdir('storage');
    $tempRoots[] = $dest;
    $storage = new Storage($torrent, $dest);
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        check(!$storage->hasPieceData($i), "piece {$i} should not exist yet");
        $data = substr($all, $i * $torrent->pieceLength, $torrent->pieceSize($i));
        $storage->writePiece($i, $data);
        check($storage->verifyPiece($i, true), "piece {$i} should verify after write");
        check($storage->hasPieceData($i), "piece {$i} should exist after write");
    }
    $storage->materializeEmptyFiles();
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        $data = substr($all, $i * $torrent->pieceLength, $torrent->pieceSize($i));
        same($data, $storage->readPiece($i), "readPiece {$i}");
        same($data, $storage->readPieceCached($i), "readPieceCached {$i}");
    }
    // Cross-file read
    same(substr($all, 199000, 5000), $storage->readRange(199000, 5000));
    // Files on disk match the originals (including the zero-length file)
    foreach ($fixture['files'] as $rel => $data) {
        $path = $dest . '/payload/' . $rel;
        check(is_file($path), "missing file {$path}");
        same($data, file_get_contents($path), "file {$rel}");
    }
    $storage->close();
});

test('storage: corrupted data fails verification and can be repaired', function () use ($fixture, $torrent, &$tempRoots): void {
    $all = concat_files($fixture['files'], $fixture['payload']);
    $dest = tempdir('corrupt');
    $tempRoots[] = $dest;
    $storage = new Storage($torrent, $dest);
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        $storage->writePiece($i, substr($all, $i * $torrent->pieceLength, $torrent->pieceSize($i)));
    }
    // Flip a byte inside nested/beta.bin (global offset 200000 + 100 = 200100)
    $betaPath = $dest . '/payload/nested/beta.bin';
    $fh = fopen($betaPath, 'c+b');
    fseek($fh, 100);
    $orig = fread($fh, 1);
    fseek($fh, 100);
    fwrite($fh, chr(ord($orig) ^ 0xFF));
    fclose($fh);

    $badPiece = intdiv(200100, $torrent->pieceLength);
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        same($i !== $badPiece, $storage->verifyPiece($i, true), "verify piece {$i} after corruption");
    }
    same(false, $storage->verifyPiece($badPiece));
    // Rewriting the piece repairs it
    $storage->writePiece($badPiece, substr($all, $badPiece * $torrent->pieceLength, $torrent->pieceSize($badPiece)));
    check($storage->verifyPiece($badPiece, true), 'piece should verify after repair');
    $storage->close();
});

test('storage: missing / short files are detected', function () use ($fixture, $torrent, &$tempRoots): void {
    $all = concat_files($fixture['files'], $fixture['payload']);
    $dest = tempdir('missing');
    $tempRoots[] = $dest;
    $storage = new Storage($torrent, $dest);
    // Write only the first 3 pieces
    for ($i = 0; $i < 3; $i++) {
        $storage->writePiece($i, substr($all, $i * $torrent->pieceLength, $torrent->pieceSize($i)));
    }
    check($storage->verifyPiece(0, true), 'piece 0');
    check($storage->verifyPiece(2, true), 'piece 2');
    check(!$storage->verifyPiece(3), 'piece 3 should be missing');
    check(!$storage->hasPieceData(3), 'piece 3 should have no data');
    // New Storage object simulates a restart: pieces 0-2 still verify
    $storage->close();
    $storage2 = new Storage($torrent, $dest);
    $valid = [];
    for ($i = 0; $i < $torrent->pieceCount; $i++) {
        if ($storage2->hasPieceData($i) && $storage2->verifyPiece($i, true)) {
            $valid[] = $i;
        }
    }
    same([0, 1, 2], $valid, 'resume verification');
    // Truncate alpha.bin to 100 bytes: pieces covering the start become invalid/absent
    $fh = fopen($dest . '/payload/alpha.bin', 'r+b');
    ftruncate($fh, 100);
    fclose($fh);
    $storage2->close();
    $storage3 = new Storage($torrent, $dest);
    check(!$storage3->hasPieceData(1), 'piece 1 should be absent after truncation');
    check(!$storage3->verifyPiece(0, true), 'piece 0 should fail after truncation');
    $storage3->close();
});

test('storage: writePiece validates length', function () use ($torrent, &$tempRoots): void {
    $dest = tempdir('badwrite');
    $tempRoots[] = $dest;
    $storage = new Storage($torrent, $dest);
    throws(fn () => $storage->writePiece(0, 'too short'));
    $storage->close();
});

// ===========================================================================
// 4. DownloadState (picker, receiving, endgame)
// ===========================================================================

/** Builds a single-file torrent of $data with the given piece length. */
function torrent_for_data(string $data, int $pieceLength, string $name = 'data.bin'): array
{
    global $tempRoots;
    $root = tempdir('state');
    $tempRoots[] = $root;
    put_file($root . '/' . $name, $data);
    $raw = TorrentBuilder::create($root . '/' . $name, ['http://t.example/announce'], $pieceLength);
    return [Torrent::fromData($raw), $data];
}

test('state: initial bookkeeping and bitfields', function (): void {
    [$t, $data] = torrent_for_data(pseudo_data(98304, 5), 32768); // 3 pieces x 2 blocks
    same(3, $t->pieceCount);
    $s = new DownloadState($t);
    same(0, $s->verifiedCount);
    same(98304, $s->remainingBytes());
    same(3, $s->remainingPieces());
    check(!$s->isComplete(), 'not complete');
    same("\x00", $s->buildBitfield());
    same("\xE0", $s->buildMissingBitfield());

    $s->markHave(1);
    same(1, $s->verifiedCount);
    same(32768, $s->verifiedBytes);
    same(65536, $s->remainingBytes());
    same(2, $s->remainingPieces());
    same("\x40", $s->buildBitfield());
    same("\xA0", $s->buildMissingBitfield());
    check($s->hasPiece(1), 'hasPiece(1)');
    check(!$s->hasPiece(0), '!hasPiece(0)');
    $s->markHave(1); // idempotent
    same(1, $s->verifiedCount);

    $s2 = new DownloadState($t, [0, 2]);
    same(2, $s2->verifiedCount);
    same("\xA0", $s2->buildBitfield());
    same("\x40", $s2->buildMissingBitfield());
    check($s2->hasPiece(0) && $s2->hasPiece(2) && !$s2->hasPiece(1), 'initial have');

    [$t2] = torrent_for_data(pseudo_data(10000, 6), 16384); // 1 piece, 1 block, spare bits set in mask
    $s3 = new DownloadState($t2);
    same("\x80", $s3->buildMissingBitfield());
    same("\x00", $s3->buildBitfield());
});

test('state: rarest-first picking, pending accounting, successful completion', function (): void {
    [$t, $data] = torrent_for_data(pseudo_data(98304, 7), 32768); // 3 pieces x 2 blocks
    $s = new DownloadState($t);
    $all = "\xE0";
    $s->addAvailability(0, 3);
    $s->addAvailability(1, 2);
    $s->addAvailability(2, 5);

    $r1 = $s->pickBlock($all, []);
    same(['index' => 1, 'block' => 0, 'begin' => 0, 'length' => 16384], $r1);
    same(1, $s->pendingCount(1, 0));
    check($s->isActive(1), 'piece 1 active');

    $r2 = $s->pickBlock($all, []);
    same(['index' => 1, 'block' => 1, 'begin' => 16384, 'length' => 16384], $r2);
    same(1, $s->pendingCount(1, 1));

    // Start new pieces rarest first: piece 0 (availability 3) before piece 2 (availability 5)
    $r3 = $s->pickBlock($all, []);
    same(['index' => 0, 'block' => 0, 'begin' => 0, 'length' => 16384], $r3);
    same(1, $s->pendingCount(0, 0));

    // Next request finishes the active piece 0 before starting piece 2
    $r4 = $s->pickBlock($all, []);
    same(['index' => 0, 'block' => 1, 'begin' => 16384, 'length' => 16384], $r4);
    same(1, $s->pendingCount(0, 1));

    // Only piece 2 is left unstarted
    $r5 = $s->pickBlock($all, []);
    same(2, $r5['index']);
    same(0, $r5['block']);
    $r6 = $s->pickBlock($all, []);
    same(2, $r6['index']);
    same(1, $r6['block']);

    $allRequested = [
        '0:0' => true, '0:1' => true, '1:0' => true, '1:1' => true, '2:0' => true, '2:1' => true,
    ];
    same(null, $s->pickBlock($all, $allRequested), 'nothing requestable while all blocks pending');
    // A peer that only has piece 1 gets nothing new: all its blocks are already pending
    // (endgame duplicates are skipped because this peer already requested them).
    same(null, $s->pickBlock("\x40", ['1:0' => true, '1:1' => true]));

    // Receive piece 1 blocks
    $piece = substr($data, 32768, 32768);
    $s->removePending(1, 0);
    $res = $s->receiveBlock(1, 0, 0, substr($piece, 0, 16384));
    same('progress', $res['status']);
    $s->removePending(1, 1);
    $res = $s->receiveBlock(1, 1, 16384, substr($piece, 16384, 16384));
    same('completed', $res['status']);
    same($piece, $res['data']);
    // Before markHave the piece is neither have nor active
    check(!$s->hasPiece(1), 'not marked have yet');
    check(!$s->isActive(1), 'active removed');
    $s->markHave(1);
    check($s->hasPiece(1), 'marked have');
    same(1, $s->verifiedCount);
    // Late duplicate block
    same('duplicate', $s->receiveBlock(1, 0, 0, substr($piece, 0, 16384))['status']);
    // Piece 0 is still active (its blocks are pending). One piece fewer is missing now,
    // so the picker is in endgame mode and may hand out block 1 as a duplicate request
    // (the peer has not requested "0:1" itself yet).
    $r7 = $s->pickBlock($all, ['0:0' => true]);
    same(['index' => 0, 'block' => 1, 'begin' => 16384, 'length' => 16384], $r7);
    same(2, $s->pendingCount(0, 1));
});

test('state: piece too small for a full block (short last block)', function (): void {
    [$t, $data] = torrent_for_data(pseudo_data(20000, 8), 16384); // pieces: 16384 + 3616
    same(2, $t->pieceCount);
    $s = new DownloadState($t);
    // Peer only has piece 0 first: full 16 KiB block
    $r = $s->pickBlock("\x80", []);
    check($r !== null && $r['index'] === 0 && $r['block'] === 0 && $r['length'] === 16384, 'first request');
    // Now the peer also has piece 1: last block is only 3616 bytes
    $r2 = $s->pickBlock("\xC0", ['0:0' => true]);
    check($r2 !== null && $r2['index'] === 1 && $r2['block'] === 0 && $r2['length'] === 3616, 'second request');
    same($t->pieceCount, 2);
    // finish both pieces in whatever order they were handed out
    $pending = [$r, $r2];
    foreach ($pending as $request) {
        $idx = $request['index'];
        $s->removePending($idx, 0);
        $pieceData = substr($data, $idx * 16384, $t->pieceSize($idx));
        same(strlen($pieceData), $request['length'], 'request length matches piece size');
        $res = $s->receiveBlock($idx, 0, 0, $pieceData);
        same('completed', $res['status']);
        $s->markHave($idx);
    }
    check($s->isComplete(), 'complete');
    same(0, $s->remainingBytes());
    same(null, $s->pickBlock("\xC0", []), 'nothing left to pick when complete');
});

test('state: corrupt piece is discarded and can be re-picked', function (): void {
    [$t, $data] = torrent_for_data(pseudo_data(32768, 9), 32768); // 1 piece x 2 blocks
    $s = new DownloadState($t);
    $r1 = $s->pickBlock("\x80", []);
    same(0, $r1['block']);
    $r2 = $s->pickBlock("\x80", []);
    same(1, $r2['block']);
    $s->removePending(0, 0);
    $s->removePending(0, 1);
    same('progress', $s->receiveBlock(0, 0, 0, substr($data, 0, 16384))['status']);
    $bad = substr($data, 16384, 16384);
    $bad[0] = chr(ord($bad[0]) ^ 0x01);
    $res = $s->receiveBlock(0, 1, 16384, $bad);
    same('failed', $res['status']);
    same(0, $s->activeCount());
    same(0, $s->verifiedCount);
    same(0, $s->pendingCount(0, 0));
    // Can be picked again from scratch
    $again = $s->pickBlock("\x80", []);
    same(['index' => 0, 'block' => 0, 'begin' => 0, 'length' => 16384], $again);
    // Invalid arguments are rejected
    same('invalid', $s->receiveBlock(0, 5, 0, 'x')['status']);
    same('invalid', $s->receiveBlock(0, 0, 0, 'too short')['status']);
    same('invalid', $s->receiveBlock(1, 0, 0, 'x')['status']);
});

test('state: endgame duplicate requests', function (): void {
    [$t, $data] = torrent_for_data(pseudo_data(32768, 10), 32768); // 1 piece x 2 blocks
    $s = new DownloadState($t);
    $bits = "\x80";
    $a1 = $s->pickBlock($bits, []);
    $a2 = $s->pickBlock($bits, []);
    same(0, $a1['block']);
    same(1, $a2['block']);
    same(null, $s->pickBlock($bits, ['0:0' => true, '0:1' => true]));
    same(1, $s->pendingCount(0, 0));

    // Peer B joins the same in-progress piece because only one piece is missing (endgame)
    $b1 = $s->pickBlock($bits, []);
    same(['index' => 0, 'block' => 0, 'begin' => 0, 'length' => 16384], $b1);
    same(2, $s->pendingCount(0, 0));
    $b2 = $s->pickBlock($bits, ['0:0' => true]);
    same(1, $b2['block']);
    same(2, $s->pendingCount(0, 1));
    same(null, $s->pickBlock($bits, ['0:0' => true, '0:1' => true]));

    // A delivers both blocks; B's duplicate arrives later and is ignored
    $s->removePending(0, 0);
    same('progress', $s->receiveBlock(0, 0, 0, substr($data, 0, 16384))['status']);
    $s->removePending(0, 1);
    $res = $s->receiveBlock(0, 1, 16384, substr($data, 16384, 16384));
    same('completed', $res['status']);
    $s->markHave(0);
    check($s->isComplete(), 'complete');
    $s->removePending(0, 0);
    same('duplicate', $s->receiveBlock(0, 0, 0, substr($data, 0, 16384))['status']);
    $s->removePending(0, 1);
    same('duplicate', $s->receiveBlock(0, 1, 16384, substr($data, 16384, 16384))['status']);
    same(0, $s->pendingCount(0, 0));
});

test('state: active piece budget limits parallel piece buffers', function (): void {
    // 6 pieces x 2 blocks; budget 64 KiB with 32 KiB pieces -> floor(65536/32768)=2 -> clamped to 4
    [$t] = torrent_for_data(pseudo_data(32768 * 6, 12), 32768);
    $s = new DownloadState($t, [], 65536);
    same(4, $s->maxActivePieces());
    $bits = "\xFC"; // pieces 0..5
    $picked = 0;
    while (($req = $s->pickBlock($bits, [])) !== null) {
        $picked++;
        if ($picked > 20) {
            throw new RuntimeException('picker did not stop');
        }
    }
    same(4, $s->activeCount());
    same(8, $picked, '4 pieces x 2 blocks');
});

test('state: maxActivePieces clamped to at least 4', function (): void {
    [$t] = torrent_for_data(pseudo_data(4194304 * 5, 13), 4194304);
    $s = new DownloadState($t, [], 1024);
    same(4, $s->maxActivePieces());
});

// ===========================================================================
// Summary
// ===========================================================================

echo "\n";
echo "Passed: {$GLOBALS['t_pass']}, Failed: {$GLOBALS['t_fail']}\n";
exit($GLOBALS['t_fail'] > 0 ? 1 : 0);
