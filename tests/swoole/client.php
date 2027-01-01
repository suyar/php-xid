<?php

declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/../bench.inc';
require __DIR__ . '/../cli/identity.inc';

function waitForWorkers(int $port, int $expected): array
{
    $deadline = hrtime(true) + 10_000_000_000;
    do {
        $lines = @file("workers-$port", FILE_IGNORE_NEW_LINES) ?: [];
        if (count($lines) === $expected && count(array_unique($lines)) === $expected) {
            return array_map('intval', array_slice($lines, -2));
        }
        usleep(10000);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException("Expected $expected worker starts including reload");
}

function request(int $port, string $mode)
{
    $socket = stream_socket_client("tcp://127.0.0.1:$port", $errno, $message, 3);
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

function verify(array $workers, int $port, bool $container): void
{
    $cpuset = (string) @file_get_contents('/proc/self/cpuset');
    $pidMask = strlen($cpuset) > 1 ? crc32($cpuset) : 0;
    $machine = xidExpectedMachine($container);
    $counters = [];
    for ($batch = 0; $batch < 8; ++$batch) {
        $pending = [];
        for ($i = 0; $i < 16; ++$i) {
            $pending[] = request($port, 'check');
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
$paired = !empty($argv[4]);
$servers = [[9501, (int)$argv[3], getenv('XID_CONTAINER_MODE', true) === '1']];
if ($paired) {
    $servers[] = [9502, (int)$argv[4], true];
}
foreach ($servers as [$port, $master, $container]) {
    verify(waitForWorkers($port, 2), $port, $container);
    if (!posix_kill($master, SIGUSR1)) {
        throw new RuntimeException('Could not request a worker reload');
    }
    verify(waitForWorkers($port, 4), $port, $container);
    $name = $container ? 'container' : 'default';
    $senders[$name] = static fn (string $mode) => response(request($port, $mode));
    $reports[$name] = [
        'sapi' => 'swoole-http', 'php' => PHP_VERSION, 'swoole' => swoole_version(),
        'container_mode' => $container,
        'xid' => phpversion('xid'), 'workers' => 2, 'reloads' => 1,
    ];
}
$results = benchmarkXidRequests($senders);
foreach ($reports as $name => $_) {
    $reports[$name]['bench'] = $results[$name];
    if ($paired) {
        $reports[$name]['paired_bench'] = $results['paired_bench'];
    }
}
echo json_encode($paired ? $reports : reset($reports), JSON_THROW_ON_ERROR), PHP_EOL;
