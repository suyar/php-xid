<?php

declare(strict_types=1);

use Xid\Id;

if (!extension_loaded('xid')) {
    throw new RuntimeException('Load the xid extension before benchmarking');
}

function measure(string $operation, int $count): float
{
    $id = Id::generate();
    $text = (string)$id;
    $raw = $id->bytes();
    $start = hrtime(true);
    switch ($operation) {
        case 'generate':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::generate();
            }
            break;
        case 'generateString':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::generateString();
            }
            break;
        case 'encode':
            for ($i = 0; $i < $count; ++$i) {
                $last = (string)$id;
            }
            break;
        case 'fromString':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::fromString($text);
            }
            break;
        case 'fromBytes':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::fromBytes($raw);
            }
            break;
        case 'reject':
            for ($i = 0; $i < $count; ++$i) {
                try {
                    Id::fromString('c6e52g2mrqcjl44hf179');
                    throw new RuntimeException('Accepted invalid text');
                } catch (ValueError $error) {
                    $last = $error;
                }
            }
            break;
    }
    $elapsed = hrtime(true) - $start;
    if (!isset($last)) {
        throw new RuntimeException('Empty benchmark');
    }
    return $elapsed / $count;
}

$ops = ['generate', 'generateString', 'encode', 'fromString', 'fromBytes', 'reject'];
foreach ($ops as $op) {
    measure($op, 10000);
}
for ($round = 0; $round < 7; ++$round) {
    foreach ($ops as $op) {
        $samples[$op][] = measure($op, 100000);
    }
    $ops = array_reverse($ops);
}
$results = [];
foreach ($samples as $op => $times) {
    sort($times);
    $results[$op] = ['median_ns' => round($times[3], 2), 'ops_per_second' => round(1e9 / $times[3])];
}
echo json_encode([
    'php' => PHP_VERSION, 'zts' => (bool)PHP_ZTS, 'xid' => phpversion('xid'),
    'iterations' => 100000, 'rounds' => 7, 'peak_bytes' => memory_get_peak_usage(),
    'operations' => $results,
], JSON_THROW_ON_ERROR) . PHP_EOL;
