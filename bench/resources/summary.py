"""Check FPM and Swoole benchmark artifacts and render them for Actions."""
import json
import math
import sys
from pathlib import Path
from statistics import median


def throughput(row, total, rounds):
    samples = row["samples_wall_ns"]
    if len(samples) != rounds or min(samples) <= 0:
        raise ValueError("Invalid parallel samples")
    mid = median(samples)
    if mid != row["wall_ns_p50"] or abs(total * 1e9 / mid - row["ids_per_second"]) > 0.5:
        raise ValueError("Inconsistent parallel throughput")
    if "wall_ns_mad" in row and row["wall_ns_mad"] != median(abs(v - mid) for v in samples):
        raise ValueError("Inconsistent parallel MAD")
    return row["ids_per_second"]


def check_pair(pair, candidate, control):
    changes = [100 * (a / b - 1) for a, b in zip(candidate, control)]
    mid = median(changes)
    mad = median(abs(v - mid) for v in changes)
    if (len(changes) != pair["pairs"] or abs(mid - pair["median_pct"]) > 0.0000501
            or abs(mad - pair["mad_pct"]) > 0.0000501):
        raise ValueError("Inconsistent paired wall times")


def change(pair):
    if (not math.isfinite(pair["median_pct"]) or not math.isfinite(pair["mad_pct"])
            or pair["mad_pct"] < 0 or pair["pairs"] <= 0):
        raise ValueError("Invalid paired measurements")
    return f'{pair["median_pct"]:+.2f}% / {pair["mad_pct"]:.2f}'


def render_parallel(report, control=None):
    data = report["parallel"]
    mode = "container" if report["container_mode"] else "default"
    print(f'### Swoole {report["swoole"]} · PHP {report["php"]} ZTS · {data["go"]} · {mode}\n')
    print(f'ext-xid {report["xid"]} and rs/xid {data["go_xid"]} shared one container. '
          f'Allowed CPUs `{data["cpu_affinity"]}`, cgroup cpu.max `{data["cpu_max"] or "unavailable"}`.\n')
    order = "all six orders of the three workers" if "paired_bench" in report else "alternating PHP and Go"
    print(f'{data["ids_per_worker"]:,} IDs per worker, {data["warmup_rounds"]} warmup round, '
          f'{data["rounds"]} measured rounds, {order}.\n')
    compare = report["container_mode"] and "paired_bench" in report
    labels = ["Operation", "Threads / goroutines", "PHP IDs/s", "Go IDs/s", "PHP/Go throughput"]
    if compare:
        labels.append("Time vs default, median / MAD")
    print("| " + " | ".join(labels) + " |")
    print("|---|" + "---:|" * (len(labels) - 1))
    for op in ("generate", "generateString"):
        for workers in ("1", "2", "4"):
            row = data["operations"][op][workers]
            total = data["ids_per_worker"] * int(workers)
            php = throughput(row["php"], total, data["rounds"])
            go = throughput(row["go"], total, data["rounds"])
            if "paired_php_over_go" in row:
                check_pair(row["paired_php_over_go"], row["php"]["samples_wall_ns"], row["go"]["samples_wall_ns"])
            cells = [op, workers, f"{php:,}", f"{go:,}", f"{php / go:.2f}×"]
            if compare:
                pair = report["paired_bench"][op][workers]
                if control:
                    base = control["parallel"]["operations"][op][workers]
                    if row["go"] != base["go"]:
                        raise ValueError("Go observations must match in both reports")
                    check_pair(pair, row["php"]["samples_wall_ns"], base["php"]["samples_wall_ns"])
                cells.append(change(pair))
            print("| " + " | ".join(cells) + " |")
    print('\nThroughput uses the median wall time from the earliest worker start to the latest finish. '
          'Each Go run sets GOMAXPROCS to the worker count.\n')


def render_requests(report, container):
    print(f'### {report["sapi"]} · PHP {report["php"]} · ext-xid {report["xid"]}\n')
    print('| IDs/request | Default ns/ID | Container ns/ID | Generation change / MAD | '
          'Default µs/RTT | Container µs/RTT | RTT change / MAD |')
    print('|---:|---:|---:|---:|---:|---:|---:|')
    paired = report["paired_bench"]
    if len(report["bench"]) != 2 or len(container) != 2 or len(paired) != 2:
        raise ValueError("Incomplete request benchmark")
    for i, (count, requests) in enumerate(((1, 2000), (1000, 200))):
        base, other, pair = report["bench"][i], container[i], paired[i]
        if any(row["ids_per_request"] != count for row in (base, other, pair)):
            raise ValueError("Mismatched request workloads")
        if (base["requests"] != requests or other["requests"] != requests or
                pair["roundtrip"]["pairs"] != requests or pair["ns_per_id"]["pairs"] > requests):
            raise ValueError("Mismatched request counts")
        print(f'| {count} | {base["ns_per_id_p50"]:.2f} | {other["ns_per_id_p50"]:.2f} | '
              f'{change(pair["ns_per_id"])} | {base["roundtrip_us_p50"]:.2f} | '
              f'{other["roundtrip_us_p50"]:.2f} | {change(pair["roundtrip"])} |')
    print('\nMedians use 2,000 single-ID requests or 200 batches per mode after 50 warmups. '
          'One serial client alternates request order. RTT includes transport.\n')


def render(report):
    if "default" in report:
        base, other = report["default"], report["container"]
        if (base["container_mode"] is not False or other["container_mode"] is not True or
                any(base[k] != other[k] for k in ("sapi", "php", "swoole", "xid", "paired_bench"))):
            raise ValueError("Mismatched Swoole reports")
        if base["sapi"] == "swoole-thread":
            render_parallel(base)
            render_parallel(other, base)
        else:
            render_requests(base, other["bench"])
    elif "container_bench" in report:
        render_requests(report, report["container_bench"])
    else:
        render_parallel(report)
        if "paired_bench" not in report or not report["container_mode"]:
            return
    print("Changes give the median paired time difference of container vs default and its unscaled "
          "median absolute deviation (MAD) in percentage points. Negative changes mean less time.\n")


if __name__ == "__main__":
    if len(sys.argv) != 2:
        sys.exit("Usage: summary.py swoole.json|swoole-paired.json|fpm.json")
    render(json.loads(Path(sys.argv[1]).read_text(encoding="utf-8")))
