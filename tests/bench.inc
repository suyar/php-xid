<?php

declare(strict_types=1);

use Xid\Id;

// Shared by FPM and Swoole workers. Return only the last ID in the response
// to keep the transport workload comparable for one and one thousand IDs.
function generateXidBatch(string $mode): array
{
    $count = match ($mode) {
        'one' => 1,
        'batch' => 1000,
    };
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $last = Id::generateString();
    }
    return [$last, hrtime(true) - $start];
}

// The client sends one request at a time. The server times just the ID loop.
// Report round-trip time separately, including transport and protocol handling.
function benchmarkXidRequests(callable $send): array
{
    $results = [];
    foreach ([['one', 1, 2000], ['batch', 1000, 200]] as [$mode, $count, $requests]) {
        $latencies = $generation = [];
        for ($i = -50; $i < $requests; ++$i) {
            $start = hrtime(true);
            [$id, $elapsed] = $send($mode);
            $latency = hrtime(true) - $start;
            if (!preg_match('/\A[0-9a-v]{19}[0g]\z/', $id) || !is_int($elapsed) || $elapsed < 0) {
                throw new RuntimeException('Invalid benchmark response');
            }
            if ($i >= 0) {
                $latencies[] = $latency;
                $generation[] = $elapsed / $count;
            }
        }
        sort($latencies);
        sort($generation);
        $p50 = intdiv($requests, 2) - 1;
        $p95 = (int) ceil(0.95 * $requests) - 1;
        $results[] = [
            'requests' => $requests,
            'ids_per_request' => $count,
            'ns_per_id_p50' => round($generation[$p50], 2),
            'roundtrip_us_p50' => round($latencies[$p50] / 1000, 2),
            'roundtrip_us_p95' => round($latencies[$p95] / 1000, 2),
            'requests_per_second' => round($requests * 1e9 / array_sum($latencies)),
        ];
    }
    return $results;
}
