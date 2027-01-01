<?php

declare(strict_types=1);

use Xid\Id;

// Verify the counter span and the final ID of every worker outside the timer.
// The last global counter must be the last ID of one of the workers.
function parallelWallTime(array $sample, int $workers, int $count): int
{
    [$before, $after, $windows] = $sample;
    if (count($windows) !== $workers || $after !== (($before + $count + 1) & 0xffffff)) {
        throw new RuntimeException('Wrong worker count or parallel generation count');
    }
    $seen = [];
    foreach ($windows as $window) {
        $id = Id::fromString($window['Text']);
        $offset = ($id->counter() - $before) & 0xffffff;
        if ($offset < 1 || $offset > $count || isset($seen[$offset]) || $window['Stop'] <= $window['Start']) {
            throw new RuntimeException('Invalid final counter or timing from a worker');
        }
        $seen[$offset] = true;
    }
    if (!isset($seen[$count])) {
        throw new RuntimeException('Missing final parallel ID');
    }
    return max(array_column($windows, 'Stop')) - min(array_column($windows, 'Start'));
}

function compareParallel(string $go, int $iterations): array
{
    $process = proc_open([$go], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch Go parallel benchmark');
    }
    $rounds = 6;
    try {
        [$version, $module] = fscanf($pipes[1], '%s %s');
        if ($module !== 'v1.6.0') {
            throw new RuntimeException('Expected rs/xid v1.6.0');
        }
        foreach (['generate', 'generateString'] as $op) {
            foreach ([1, 2, 4] as $workers) {
                $times = [];
                $count = $workers * $iterations;
                // One warmup pair, then each implementation goes first equally often.
                for ($round = 0; $round <= $rounds; ++$round) {
                    foreach ($round % 2 ? ['php', 'go'] : ['go', 'php'] as $lang) {
                        if ($lang === 'php') {
                            $before = Id::generate()->counter();
                            $windows = runThreads($op, $workers);
                            $sample = [$before, Id::generate()->counter(), $windows];
                        } else {
                            fprintf($pipes[0], "%s %d %d\n", $op, $workers, $iterations);
                            $sample = json_decode((string)fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
                        }
                        $ns = parallelWallTime($sample, $workers, $count);
                        if ($round > 0) {
                            $times[$lang][] = $ns;
                        }
                    }
                }
                foreach ($times as $lang => $values) {
                    $sorted = $values;
                    sort($sorted);
                    $mid = intdiv($rounds, 2);
                    $median = ($sorted[$mid - 1] + $sorted[$mid]) / 2;
                    $results[$op][$workers][$lang] = [
                        'wall_ns_p50' => $median, 'ids_per_second' => round($count * 1e9 / $median),
                        'samples_wall_ns' => $values,
                    ];
                }
            }
        }
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Go parallel benchmark failed');
        }
    }
    preg_match('/^Cpus_allowed_list:\s*(\S+)/m', file_get_contents('/proc/self/status'), $cpu);
    return [
        'go' => $version, 'go_xid' => $module, 'cpu_affinity' => $cpu[1],
        'cpu_max' => is_file('/sys/fs/cgroup/cpu.max') ? trim(file_get_contents('/sys/fs/cgroup/cpu.max')) : null,
        'warmup_rounds' => 1, 'rounds' => $rounds, 'ids_per_worker' => $iterations, 'operations' => $results,
    ];
}
