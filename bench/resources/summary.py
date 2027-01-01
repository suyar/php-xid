"""Check the recorded wall times and render a Swoole ZTS comparison for Actions."""
import json
import statistics
import sys
from pathlib import Path


def throughput(row, total, rounds):
    samples = row["samples_wall_ns"]
    if len(samples) != rounds or min(samples) <= 0:
        raise ValueError("Invalid parallel samples")
    median = statistics.median(samples)
    if median != row["wall_ns_p50"] or abs(total * 1e9 / median - row["ids_per_second"]) > 0.5:
        raise ValueError("Inconsistent parallel throughput")
    return row["ids_per_second"]


def render(report):
    data = report["parallel"]
    print(f'### Swoole {report["swoole"]} · PHP {report["php"]} ZTS · {data["go"]}\n')
    print(f'ext-xid {report["xid"]} and rs/xid {data["go_xid"]} shared one container. '
          f'Allowed CPUs `{data["cpu_affinity"]}`, cgroup cpu.max `{data["cpu_max"] or "unavailable"}`.\n')
    print(f'{data["ids_per_worker"]:,} IDs per worker, {data["warmup_rounds"]} warmup pair, '
          f'{data["rounds"]} measured pairs in alternating order.\n')
    print('| Operation | Threads / goroutines | PHP IDs/s | Go IDs/s | PHP/Go throughput |')
    print('|---|---:|---:|---:|---:|')
    for op in ("generate", "generateString"):
        for workers in (1, 2, 4):
            row = data["operations"][op][str(workers)]
            total = data["ids_per_worker"] * workers
            php = throughput(row["php"], total, data["rounds"])
            go = throughput(row["go"], total, data["rounds"])
            print(f'| {op} | {workers} | {php:,} | {go:,} | {php / go:.2f}× |')
    print('\nThroughput uses the median wall time from the earliest worker start to the latest finish. '
          'Each Go run sets GOMAXPROCS to the worker count.\n')


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("Usage: summary.py swoole.json")
    render(json.loads(Path(sys.argv[1]).read_text(encoding="utf-8")))
