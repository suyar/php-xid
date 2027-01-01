<?php

declare(strict_types=1);

require __DIR__ . '/../bench.inc';

// Minimal FastCGI responder client for one request per Unix socket.
function record(int $type, string $payload): string
{
    return pack('CCnnCx', 1, $type, 1, strlen($payload), 0) . $payload;
}

function request(string $pool, string $query)
{
    $params = '';
    $variables = [
        'SCRIPT_FILENAME' => '/tmp/xid/worker.php',
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => $query,
        'SERVER_PROTOCOL' => 'HTTP/1.1',
    ];
    if ($query === 'identity' || $query === $pool) {
        // Spoof both settings, including on the first request to each worker.
        $variables['XID_MACHINE_ID'] = 'not-a-number';
        $variables['XID_CONTAINER_MODE'] = $pool === 'container' || $pool === 'multi' ? '0' : '1';
    }
    foreach ($variables as $name => $value) {
        $params .= pack('CC', strlen($name), strlen($value)) . $name . $value;
    }
    $frames = record(1, pack('nCx5', 1, 0)) . record(4, $params) . record(4, '') . record(5, '');
    $socket = stream_socket_client("unix:///tmp/$pool.sock", $errno, $error, 5);
    if (!$socket || fwrite($socket, $frames) !== strlen($frames)) {
        throw new RuntimeException("FPM request failed: $error");
    }
    stream_set_timeout($socket, 5);
    return $socket;
}

function response($socket): array
{
    $output = '';
    do {
        $header = stream_get_contents($socket, 8);
        if (strlen($header) !== 8) {
            throw new RuntimeException('Truncated FastCGI response');
        }
        $frame = unpack('Cversion/Ctype/nid/nsize/Cpadding', $header);
        $data = stream_get_contents($socket, $frame['size'] + $frame['padding']);
        if (strlen($data) !== $frame['size'] + $frame['padding'] || $frame['type'] === 7) {
            throw new RuntimeException("FastCGI error: $data");
        }
        if ($frame['type'] === 6) {
            $output .= substr($data, 0, $frame['size']);
        }
    } while ($frame['type'] !== 3);
    fclose($socket);

    $parts = explode("\r\n\r\n", $output, 2);
    if (count($parts) !== 2 || str_contains($parts[0], 'Status:')) {
        throw new RuntimeException("Unexpected FPM output: $output");
    }
    return json_decode($parts[1], true, flags: JSON_THROW_ON_ERROR);
}

function verify(string $pool, int $requests, int $expectedWorkers): array
{
    $ids = $prefixes = $counts = [];
    $concurrency = $pool === 'multi' ? 8 : 1;
    for ($i = 0; $i < $requests; $i += $concurrency) {
        $pending = [];
        for ($j = 0; $j < $concurrency; ++$j) {
            $pending[] = request($pool, $pool);
        }
        foreach ($pending as $socket) {
            $data = response($socket);
            $pid = $data['pid'];
            $prefixes[$pid] ??= $data['prefix'];
            if ($prefixes[$pid] !== $data['prefix']) {
                throw new RuntimeException("Machine or effective PID changed in $pool PID $pid");
            }
            foreach ($data['ids'] as $id) {
                if (isset($ids[$id])) {
                    throw new RuntimeException("Duplicate ID in $pool");
                }
                $ids[$id] = true;
            }
            $counts[$pid][] = $data['counter'];
        }
    }

    if (count(array_unique($prefixes)) !== $expectedWorkers || count($counts) !== $expectedWorkers) {
        throw new RuntimeException("Unexpected worker identities in $pool");
    }
    foreach ($counts as $pid => $values) {
        // Each request consumes two consecutive IDs. The multi pool may reply out of order.
        if ($pool === 'multi') {
            $seen = array_flip($values);
            $starts = array_filter($values, fn ($v) => !isset($seen[($v - 2) & 0xffffff]));
            if (count($starts) !== 1) {
                throw new RuntimeException("Discontinuous counter in $pool PID $pid");
            }
            continue;
        }
        if ($pool === 'recycle' && count($values) !== 8) {
            throw new RuntimeException('Expected FPM to recycle after eight requests');
        }
        foreach ($values as $index => $value) {
            if ($value !== (($values[0] + 2 * $index) & 0xffffff)) {
                throw new RuntimeException("Discontinuous counter in $pool PID $pid");
            }
        }
    }
    printf("PASS pool=%s requests=%d workers=%d\n", $pool, $requests, $expectedWorkers);
    return $data;
}

response(request('single', 'identity'));
echo "PASS FPM and Go agree on machine ID and PID mask\n";
$info = verify('single', 1000, 1);
if (!str_starts_with($info['php'], $argv[1] . '.')) {
    throw new RuntimeException('Unexpected PHP version');
}
verify('container', 32, 1);
verify('multi', 32, 2);
verify('recycle', 24, 3);
$results = benchmarkXidRequests([
    'default' => fn (string $mode) => response(request('single', $mode)),
    'container' => fn (string $mode) => response(request('container', $mode)),
]);
echo json_encode([
    'sapi' => 'fpm-fcgi', 'php' => $info['php'], 'zts' => $info['zts'], 'xid' => $info['xid'],
    'bench' => $results['default'], 'container_bench' => $results['container'],
    'paired_bench' => $results['paired_bench'],
], JSON_THROW_ON_ERROR), PHP_EOL;
