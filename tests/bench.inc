<?php

declare(strict_types=1);

use Xid\Id;

function xidMedian(array $samples): float
{
    sort($samples, SORT_NUMERIC);
    $n = count($samples);
    return ($samples[intdiv($n - 1, 2)] + $samples[intdiv($n, 2)]) / 2;
}

// Unscaled median absolute deviation, in the same units as the samples.
function xidMad(array $samples, float $median): float
{
    return xidMedian(array_map(static fn ($value) => abs($value - $median), $samples));
}

function xidPairedChange(array $candidate, array $control): array
{
    if (array_keys($candidate) !== array_keys($control)) {
        throw new RuntimeException('Mismatched benchmark pairs');
    }
    $changes = [];
    foreach ($control as $i => $elapsed) {
        // A single ID can be faster than the clock resolution. Keep these
        // readings in the absolute statistics but omit the unresolved pair.
        if ($elapsed > 0 && $candidate[$i] > 0) {
            $changes[] = 100 * ($candidate[$i] / $elapsed - 1);
        }
    }
    if (!$changes) {
        throw new RuntimeException('No measurable benchmark pairs');
    }
    $median = xidMedian($changes);
    return [
        'pairs' => count($changes), 'median_pct' => round($median, 4),
        'mad_pct' => round(xidMad($changes, $median), 4),
    ];
}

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

// Alternate AB/BA order within each workload. Each server measures only its
// ID loop. The serial client also measures transport and protocol handling.
function benchmarkXidRequests(array $senders): array
{
    $results = [];
    foreach ([['one', 1, 2000], ['batch', 1000, 200]] as [$mode, $count, $requests]) {
        $latencies = $generation = [];
        for ($i = -50; $i < $requests; ++$i) {
            foreach ($i % 2 ? array_reverse($senders) : $senders as $name => $send) {
                $start = hrtime(true);
                [$id, $elapsed] = $send($mode);
                $latency = hrtime(true) - $start;
                if (!preg_match('/\A[0-9a-v]{19}[0g]\z/', $id) || !is_int($elapsed) || $elapsed < 0) {
                    throw new RuntimeException('Invalid benchmark response');
                }
                if ($i >= 0) {
                    $latencies[$name][] = $latency;
                    $generation[$name][] = $elapsed / $count;
                }
            }
        }
        if (isset($senders['default'], $senders['container'])) {
            $results['paired_bench'][] = [
                'ids_per_request' => $count,
                'ns_per_id' => xidPairedChange($generation['container'], $generation['default']),
                'roundtrip' => xidPairedChange($latencies['container'], $latencies['default']),
            ];
        }
        foreach ($latencies as $name => $times) {
            sort($times);
            $generationMedian = xidMedian($generation[$name]);
            $latencyMedian = xidMedian($times);
            $results[$name][] = [
                'requests' => $requests,
                'ids_per_request' => $count,
                'ns_per_id_p50' => round($generationMedian, 2),
                'ns_per_id_mad' => round(xidMad($generation[$name], $generationMedian), 2),
                'roundtrip_us_p50' => round($latencyMedian / 1000, 2),
                'roundtrip_us_mad' => round(xidMad($times, $latencyMedian) / 1000, 2),
                'roundtrip_us_p95' => round($times[(int)ceil(0.95 * $requests) - 1] / 1000, 2),
                'requests_per_second' => round($requests * 1e9 / array_sum($times)),
            ];
        }
    }
    return $results;
}
