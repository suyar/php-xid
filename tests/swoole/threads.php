<?php

declare(strict_types=1);

use Swoole\Thread;
use Swoole\Thread\Barrier;
use Swoole\Thread\Map;
use Xid\Id;

const THREADS = 4;
const COUNT_PER_THREAD = 10000;
const FIXED_TIME = 1700000000;
const BENCH_ROUNDS = 5;
const BENCH_IDS_PER_THREAD = 200000;

if (!Thread::getInfo()['is_main_thread']) {
    [$index, $barrier, $results, $benchmark] = Thread::getArguments();
    if ($benchmark) {
        $times = [];
        for ($round = 0; $round <= BENCH_ROUNDS; ++$round) {
            $barrier->wait();
            $start = hrtime(true);
            for ($i = 0; $i < BENCH_IDS_PER_THREAD; ++$i) {
                $last = Id::generateString();
            }
            $stop = hrtime(true);
            if ($round > 0) { // Discard the warmup.
                $times[] = [$start, $stop];
            }
        }
        $barrier->wait(); // Publish only after every worker has stopped timing.
        $results[$index] = json_encode($times, JSON_THROW_ON_ERROR);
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

function runThreads(bool $benchmark): array
{
    $barrier = new Barrier(THREADS);
    $results = new Map();
    for ($i = 0; $i < THREADS; ++$i) {
        $threads[] = new Thread(__FILE__, $i, $barrier, $results, $benchmark);
    }
    foreach ($threads as $thread) {
        if (!$thread->join() || $thread->getExitStatus() !== 0) {
            throw new RuntimeException('Swoole thread failed');
        }
    }
    if (count($results) !== THREADS) {
        throw new RuntimeException('Missing thread result');
    }
    return $results->values();
}

if (!PHP_ZTS || !str_starts_with(PHP_VERSION, $argv[1] . '.') || swoole_version() !== $argv[2]) {
    throw new RuntimeException('Wrong ZTS runtime');
}

$counters = [];
foreach (runThreads(false) as $result) {
    if (!is_string($result) || strlen($result) !== COUNT_PER_THREAD * 20) {
        throw new RuntimeException('Incomplete Swoole thread output');
    }
    foreach (str_split($result, 20) as $text) {
        $id = Id::fromString($text);
        $prefix ??= substr($id->bytes(), 4, 5);
        if ($id->timestamp() !== FIXED_TIME || substr($id->bytes(), 4, 5) !== $prefix) {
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

$times = [];
foreach (runThreads(true) as $timings) {
    $times[] = json_decode($timings, true, flags: JSON_THROW_ON_ERROR);
}
$count = THREADS * BENCH_IDS_PER_THREAD;
if (Id::generate()->counter() !== (($next + 1 + $count * (BENCH_ROUNDS + 1)) & 0xffffff)) {
    throw new RuntimeException('Unexpected counter after parallel generation');
}
for ($round = 0; $round < BENCH_ROUNDS; ++$round) {
    $windows = array_column($times, $round);
    $elapsed[] = max(array_column($windows, 1)) - min(array_column($windows, 0));
}
sort($elapsed);
$median = $elapsed[intdiv(BENCH_ROUNDS, 2)];

echo json_encode([
    'sapi' => 'swoole-thread', 'php' => PHP_VERSION, 'swoole' => swoole_version(),
    'xid' => phpversion('xid'), 'threads' => THREADS, 'checked_ids' => count($counters),
    'bench' => [
        'rounds' => BENCH_ROUNDS, 'ids_per_thread' => BENCH_IDS_PER_THREAD,
        'wall_ns_p50' => $median, 'ids_per_second' => round($count * 1e9 / $median),
    ],
], JSON_THROW_ON_ERROR), PHP_EOL;
