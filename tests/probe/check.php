<?php

declare(strict_types=1);

require __DIR__ . '/encode.php';

printf("PHP %s %s %d-bit\n", PHP_VERSION, PHP_ZTS ? 'ZTS' : 'NTS', PHP_INT_SIZE * 8);
if (!extension_loaded('xid_probe') || !str_starts_with(PHP_VERSION . '.', $argv[1] . '.')) {
    throw new RuntimeException('Wrong PHP version or missing probe extension');
}

foreach (['encodePhp', 'xid_probe'] as $encode) {
    foreach ([0, 11, 13, 20] as $length) {
        try {
            $encode(str_repeat("\0", $length));
            throw new RuntimeException("$encode accepted $length bytes");
        } catch (ValueError) {
            // Both probes must reject invalid lengths.
        }
    }
}

$inputs = [];
while (($line = fgets(STDIN)) !== false) {
    [$hex, $expected] = explode(' ', rtrim($line, "\r\n"));
    $raw = hex2bin($hex);
    foreach (['encodePhp', 'xid_probe'] as $encode) {
        $actual = $encode($raw);
        if ($actual !== $expected) {
            throw new RuntimeException("$encode($hex) returned $actual, Go returned $expected");
        }
    }
    $inputs[] = $raw;
}
if (count($inputs) !== 4096) {
    throw new RuntimeException('Incomplete Go fixture stream');
}
echo "Both encoders passed 4096 Go vectors and 4 invalid lengths each.\n";

if (($argv[2] ?? '') === '--bench') {
    require __DIR__ . '/bench.php';
    benchmark($inputs);
}
