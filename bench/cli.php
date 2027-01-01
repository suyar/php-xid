<?php

declare(strict_types=1);

use Xid\Id;

if (!extension_loaded('xid')) {
    throw new RuntimeException('Load the xid extension before benchmarking');
}

function measure(string $operation, int $count): float
{
    // Use the same rs/xid test vector for direct and object-based conversions.
    $text = '9m4e2mr0ui3e8a215n4g';
    $raw = "\x4d\x88\xe1\x5b\x60\xf4\x86\xe4\x28\x41\x2d\xc9";
    $id = Id::fromString($text);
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
        case 'bytesToString':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::bytesToString($raw);
            }
            break;
        case 'bytesToStringViaId':
            for ($i = 0; $i < $count; ++$i) {
                $last = (string)Id::fromBytes($raw);
            }
            break;
        case 'stringToBytes':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::stringToBytes($text);
            }
            break;
        case 'stringToBytesViaId':
            for ($i = 0; $i < $count; ++$i) {
                $last = Id::fromString($text)->bytes();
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
    $expected = match ($operation) {
        'bytesToString', 'bytesToStringViaId' => $text,
        'stringToBytes', 'stringToBytesViaId' => $raw,
        default => null,
    };
    if ($expected !== null && $last !== $expected) {
        throw new RuntimeException("Incorrect result for $operation");
    }
    return $elapsed / $count;
}

$ops = [
    'generate', 'generateString', 'encode', 'fromString', 'fromBytes', 'reject',
    'bytesToString', 'bytesToStringViaId', 'stringToBytes', 'stringToBytesViaId',
];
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
