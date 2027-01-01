<?php

declare(strict_types=1);

require __DIR__ . '/counter.php';

if (PHP_SAPI !== 'cli' || PHP_INT_SIZE !== 8 || !extension_loaded('apcu') || !apcu_enabled()) {
    throw new RuntimeException('Run with 64-bit PHP CLI, APCu and -d apc.enable_cli=1');
}
printf("PHP %s %s APCu %s\n", PHP_VERSION, PHP_ZTS ? 'ZTS' : 'NTS', phpversion('apcu'));

function checkCounter(string $prefix, string $key): void
{
    $seed = 0xfffffe;
    $local = new CounterProbe($prefix, $seed);
    $cached = new CounterProbe($prefix, $seed, $key);

    foreach ([0xffffff, 0, 1] as $n) {
        if ($n === 0) {
            // A second instance should reuse the cached counter, ignoring its proposed seed.
            $cached = new CounterProbe($prefix, 123, $key);
        }
        $start = time();
        $ids = [$local->next(), $cached->next()];
        $end = time();
        $tail = $prefix . substr(pack('N', $n), 1);
        $expected = [encodePhp(pack('N', $start) . $tail), encodePhp(pack('N', $end) . $tail)];
        foreach ($ids as $id) {
            if (!in_array($id, $expected, true)) {
                throw new RuntimeException("Counter mismatch at $n");
            }
        }
    }

    if (!apcu_delete($key)) {
        throw new RuntimeException('Could not delete test key');
    }
    try {
        $cached->next();
        throw new LogicException('Issued an ID after cache loss');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'APCu counter lost' || apcu_fetch($key) !== 1) {
            throw $e;
        }
    }
    echo "Counter reuse, 24-bit wrap and missing-key rejection passed.\n";
}

function measureGeneration(CounterProbe $generator, int $count): float
{
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $last = $generator->next();
    }
    $elapsed = hrtime(true) - $start;
    if (strlen($last) !== 20) {
        throw new RuntimeException('Invalid result');
    }
    return $elapsed / $count;
}

function benchmarkCounters(string $prefix, string $key): void
{
    $seed = random_int(0, 0xffffff);
    $generators = [
        'local' => new CounterProbe($prefix, $seed),
        'APCu' => new CounterProbe($prefix, $seed, $key),
    ];
    foreach ($generators as $generator) {
        measureGeneration($generator, 50000);
    }
    for ($round = 0; $round < 12; ++$round) {
        foreach ($generators as $name => $generator) {
            $samples[$name][] = measureGeneration($generator, 200000);
        }
        $generators = array_reverse($generators, true);
    }
    foreach ($samples as $name => $times) {
        sort($times);
        printf("%s median %.2f ns/ID\n", $name, ($times[5] + $times[6]) / 2);
    }
}

$prefix = "\x60\xf4\x86" . pack('n', getmypid());
$key = 'xid.probe.' . bin2hex($prefix) . '.' . bin2hex(random_bytes(4));
try {
    checkCounter($prefix, $key);
    if (($argv[1] ?? '') === '--bench') {
        benchmarkCounters($prefix, $key . '.bench');
    }
} finally {
    apcu_delete([$key, $key . '.bench']);
}
