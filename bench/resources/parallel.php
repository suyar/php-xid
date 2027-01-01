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

function parallelStats(array $values, int $count): array
{
    $median = xidMedian($values);
    return [
        'wall_ns_p50' => $median, 'wall_ns_mad' => xidMad($values, $median),
        'ids_per_second' => round($count * 1e9 / $median), 'samples_wall_ns' => $values,
    ];
}

function compareParallel(string $go, array $php, int $iterations, bool $paired): array
{
    $variants = $paired ? ['default' => false, 'container' => true]
        : ['php' => getenv('XID_CONTAINER_MODE', true) === '1'];
    // Six permutations give each participant two turns in every position.
    // Both PHP modes share one Go observation from the same round.
    $orders = $paired ? [
        ['default', 'container', 'go'], ['go', 'container', 'default'],
        ['default', 'go', 'container'], ['container', 'go', 'default'],
        ['go', 'default', 'container'], ['container', 'default', 'go'],
    ] : [['php', 'go'], ['go', 'php']];
    $rounds = 6;
    $processes = [];
    try {
        foreach (['go' => null] + $variants as $name => $container) {
            $env = $name === 'go' ? null : ['XID_CONTAINER_MODE' => (string)(int)$container] + getenv();
            $process = proc_open($name === 'go' ? [$go] : $php, [['pipe', 'r'], ['pipe', 'w'], STDERR], $io, null, $env);
            if (!is_resource($process)) {
                throw new RuntimeException("Could not launch $name parallel benchmark");
            }
            $processes[$name] = $process;
            $pipes[$name] = $io;
            if ($name === 'go') {
                [$version, $module] = fscanf($io[1], '%s %s');
                if ($module !== 'v1.6.0') {
                    throw new RuntimeException('Expected rs/xid v1.6.0');
                }
            } else {
                $reports[$name] = json_decode((string)fgets($io[1]), true, flags: JSON_THROW_ON_ERROR);
                if ($reports[$name]['container_mode'] !== $container) {
                    throw new RuntimeException("Unexpected $name container mode");
                }
            }
        }
        preg_match('/^Cpus_allowed_list:\s*(\S+)/m', file_get_contents('/proc/self/status'), $cpu);
        foreach ($variants as $name => $_) {
            $reports[$name]['parallel'] = [
                'go' => $version, 'go_xid' => $module, 'cpu_affinity' => $cpu[1],
                'cpu_max' => is_file('/sys/fs/cgroup/cpu.max') ? trim(file_get_contents('/sys/fs/cgroup/cpu.max')) : null,
                'warmup_rounds' => 1, 'rounds' => $rounds, 'ids_per_worker' => $iterations,
            ];
        }
        foreach (['generate', 'generateString'] as $op) {
            foreach ([1, 2, 4] as $workers) {
                $times = [];
                $count = $workers * $iterations;
                for ($round = -1; $round < $rounds; ++$round) {
                    foreach ($orders[($round + $rounds) % count($orders)] as $lang) {
                        fprintf($pipes[$lang][0], "%s %d %d\n", $op, $workers, $iterations);
                        $sample = json_decode((string)fgets($pipes[$lang][1]), true, flags: JSON_THROW_ON_ERROR);
                        $ns = parallelWallTime($sample, $workers, $count);
                        if ($round >= 0) {
                            $times[$lang][] = $ns;
                        }
                    }
                }
                foreach ($variants as $name => $_) {
                    $reports[$name]['parallel']['operations'][$op][$workers] = [
                        'php' => parallelStats($times[$name], $count),
                        'go' => parallelStats($times['go'], $count),
                        'paired_php_over_go' => xidPairedChange($times[$name], $times['go']),
                    ];
                    if ($paired) {
                        $reports[$name]['paired_bench'][$op][$workers] =
                            xidPairedChange($times['container'], $times['default']);
                    }
                }
            }
        }
    } finally {
        foreach (array_reverse($processes) as $name => $process) {
            fclose($pipes[$name][0]);
            fclose($pipes[$name][1]);
            if (proc_close($process) !== 0) {
                $failed[] = $name;
            }
        }
        if (!empty($failed)) {
            throw new RuntimeException('Parallel benchmark failed: ' . implode(', ', $failed));
        }
    }
    return $reports;
}
