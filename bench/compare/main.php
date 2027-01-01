<?php

declare(strict_types=1);

use Xid\Id;

const SAMPLE = '9m4e2mr0ui3e8a215n4g';
const OPERATIONS = ['generate', 'generateString', 'encode', 'fromString', 'fromStringVaried', 'fromBytes', 'fromBytesVaried'];

function measurePhp(string $op, int $n, array $varied, array $variedBytes): array
{
    $sample = SAMPLE;
    $id = Id::fromString($sample);
    $raw = $id->bytes();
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
                $last = Id::fromString($sample);
            }
            break;
        case 'fromStringVaried':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::fromString($varied[$i & 255]);
            }
            break;
        case 'fromBytes':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::fromBytes($raw);
            }
            break;
        case 'fromBytesVaried':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::fromBytes($variedBytes[$i & 255]);
            }
            break;
    }
    $ns = hrtime(true) - $start;
    return [$ns, $before, (string)$last];
}

function startWorker(array $command): array
{
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Could not start $command[0]");
    }
    return ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1]];
}

function measureWorker(array $worker, string $op, int $n): array
{
    fprintf($worker['input'], "%s %d %s\n", $op, $n, SAMPLE);
    $line = fgets($worker['output']);
    if ($line === false) {
        throw new RuntimeException("Worker failed during $op");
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

if (!extension_loaded('xid')) {
    throw new RuntimeException('Missing xid extension');
}
for ($i = 0; $i < 256; ++$i) {
    $variedBytes[$i] = substr(hash('sha256', (string)$i, true), 0, 12);
    $varied[$i] = (string)Id::fromBytes($variedBytes[$i]);
}

// All PHP builds run the same timed function in fresh CLI workers.
if ($argv[1] === '--worker') {
    echo phpversion('xid'), PHP_EOL;
    fflush(STDOUT);
    while ($line = fgets(STDIN)) {
        [$op, $n] = sscanf($line, '%s %d');
        if ($op === 'quit') {
            break;
        }
        echo implode(' ', measurePhp($op, $n, $varied, $variedBytes)), PHP_EOL;
        fflush(STDOUT);
    }
    exit;
}

if (PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION !== $argv[1]) {
    throw new RuntimeException('Unexpected PHP version');
}
$smoke = ($argv[4] ?? '') === '--smoke';
$extensions = ['php' => $argv[5]];
foreach ([6 => 'baseline', 7 => 'reference'] as $index => $name) {
    if (!empty($argv[$index])) {
        $extensions[$name] = $argv[$index];
    }
}
$warmup = $smoke ? 100 : 10000;
$iterations = $smoke ? 1000 : 200000;
$groups = $smoke ? 1 : 5;
// Rotate the starting position and run both directions. Each implementation
// occupies every position equally often, including when a comparison is omitted.
$names = [...array_keys($extensions), 'go'];
$orders = [];
for ($i = 0; $i < count($names); ++$i) {
    $orders[] = $names;
    if (count($names) > 2) {
        $orders[] = array_reverse($names);
    }
    $names[] = array_shift($names);
}
$roundsPerGroup = $smoke ? 2 : count($orders);
$rounds = $groups * $roundsPerGroup;

// Restart all implementations together. This limits the influence of
// any one process's memory layout or startup state on a small timing delta.
for ($group = 0; $group < $groups; ++$group) {
    $workers = [];
    try {
        $workers['go'] = startWorker([$argv[2]]);
        [$goVersion, $goXid] = fscanf($workers['go']['output'], '%s %s');
        if ($goXid !== 'v1.6.0') {
            throw new RuntimeException('Expected rs/xid v1.6.0');
        }
        foreach ($group % 2 ? array_reverse($extensions) : $extensions as $lang => $path) {
            $workers[$lang] = startWorker([
                PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', "extension=$path", __FILE__, '--worker',
            ]);
            $version = trim((string)fgets($workers[$lang]['output']));
            if ($version === '' || ($lang === 'php' && $version !== phpversion('xid'))) {
                throw new RuntimeException("Unexpected $lang extension version '$version'");
            }
            $versions[$lang] = $version;
        }

        // Exclude the first pass, then balance every position across the measured rounds.
        for ($round = 0; $round <= $roundsPerGroup; ++$round) {
            $n = $round === 0 ? $warmup : $iterations;
            $order = $orders[$round % count($orders)];
            foreach (OPERATIONS as $op) {
                foreach ($order as $lang) {
                    [$ns, $before, $last] = measureWorker($workers[$lang], $op, $n);
                    $valid = match ($op) {
                        'generate', 'generateString' => Id::fromString($last)->counter() === (($before + $n) & 0xffffff),
                        'fromStringVaried', 'fromBytesVaried' => $last === $varied[($n - 1) & 255],
                        default => $last === SAMPLE,
                    };
                    if (!$valid || $ns <= 0) {
                        throw new RuntimeException("Invalid $lang $op sample in group $group round $round ($ns ns, start $before, count $n)");
                    }
                    if ($round > 0) {
                        $samples[$op][$lang][] = $ns / $n;
                    }
                }
            }
        }
    } finally {
        // Explicitly signal every child before waiting. Windows can inherit pipe handles.
        foreach ($workers as $worker) {
            fwrite($worker['input'], "quit 0 -\n");
            fclose($worker['input']);
        }
        foreach ($workers as $name => $worker) {
            fclose($worker['output']);
            if (proc_close($worker['process']) !== 0) {
                throw new RuntimeException("$name process failed");
            }
        }
    }
}

foreach ($samples as $op => $times) {
    $row = array_map('summarize', $times);
    foreach ($times as $lang => $_) {
        if ($lang !== 'php') {
            $row["php_over_$lang"] = round($row['php']['median_ns'] / $row[$lang]['median_ns'], 5);
        }
    }
    $results[$op] = $row;
}
echo json_encode([
    'php' => PHP_VERSION, 'zts' => (bool)PHP_ZTS, 'xid' => phpversion('xid'),
    'baseline_xid' => $versions['baseline'] ?? null, 'reference_xid' => $versions['reference'] ?? null,
    'go' => $goVersion, 'go_xid' => $goXid,
    'os' => PHP_OS_FAMILY, 'arch' => php_uname('m'), 'cpu' => $argv[3] === '-' ? null : (int)$argv[3],
    'smoke' => $smoke, 'groups' => $groups, 'warmup' => $warmup, 'iterations' => $iterations, 'rounds' => $rounds,
    'operations' => $results,
], JSON_THROW_ON_ERROR) . PHP_EOL;
