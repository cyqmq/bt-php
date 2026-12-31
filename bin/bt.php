#!/usr/bin/env php
<?php
declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Bt\Downloader;
use Bt\Torrent;
use Bt\TorrentBuilder;

const BT_VERSION = '1.0.0';

function bt_usage(): string
{
    $version = BT_VERSION;
    return <<<TXT
PHP BitTorrent client (v1 .torrent, HTTP/HTTPS/UDP trackers) v{$version}

Usage:
  php bin/bt.php download <file.torrent> [options]
  php bin/bt.php seed <file.torrent> [options]
  php bin/bt.php info <file.torrent>
  php bin/bt.php create <file|directory> -o <out.torrent> -t <tracker-url> [options]

Download / seed options:
  -d, --dir <path>         Data directory (default: current directory)
  -p, --port <port>        Listen port, 0 = OS-assigned (default: 6881)
      --peer <ip:port>     Add a peer manually (repeatable; works without a tracker)
      --no-tracker         Ignore the trackers in the torrent
      --max-peers <n>      Maximum simultaneous peer connections (1-50, default: 30)
      --max-uploads <n>    Upload slots (default: 6)
      --pipeline <n>       Outstanding block requests per peer (1-64, default: 16)
      --seed               Keep seeding after the download completes
      --check              Re-hash all existing data even if files look complete
  -q, --quiet              Disable the progress bar
  -v, --verbose            Verbose event logging

Create options:
  -o, --output <file>      Output .torrent file (required)
  -t, --tracker <url>      Tracker announce URL (repeatable, at least one required)
      --piece-length <n>   Piece length in bytes (power of two, 16 KiB - 4 MiB; default: auto)
      --private            Mark the torrent as private
      --comment <text>     Add a comment

Examples:
  php bin/bt.php create ./ubuntu.iso -o ubuntu.torrent -t udp://tracker.example:6969/announce
  php bin/bt.php download ubuntu.torrent -d D:\\Downloads --seed
  php bin/bt.php seed ubuntu.torrent -d D:\\Downloads -p 6881
  php bin/bt.php download ubuntu.torrent -d D:\\Downloads --no-tracker --peer 192.168.1.10:6881
  php bin/bt.php info ubuntu.torrent

TXT;
}

/**
 * @param string[] $argv
 * @return array{command:string, path:?string, options:array<string,mixed>, trackers:string[], peers:string[]}
 */
function bt_parse_args(array $argv): array
{
    $valueOptions = [
        '--dir' => 'dir', '--port' => 'port', '--peer' => 'peer',
        '--max-peers' => 'maxPeers', '--max-uploads' => 'maxUploads', '--pipeline' => 'pipeline',
        '--output' => 'output', '--tracker' => 'tracker', '--piece-length' => 'pieceLength',
        '--comment' => 'comment',
        '-d' => 'dir', '-p' => 'port', '-o' => 'output', '-t' => 'tracker',
    ];
    $flagOptions = [
        '--seed' => 'seed', '--check' => 'check', '--quiet' => 'quiet', '--verbose' => 'verbose',
        '--no-tracker' => 'noTracker', '--private' => 'private', '--help' => 'help', '-q' => 'quiet',
        '-v' => 'verbose', '-h' => 'help',
    ];

    $options = [];
    $trackers = [];
    $peers = [];
    $positional = [];
    $count = count($argv);

    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($arg === '') {
            continue;
        }
        if ($arg[0] === '-') {
            $value = null;
            $name = $arg;
            $eq = strpos($arg, '=');
            if (str_starts_with($arg, '--') && $eq !== false) {
                $name = substr($arg, 0, $eq);
                $value = substr($arg, $eq + 1);
            }
            if (isset($flagOptions[$name])) {
                if ($value !== null) {
                    throw new InvalidArgumentException("Option {$name} does not take a value");
                }
                $options[$flagOptions[$name]] = true;
                continue;
            }
            if (isset($valueOptions[$name])) {
                if ($value === null) {
                    if ($i + 1 >= $count) {
                        throw new InvalidArgumentException("Option {$name} requires a value");
                    }
                    $value = $argv[++$i];
                }
                $key = $valueOptions[$name];
                if ($key === 'tracker') {
                    $trackers[] = $value;
                } elseif ($key === 'peer') {
                    $peers[] = $value;
                } else {
                    $options[$key] = $value;
                }
                continue;
            }
            throw new InvalidArgumentException("Unknown option: {$arg}");
        }
        $positional[] = $arg;
    }

    $command = $positional[0] ?? '';
    $path = $positional[1] ?? null;
    if (count($positional) > 2) {
        throw new InvalidArgumentException('Too many positional arguments');
    }
    return ['command' => $command, 'path' => $path, 'options' => $options, 'trackers' => $trackers, 'peers' => $peers];
}

/** @param array<string,mixed> $options */
function bt_int_option(array $options, string $key, int $default): int
{
    if (!isset($options[$key])) {
        return $default;
    }
    $raw = (string) $options[$key];
    $labels = [
        'maxPeers' => '--max-peers',
        'maxUploads' => '--max-uploads',
        'pieceLength' => '--piece-length',
        'port' => '--port',
    ];
    $label = $labels[$key] ?? "--{$key}";
    if (!preg_match('/^\d+$/', $raw)) {
        throw new InvalidArgumentException("Option {$label} expects a non-negative integer, got \"{$raw}\"");
    }
    return (int) $raw;
}

function bt_cmd_info(string $path): int
{
    $torrent = Torrent::fromFile($path);
    $human = static function (int|float $bytes): string {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $v = (float) $bytes;
        $i = 0;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return $i === 0 ? sprintf('%d B', (int) $v) : sprintf('%.2f %s', $v, $units[$i]);
    };

    echo "Name:         {$torrent->name}\n";
    echo "Info hash:    {$torrent->infoHashHex}\n";
    echo "Total size:   {$human($torrent->totalLength)} ({$torrent->totalLength} bytes)\n";
    echo "Piece length: {$human($torrent->pieceLength)} ({$torrent->pieceLength} bytes)\n";
    echo "Pieces:       {$torrent->pieceCount}\n";
    echo "Private:      " . ($torrent->isPrivate ? 'yes' : 'no') . "\n";
    if ($torrent->comment !== null) {
        echo "Comment:      {$torrent->comment}\n";
    }
    if ($torrent->createdBy !== null) {
        echo "Created by:   {$torrent->createdBy}\n";
    }
    if ($torrent->creationDate !== null) {
        echo "Created at:   " . gmdate('Y-m-d H:i:s', $torrent->creationDate) . " UTC\n";
    }
    echo 'Trackers (' . count($torrent->trackers) . "):\n";
    foreach ($torrent->trackers as $tracker) {
        echo "  - {$tracker}\n";
    }
    echo 'Files (' . count($torrent->files) . "):\n";
    foreach ($torrent->files as $i => $file) {
        printf("  %d. %s  (%s)\n", $i + 1, $file['path'], $human($file['length']));
    }
    return 0;
}

function bt_cmd_create(string $path, array $options, array $trackers): int
{
    if (!isset($options['output']) || $options['output'] === '') {
        throw new InvalidArgumentException('create requires -o/--output <file.torrent>');
    }
    if ($trackers === []) {
        throw new InvalidArgumentException('create requires at least one -t/--tracker <url>');
    }
    $pieceLength = bt_int_option($options, 'pieceLength', 0);
    $comment = isset($options['comment']) ? (string) $options['comment'] : null;
    $data = TorrentBuilder::create($path, $trackers, $pieceLength, isset($options['private']), $comment);
    $torrent = Torrent::fromData($data);

    $output = (string) $options['output'];
    $outDir = dirname($output);
    if ($outDir !== '' && !is_dir($outDir)) {
        @mkdir($outDir, 0777, true);
    }
    if (@file_put_contents($output, $data) === false) {
        throw new RuntimeException("Cannot write torrent file: {$output}");
    }
    echo "Created:    {$output}\n";
    echo "Name:       {$torrent->name}\n";
    echo "Info hash:  {$torrent->infoHashHex}\n";
    echo "Size:       {$torrent->totalLength} bytes in " . count($torrent->files) . " file(s)\n";
    echo "Piece size: {$torrent->pieceLength} bytes, {$torrent->pieceCount} piece(s)\n";
    echo 'Trackers:   ' . implode(', ', $torrent->trackers) . "\n";
    return 0;
}

function bt_cmd_download(string $path, array $options, array $peers, bool $seedMode): int
{
    $torrent = Torrent::fromFile($path);
    $engine = new Downloader($torrent, [
        'dir' => isset($options['dir']) ? (string) $options['dir'] : (getcwd() ?: '.'),
        'port' => bt_int_option($options, 'port', 6881),
        'seed' => $seedMode || isset($options['seed']),
        'seedOnly' => $seedMode,
        'quiet' => isset($options['quiet']),
        'verbose' => isset($options['verbose']),
        'check' => isset($options['check']),
        'noTracker' => isset($options['noTracker']),
        'maxPeers' => bt_int_option($options, 'maxPeers', 30),
        'maxUploads' => bt_int_option($options, 'maxUploads', 6),
        'pipeline' => bt_int_option($options, 'pipeline', 16),
        'peers' => $peers,
    ]);
    return $engine->run();
}

function bt_main(array $argv): int
{
    $args = bt_parse_args($argv);
    $command = $args['command'];
    $options = $args['options'];

    if ($command === '' || $command === 'help' || isset($options['help'])) {
        echo bt_usage();
        return $command === '' && !isset($options['help']) ? 1 : 0;
    }
    $path = $args['path'];
    switch ($command) {
        case 'download':
            if ($path === null) {
                throw new InvalidArgumentException('download requires <file.torrent>');
            }
            return bt_cmd_download($path, $options, $args['peers'], false);

        case 'seed':
            if ($path === null) {
                throw new InvalidArgumentException('seed requires <file.torrent>');
            }
            return bt_cmd_download($path, $options, $args['peers'], true);

        case 'info':
            if ($path === null) {
                throw new InvalidArgumentException('info requires <file.torrent>');
            }
            return bt_cmd_info($path);

        case 'create':
            if ($path === null) {
                throw new InvalidArgumentException('create requires <file|directory>');
            }
            return bt_cmd_create($path, $options, $args['trackers']);

        default:
            throw new InvalidArgumentException("Unknown command: {$command}");
    }
}

try {
    exit(bt_main($argv));
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, 'Argument error: ' . $e->getMessage() . "\n\n");
    fwrite(STDERR, bt_usage());
    exit(2);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    if (in_array('-v', $argv, true) || in_array('--verbose', $argv, true)) {
        fwrite(STDERR, $e->getTraceAsString() . "\n");
    }
    exit(1);
}
