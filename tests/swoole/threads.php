<?php

declare(strict_types=1);

use Swoole\Thread;
use Swoole\Thread\Barrier;
use Swoole\Thread\Map;
use Xid\Id;

const THREADS = 4;
const COUNT_PER_THREAD = 10000;
const FIXED_TIME = 1700000000;
const BENCH_IDS_PER_THREAD = 200000;

if (!Thread::getInfo()['is_main_thread']) {
    [$index, $barrier, $results, $op] = Thread::getArguments();
    if ($op !== '') {
        $barrier->wait();
        $start = hrtime(true);
        if ($op === 'generate') {
            for ($i = 0; $i < BENCH_IDS_PER_THREAD; ++$i) {
                $last = Id::generate();
            }
        } else {
            for ($i = 0; $i < BENCH_IDS_PER_THREAD; ++$i) {
                $last = Id::generateString();
            }
        }
        $stop = hrtime(true);
        $barrier->wait(); // Publish only after every worker has stopped timing.
        $results[$index] = json_encode(['Start' => $start, 'Stop' => $stop, 'Text' => (string)$last], JSON_THROW_ON_ERROR);
        return;
    }
    $barrier->wait(); // Race the first initialization, as well as subsequent increments.
    $ids = '';
    for ($i = 0; $i < COUNT_PER_THREAD; ++$i) {
        $ids .= Id::generateString(FIXED_TIME);
    }
    $results[$index] = $ids;
    return;
}

function runThreads(string $op = '', int $workers = THREADS): array
{
    $barrier = new Barrier($workers + ($op === '' ? 0 : 1));
    $results = new Map();
    for ($i = 0; $i < $workers; ++$i) {
        $threads[] = new Thread(__FILE__, $i, $barrier, $results, $op);
    }
    if ($op !== '') {
        $barrier->wait();
        $barrier->wait();
    }
    foreach ($threads as $thread) {
        if (!$thread->join() || $thread->getExitStatus() !== 0) {
            throw new RuntimeException('Swoole thread failed');
        }
    }
    if (count($results) !== $workers) {
        throw new RuntimeException('Missing thread result');
    }
    return $op === '' ? $results->values() :
        array_map(fn (string $v) => json_decode($v, true, flags: JSON_THROW_ON_ERROR), $results->values());
}

if (!PHP_ZTS || !str_starts_with(PHP_VERSION, $argv[1] . '.') || swoole_version() !== $argv[2]) {
    throw new RuntimeException('Wrong ZTS runtime');
}

require __DIR__ . '/../cli/identity.inc';
$container = getenv('XID_CONTAINER_MODE', true) === '1';
$machine = xidExpectedMachine($container);
$counters = [];
foreach (runThreads() as $result) {
    if (!is_string($result) || strlen($result) !== COUNT_PER_THREAD * 20) {
        throw new RuntimeException('Incomplete Swoole thread output');
    }
    foreach (str_split($result, 20) as $text) {
        $id = Id::fromString($text);
        $prefix ??= substr($id->bytes(), 4, 5);
        if ($id->timestamp() !== FIXED_TIME || $id->machine() !== $machine || substr($id->bytes(), 4, 5) !== $prefix) {
            throw new RuntimeException('Worker threads must share one machine and PID');
        }
        $counters[$id->counter()] = true;
    }
}
$next = Id::generate()->counter();
for ($i = 1; $i <= THREADS * COUNT_PER_THREAD; ++$i) {
    if (!isset($counters[($next - $i) & 0xffffff])) {
        throw new RuntimeException('Missing or repeated counter across threads');
    }
}

require __DIR__ . '/../../bench/resources/parallel.php';
$parallel = compareParallel($argv[3], BENCH_IDS_PER_THREAD);
$bench = $parallel['operations']['generateString'][THREADS]['php'];
echo json_encode([
    'sapi' => 'swoole-thread', 'php' => PHP_VERSION, 'swoole' => swoole_version(),
    'container_mode' => $container,
    'xid' => phpversion('xid'), 'threads' => THREADS, 'checked_ids' => count($counters),
    'bench' => [
        'rounds' => $parallel['rounds'], 'ids_per_thread' => BENCH_IDS_PER_THREAD,
        'wall_ns_p50' => $bench['wall_ns_p50'], 'ids_per_second' => $bench['ids_per_second'],
    ],
    'parallel' => $parallel,
], JSON_THROW_ON_ERROR), PHP_EOL;
