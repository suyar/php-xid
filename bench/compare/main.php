<?php

declare(strict_types=1);

use Xid\Id;

require_once __DIR__ . '/../resources/memory.php';
require_once __DIR__ . '/../../tests/bench.inc';

const SAMPLE = '9m4e2mr0ui3e8a215n4g';
const BATCH_SIZE = 256;
const GENERATION = ['generate', 'generateString'];
// The heap benchmark covers the two text conversions only.
const BATCH_CONVERSIONS = ['bytesToStrings', 'stringsToBytes'];
const BATCH_OPERATIONS = [...BATCH_CONVERSIONS, 'bytesToIds'];
const CONVERSIONS = ['bytesToString', 'stringToBytes', ...BATCH_CONVERSIONS];
const OPERATIONS = [
    ...GENERATION, 'encode', 'fromString', 'fromStringVaried', 'fromBytes', 'fromBytesVaried',
    ...CONVERSIONS, 'bytesToIds',
];

function conversionMode(): string
{
    if (!method_exists(Id::class, 'bytesToString') || !method_exists(Id::class, 'stringToBytes')) {
        return 'unsupported';
    }
    return method_exists(Id::class, 'bytesToStrings') && method_exists(Id::class, 'stringsToBytes')
        ? 'batch' : 'scalar';
}

function measurePhp(string $op, int $n, array $varied, array $variedBytes, string $packed, bool $batch): array
{
    if ($n <= 0) {
        throw new InvalidArgumentException('Expected a positive iteration count');
    }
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
        case 'bytesToString':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::bytesToString($variedBytes[$i & 255]);
            }
            break;
        case 'stringToBytes':
            for ($i = 0; $i < $n; ++$i) {
                $last = Id::stringToBytes($varied[$i & 255]);
            }
            break;
        case 'bytesToStrings':
            if ($batch) {
                for ($i = 0; $i < $n; ++$i) {
                    $last = Id::bytesToStrings($packed);
                }
            } else {
                // The scalar baseline must consume the same packed input.
                for ($i = 0; $i < $n; ++$i) {
                    $last = [];
                    for ($j = 0; $j < strlen($packed); $j += 12) {
                        $last[] = Id::bytesToString(substr($packed, $j, 12));
                    }
                }
            }
            break;
        case 'stringsToBytes':
            if ($batch) {
                for ($i = 0; $i < $n; ++$i) {
                    $last = Id::stringsToBytes($varied);
                }
            } else {
                for ($i = 0; $i < $n; ++$i) {
                    $last = '';
                    foreach ($varied as $text) {
                        $last .= Id::stringToBytes($text);
                    }
                }
            }
            break;
        case 'bytesToIds':
            if ($batch) {
                for ($i = 0; $i < $n; ++$i) {
                    $last = Id::bytesToIds($packed);
                }
            } else {
                // Keep the same packed input and materialize every ID on old builds.
                for ($i = 0; $i < $n; ++$i) {
                    $last = [];
                    for ($j = 0; $j < strlen($packed); $j += 12) {
                        $last[] = Id::fromBytes(substr($packed, $j, 12));
                    }
                }
            }
            break;
        default:
            throw new InvalidArgumentException("Unknown operation $op");
    }
    $ns = hrtime(true) - $start;
    // Validate the complete final batch outside timing. Keep the pipe response small.
    if ($op === 'bytesToStrings') {
        if ($last !== $varied) {
            throw new RuntimeException('Invalid text batch');
        }
        $last = $last[BATCH_SIZE - 1];
    } elseif ($op === 'stringsToBytes') {
        if ($last !== $packed) {
            throw new RuntimeException('Invalid binary batch');
        }
        $last = Id::fromBytes(substr($last, -12));
    } elseif ($op === 'bytesToIds') {
        if (!array_is_list($last) || count($last) !== BATCH_SIZE) {
            throw new RuntimeException('Invalid ID batch shape');
        }
        foreach ($last as $j => $value) {
            if (!$value instanceof Id || $value->bytes() !== $variedBytes[$j]) {
                throw new RuntimeException("Invalid ID at batch index $j");
            }
        }
        $last = $last[BATCH_SIZE - 1];
    } elseif ($op === 'stringToBytes') {
        $last = Id::fromBytes($last);
    }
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
    if (fprintf($worker['input'], "%s %d %s\n", $op, $n, SAMPLE) === false) {
        throw new RuntimeException("Could not request $op");
    }
    $line = fgets($worker['output']);
    if ($line === false || !preg_match('/^([0-9]+) ([0-9]+) ([0-9a-v]{19}[0g])$/D', trim($line), $fields)) {
        throw new RuntimeException("Worker failed during $op");
    }
    return [(int)$fields[1], (int)$fields[2], $fields[3]];
}

function summarizeWorkers(array $times, bool $firstCall = false): array
{
    foreach ($times as $lang => $samples) {
        $median = xidMedian($samples);
        $row[$lang] = [
            'median_ns' => round($median, 3), 'mad_ns' => round(xidMad($samples, $median), 3),
            'samples_ns' => $samples,
        ];
        if (!$firstCall) {
            $row[$lang]['ops_per_second'] = round(1e9 / $median);
        }
    }
    // Keep ratios of medians for existing consumers. Compare aligned rounds
    // separately to account for drift shared by workers in the same round.
    $comparisons = [
        'php' => ['baseline', 'reference', 'go'],
        'container' => ['php', 'go', 'baseline_container'],
        'baseline_container' => ['baseline'],
    ];
    foreach ($comparisons as $name => $controls) {
        foreach ($controls as $control) {
            if (isset($times[$name], $times[$control])) {
                $key = $name . '_over_' . $control;
                $row[$key] = round($row[$name]['median_ns'] / $row[$control]['median_ns'], 5);
                $row['paired'][$key] = xidPairedChange($times[$name], $times[$control]);
            }
        }
    }
    return $row;
}

function workerOrders(array $names): array
{
    $orders = [];
    for ($i = 0; $i < count($names); ++$i) {
        $orders[] = $names;
        if (count($names) > 2) {
            $orders[] = array_reverse($names);
        }
        $names[] = array_shift($names);
    }
    return $orders;
}

function measureFirstCalls(array $extensions, array $versions, bool $smoke): array
{
    require_once __DIR__ . '/../../tests/cli/identity.inc';
    $machines = ['default' => bin2hex(xidExpectedMachine(false)), 'container' => bin2hex(xidExpectedMachine(true))];
    $default = ['php'];
    $container = ['container'];
    if (isset($extensions['baseline'])) {
        $default[] = 'baseline';
        if (version_compare($versions['baseline'], '0.4.0', '>=')) {
            $extensions['baseline_container'] = $extensions['baseline'];
            $versions['baseline_container'] = $versions['baseline'];
            $container[] = 'baseline_container';
        }
    }
    $rounds = $smoke ? 2 : 20;
    for ($round = 0; $round < $rounds; ++$round) {
        // Keep versions adjacent within each mode and reverse every other
        // round. Swap the mode blocks every two rounds to balance positions.
        $order = $round % 4 >= 2 ? [...$container, ...$default] : [...$default, ...$container];
        if ($round % 2) {
            $order = array_reverse($order);
        }
        if (isset($extensions['reference'])) {
            $order = $round % 4 >= 2 ? ['reference', ...$order] : [...$order, 'reference'];
        }
        $orders[] = $order;
        foreach ($order as $name) {
            $identity = str_ends_with($name, 'container') ? 'container' : 'default';
            $worker = startWorker([
                PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', 'extension=' . $extensions[$name],
                __FILE__, '--first-call', $identity,
            ]);
            fclose($worker['input']);
            [$version, $mode, $machine, $ns] = fscanf($worker['output'], '%s %s %s %d');
            fclose($worker['output']);
            if (proc_close($worker['process']) !== 0 || $version !== $versions[$name]
                || $mode !== $identity || $machine !== $machines[$identity] || $ns <= 0) {
                throw new RuntimeException("Invalid $name first call in round $round");
            }
            $samples[$name][] = $ns;
        }
    }
    return [
        'rounds' => $rounds, 'orders' => $orders, 'baseline_container_xid' => $versions['baseline_container'] ?? null,
        'generateString' => summarizeWorkers($samples, true),
    ];
}

if (!extension_loaded('xid')) {
    throw new RuntimeException('Missing xid extension');
}
if (!isset($argv[1])) {
    throw new InvalidArgumentException('Use bench/compare/run.py or bench/compare/run.sh');
}
// The host configuration must not override either worker or the memory test.
foreach (['XID_MACHINE_ID', 'XID_CONTAINER_MODE'] as $key) {
    if (getenv($key, true) !== false && !putenv($key)) {
        throw new RuntimeException("Could not clear $key");
    }
}
if ($argv[1] === '--worker' || $argv[1] === '--first-call') {
    if ($argv[2] === 'container' && !putenv('XID_CONTAINER_MODE=1')) {
        throw new RuntimeException('Could not enable container mode');
    }
    $identity = getenv('XID_CONTAINER_MODE', true) === '1' ? 'container' : 'default';
}
// Dedicated processes time only the first xid API call. Startup, extension
// loading, environment setup, validation and pipe I/O are outside the timer.
if ($argv[1] === '--first-call') {
    $start = hrtime(true);
    $first = Id::generateString();
    $firstNs = hrtime(true) - $start;
    $id = Id::fromString($first);
    if ($firstNs <= 0 || (string)$id !== $first) {
        throw new RuntimeException('Invalid first call');
    }
    echo phpversion('xid'), ' ', $identity, ' ', bin2hex($id->machine()), ' ', $firstNs, PHP_EOL;
    exit;
}
for ($i = 0; $i < BATCH_SIZE; ++$i) {
    $variedBytes[$i] = substr(hash('sha256', (string)$i, true), 0, 12);
    $varied[$i] = (string)Id::fromBytes($variedBytes[$i]);
}
$packed = implode('', $variedBytes);

// All PHP builds run the same timed function in fresh CLI workers.
if ($argv[1] === '--worker') {
    $mode = conversionMode();
    $idMode = method_exists(Id::class, 'bytesToIds') ? 'batch' : 'scalar';
    echo phpversion('xid'), ' ', $mode, ' ', $identity, ' ', $idMode, PHP_EOL;
    fflush(STDOUT);
    while (($line = fgets(STDIN)) !== false) {
        [$op, $n] = sscanf($line, '%s %d');
        if ($op === 'quit') {
            break;
        }
        if (!is_string($op) || !is_int($n)) {
            throw new InvalidArgumentException('Expected an operation and iteration count');
        }
        $nativeBatch = ($op === 'bytesToIds' ? $idMode : $mode) === 'batch';
        echo implode(' ', measurePhp($op, $n, $varied, $variedBytes, $packed, $nativeBatch)), PHP_EOL;
        fflush(STDOUT);
    }
    exit;
}

if ($argc < 6 || $argc > 8 || !in_array($argv[4], ['', '--smoke', '--full'], true)) {
    throw new InvalidArgumentException('Use bench/compare/run.py or bench/compare/run.sh');
}
if (PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION !== $argv[1]) {
    throw new RuntimeException('Unexpected PHP version');
}
if (conversionMode() !== 'batch' || !method_exists(Id::class, 'bytesToIds')) {
    throw new RuntimeException('The current xid build must support batch text and ID conversions');
}
$smoke = $argv[4] === '--smoke';
$extensions = ['php' => $argv[5], 'container' => $argv[5]];
foreach ([6 => 'baseline', 7 => 'reference'] as $index => $name) {
    if (!empty($argv[$index])) {
        $extensions[$name] = $argv[$index];
    }
}
$warmup = $smoke ? 100 : 10000;
$iterations = $smoke ? 1000 : 200000;
$batchWarmup = (int)ceil($warmup / BATCH_SIZE);
$batchIterations = (int)ceil($iterations / BATCH_SIZE);
$modes = $idModes = ['go' => 'scalar'];
$groups = $smoke ? 1 : 5;
// Rotate both directions separately for the two sets of workers. Container
// mode affects generation only, so the codec runs once per implementation.
$names = [...array_keys($extensions), 'go'];
$generationOrders = workerOrders($names);
$codecOrders = workerOrders(array_values(array_diff($names, ['container'])));
$roundsPerGroup = $smoke ? 2 : count($generationOrders);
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
                PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', "extension=$path", __FILE__, '--worker', $lang,
            ]);
            [$version, $mode, $identity, $idMode] = fscanf($workers[$lang]['output'], '%s %s %s %s');
            if (!$version || !in_array($mode, ['batch', 'scalar', 'unsupported'], true)
                || !in_array($idMode, ['batch', 'scalar'], true)
                || ($identity !== ($lang === 'container' ? 'container' : 'default'))
                || (in_array($lang, ['php', 'container'], true)
                    && ($version !== phpversion('xid') || $mode !== 'batch' || $idMode !== 'batch'))) {
                throw new RuntimeException("Unexpected $lang extension version, mode or API");
            }
            $versions[$lang] = $version;
            if ($lang !== 'container') {
                $modes[$lang] = $mode;
                $idModes[$lang] = $idMode;
            }
        }

        // Exclude the first pass and continue the rotation across process groups.
        for ($round = 0; $round <= $roundsPerGroup; ++$round) {
            $index = $group * $roundsPerGroup + $round;
            foreach (OPERATIONS as $op) {
                $orders = in_array($op, GENERATION, true) ? $generationOrders : $codecOrders;
                $order = $orders[$index % count($orders)];
                $batch = in_array($op, BATCH_OPERATIONS, true);
                $conversion = in_array($op, CONVERSIONS, true);
                $n = $batch ? ($round ? $batchIterations : $batchWarmup) : ($round ? $iterations : $warmup);
                $ids = $batch ? $n * BATCH_SIZE : $n;
                $expected = $batch || $conversion || str_ends_with($op, 'Varied') ? $varied[($ids - 1) & 255] : SAMPLE;
                foreach ($order as $lang) {
                    if ($conversion && $modes[$lang] === 'unsupported') {
                        continue;
                    }
                    [$ns, $before, $last] = measureWorker($workers[$lang], $op, $n);
                    $valid = match ($op) {
                        'generate', 'generateString' => Id::fromString($last)->counter() === (($before + $n) & 0xffffff),
                        default => $last === $expected,
                    };
                    if (!$valid || $ns <= 0) {
                        throw new RuntimeException("Invalid $lang $op sample in group $group round $round ($ns ns, start $before, count $n)");
                    }
                    if ($round > 0) {
                        $samples[$op][$lang][] = $ns / $ids;
                    }
                }
            }
        }
    } finally {
        // Explicitly signal every child before waiting. Windows can inherit pipe handles.
        foreach ($workers as $worker) {
            @fwrite($worker['input'], "quit 0 -\n");
            fclose($worker['input']);
        }
        $failed = [];
        foreach ($workers as $name => $worker) {
            fclose($worker['output']);
            if (proc_close($worker['process']) !== 0) {
                $failed[] = $name;
            }
        }
        if ($failed) {
            throw new RuntimeException('Worker failure: ' . implode(', ', $failed));
        }
    }
}

foreach (OPERATIONS as $op) {
    $times = $samples[$op] ?? [];
    $conversion = in_array($op, CONVERSIONS, true);
    foreach ($modes as $lang => $mode) {
        $expected = $conversion && $mode === 'unsupported' ? 0 : $rounds;
        if (count($times[$lang] ?? []) !== $expected) {
            throw new RuntimeException("Unexpected number of $lang $op samples");
        }
    }
    if (in_array($op, GENERATION, true) && count($times['container'] ?? []) !== $rounds) {
        throw new RuntimeException("Unexpected number of container $op samples");
    }
    $results[$op] = summarizeWorkers($times);
}
echo json_encode([
    'php' => PHP_VERSION, 'zts' => (bool)PHP_ZTS, 'xid' => phpversion('xid'), 'container_xid' => $versions['container'],
    'baseline_xid' => $versions['baseline'] ?? null, 'reference_xid' => $versions['reference'] ?? null,
    'go' => $goVersion, 'go_xid' => $goXid,
    'os' => PHP_OS_FAMILY, 'arch' => php_uname('m'), 'cpu' => $argv[3] === '-' ? null : (int)$argv[3],
    'smoke' => $smoke, 'groups' => $groups, 'warmup' => $warmup, 'iterations' => $iterations, 'rounds' => $rounds,
    'batch_size' => BATCH_SIZE, 'batch_warmup' => $batchWarmup, 'batch_iterations' => $batchIterations,
    'conversion_modes' => $modes, 'bytes_to_ids_modes' => $idModes,
    'first_call' => measureFirstCalls($extensions, $versions, $smoke),
    'memory' => measureMemory($argv[5], $argv[2], $smoke),
    'operations' => $results,
], JSON_THROW_ON_ERROR) . PHP_EOL;
