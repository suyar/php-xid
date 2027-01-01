<?php

declare(strict_types=1);

use Xid\Id;

const SAMPLE = '9m4e2mr0ui3e8a215n4g';
const OPERATIONS = ['generate', 'generateString', 'encode', 'fromString'];

function measurePhp(string $op, int $n): array
{
    $id = Id::fromString(SAMPLE);
    $before = Id::generate()->counter();
    $start = hrtime(true);
    switch ($op) {
        case 'generate':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::generate();
            }
            break;
        case 'generateString':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::generateString();
            }
            break;
        case 'encode':
            for ($i = 0; $i < $n; ++$i) {
                $last = (string)$id;
            }
            break;
        case 'fromString':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::fromString(SAMPLE);
            }
            break;
    }
    $ns = hrtime(true) - $start;
    return [$ns, $before, (string)$last];
}

function measureGo(array $pipes, string $op, int $n): array
{
    fprintf($pipes[0], "%s %d %s\n", $op, $n, SAMPLE);
    $line = fgets($pipes[1]);
    if ($line === false) {
        throw new RuntimeException("Go failed during $op");
    }
    return sscanf($line, '%d %d %s');
}

function summarize(array $times): array
{
    $sorted = $times;
    sort($sorted);
    $mid = intdiv(count($sorted), 2);
    $median = ($sorted[$mid - 1] + $sorted[$mid]) / 2;
    return [
        'median_ns' => round($median, 3),
        'ops_per_second' => round(1e9 / $median),
        'samples_ns' => $times,
    ];
}

if (PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION !== $argv[1] || !extension_loaded('xid')) {
    throw new RuntimeException('Unexpected PHP version or missing xid extension');
}
$smoke = ($argv[4] ?? '') === '--smoke';
$warmup = $smoke ? 100 : 10000;
$iterations = $smoke ? 1000 : 200000;
$rounds = $smoke ? 2 : 10;

$go = proc_open([$argv[2]], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
if (!is_resource($go)) {
    throw new RuntimeException('Could not start the Go benchmark');
}
[$goVersion, $goXid] = fscanf($pipes[1], '%s %s');
if ($goXid !== 'v1.6.0') {
    throw new RuntimeException('Expected rs/xid v1.6.0');
}

// Warm up both processes, then alternate the first language in each pair.
for ($round = 0; $round <= $rounds; ++$round) {
    $n = $round === 0 ? $warmup : $iterations;
    $order = $round % 2 ? ['php', 'go'] : ['go', 'php'];
    foreach (OPERATIONS as $op) {
        foreach ($order as $lang) {
            [$ns, $before, $last] = $lang === 'php' ? measurePhp($op, $n) : measureGo($pipes, $op, $n);
            $valid = match ($op) {
                'generate', 'generateString' => Id::fromString($last)->counter() === (($before + $n) & 0xffffff),
                'encode', 'fromString' => $last === SAMPLE,
            };
            if (!$valid) {
                throw new RuntimeException("Invalid $lang $op result in round $round (start $before, count $n)");
            }
            if ($ns <= 0) {
                throw new RuntimeException("Nonpositive $lang $op duration in round $round ($ns ns)");
            }
            if ($round > 0) {
                $samples[$op][$lang][] = $ns / $n;
            }
        }
    }
}
fclose($pipes[0]);
fclose($pipes[1]);
if (proc_close($go) !== 0) {
    throw new RuntimeException('Go process failed');
}

foreach ($samples as $op => $times) {
    $php = summarize($times['php']);
    $go = summarize($times['go']);
    $results[$op] = [
        'php' => $php, 'go' => $go,
        'php_over_go' => round($php['median_ns'] / $go['median_ns'], 3),
    ];
}
echo json_encode([
    'php' => PHP_VERSION, 'zts' => (bool)PHP_ZTS, 'xid' => phpversion('xid'),
    'go' => $goVersion, 'go_xid' => $goXid,
    'os' => PHP_OS_FAMILY, 'arch' => php_uname('m'), 'cpu' => $argv[3] === '-' ? null : (int)$argv[3],
    'smoke' => $smoke, 'warmup' => $warmup, 'iterations' => $iterations, 'rounds' => $rounds,
    'operations' => $results,
], JSON_THROW_ON_ERROR) . PHP_EOL;
