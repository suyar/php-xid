<?php

declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/../bench.inc';
require __DIR__ . '/../cli/identity.inc';

function waitForWorkers(int $expected): array
{
    $deadline = hrtime(true) + 10_000_000_000;
    do {
        $lines = @file('workers', FILE_IGNORE_NEW_LINES) ?: [];
        if (count($lines) === $expected && count(array_unique($lines)) === $expected) {
            return array_map('intval', array_slice($lines, -2));
        }
        usleep(10000);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException("Expected $expected worker starts including reload");
}

function request(string $mode)
{
    $socket = stream_socket_client('tcp://127.0.0.1:9501', $errno, $message, 3);
    $http = "GET /$mode HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n";
    if (!$socket || fwrite($socket, $http) !== strlen($http)) {
        throw new RuntimeException("Swoole request failed: $message");
    }
    stream_set_timeout($socket, 3);
    return $socket;
}

function response($socket): array
{
    $output = stream_get_contents($socket);
    fclose($socket);
    $parts = explode("\r\n\r\n", $output, 2);
    if (count($parts) !== 2 || !str_starts_with($parts[0], 'HTTP/1.1 200 ')) {
        throw new RuntimeException("Unexpected HTTP response: $output");
    }
    return json_decode($parts[1], true, flags: JSON_THROW_ON_ERROR);
}

function verify(array $workers): void
{
    $cpuset = (string) @file_get_contents('/proc/self/cpuset');
    $pidMask = strlen($cpuset) > 1 ? crc32($cpuset) : 0;
    $machine = xidExpectedMachine(getenv('XID_CONTAINER_MODE', true) === '1');
    $counters = [];
    for ($batch = 0; $batch < 8; ++$batch) {
        $pending = [];
        for ($i = 0; $i < 16; ++$i) {
            $pending[] = request('check');
        }
        foreach ($pending as $socket) {
            [$pid, $cid, $first, $second] = response($socket);
            if ($cid <= 0 || !in_array($pid, $workers, true)) {
                throw new RuntimeException('Unexpected Swoole worker or missing coroutine');
            }
            foreach ([$first, $second] as $text) {
                $id = Id::fromString($text);
                if ($id->timestamp() !== 1700000000 || $id->machine() !== $machine ||
                    $id->pid() !== (($pid ^ $pidMask) & 0xffff) || isset($counters[$pid][$id->counter()])) {
                    throw new RuntimeException("Wrong fields or duplicate ID in PID $pid");
                }
                $counters[$pid][$id->counter()] = true;
            }
        }
    }
    foreach ($workers as $pid) {
        $seen = $counters[$pid] ?? [];
        // One gap in the 24-bit ring means one continuous sequence, even across wrap.
        $gaps = 0;
        foreach ($seen as $n => $_) {
            $gaps += !isset($seen[($n + 1) & 0xffffff]);
        }
        if ($gaps !== 1) {
            throw new RuntimeException("Missing worker or discontinuous counter in PID $pid");
        }
    }
}

if (PHP_ZTS || !str_starts_with(PHP_VERSION, $argv[1] . '.') || swoole_version() !== $argv[2]) {
    throw new RuntimeException('Wrong Swoole runtime');
}
verify(waitForWorkers(2));
if (!posix_kill((int) $argv[3], SIGUSR1)) {
    throw new RuntimeException('Could not request a worker reload');
}
verify(waitForWorkers(4));
echo json_encode([
    'sapi' => 'swoole-http', 'php' => PHP_VERSION, 'swoole' => swoole_version(),
    'container_mode' => getenv('XID_CONTAINER_MODE', true) === '1',
    'xid' => phpversion('xid'), 'workers' => 2, 'reloads' => 1,
    'bench' => benchmarkXidRequests(static fn (string $mode) => response(request($mode))),
], JSON_THROW_ON_ERROR), PHP_EOL;
