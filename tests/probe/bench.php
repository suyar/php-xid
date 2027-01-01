<?php

declare(strict_types=1);

// Call each function directly. Keep input generation and verification outside the timer.
function measure(bool $native, array $inputs, int $count): float
{
    $mask = count($inputs) - 1;
    $start = hrtime(true);
    if ($native) {
        for ($i = 0; $i < $count; ++$i) {
            $last = xid_probe($inputs[$i & $mask]);
        }
    } else {
        for ($i = 0; $i < $count; ++$i) {
            $last = encodePhp($inputs[$i & $mask]);
        }
    }
    $elapsed = hrtime(true) - $start;
    if ($last !== encodePhp($inputs[($count - 1) & $mask])) {
        throw new RuntimeException('Benchmark output mismatch');
    }
    return $elapsed / $count;
}

function benchmark(array $inputs): void
{
    measure(false, $inputs, 50000);
    measure(true, $inputs, 50000);
    for ($round = 0; $round < 10; ++$round) {
        foreach ($round % 2 ? [true, false] : [false, true] as $native) {
            $samples[$native ? 'C' : 'PHP'][] = measure($native, $inputs, 200000);
        }
    }
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%s median %.2f ns/op\n", $name, ($times[4] + $times[5]) / 2);
    }
}
