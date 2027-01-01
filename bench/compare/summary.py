#!/usr/bin/env python3
"""Render one or more comparison JSON artifacts for the GitHub Actions summary."""
import json
import sys
from pathlib import Path
from statistics import median


def check_stats(row, workers, count):
    for worker in workers:
        values = row[worker]
        samples = values["samples_ns"]
        if len(samples) != count or min(samples) <= 0:
            raise ValueError(f"Invalid {worker} samples")
        mid = median(samples)
        mad = median(abs(v - mid) for v in samples)
        if abs(mid - values["median_ns"]) > 0.000501 or abs(mad - values["mad_ns"]) > 0.000501:
            raise ValueError(f"Inconsistent {worker} median or MAD")
    for key, pair in row["paired"].items():
        candidate, control = key.split("_over_")
        changes = [100 * (a / b - 1) for a, b in zip(row[candidate]["samples_ns"], row[control]["samples_ns"])]
        mid = median(changes)
        mad = median(abs(v - mid) for v in changes)
        if (len(changes) != count or pair["pairs"] != count or abs(mid - pair["median_pct"]) > 0.0000501
                or abs(mad - pair["mad_pct"]) > 0.0000501):
            raise ValueError(f"Inconsistent paired results for {key}")


def render_pairs(report, comparisons):
    cold = report["first_call"]["generateString"]
    labels = {"php": "Default", "container": "Container"}
    labels.update({name: report[name + "_xid"] for name in comparisons})
    check_stats(cold, labels, report["groups"])
    print("\n**First PHP generateString() in each fresh process**\n")
    print("| Worker | Samples | Median µs | MAD µs |")
    print("| --- | ---: | ---: | ---: |")
    for name, label in labels.items():
        row = cold[name]
        print(f'| {label} | {len(row["samples_ns"])} | {row["median_ns"]/1000:.2f} | {row["mad_ns"]/1000:.2f} |')
    print("\nIncludes lazy initialization. Excludes process startup and extension loading.")
    print("\n**Paired changes in elapsed time**\n")
    pairs = {"php_over_" + name: f'Default vs {labels[name]}' for name in comparisons}
    pairs.update(php_over_go="Default vs Go", container_over_php="Container vs default")
    print("| Operation | " + " | ".join(pairs.values()) + " |")
    print("| --- |" + " ---: |" * len(pairs))
    for op, row in [("First generateString", cold), *report["operations"].items()]:
        if row is not cold:
            workers = ["php", "go"] + [name for name in comparisons if name in row]
            if op in ("generate", "generateString"):
                workers.append("container")
            check_stats(row, workers, report["rounds"])
        cells = [op]
        for key in pairs:
            if all(name in row for name in key.split("_over_")):
                pair = row["paired"][key]
                cells.append(f'{pair["median_pct"]:+.2f}% / {pair["mad_pct"]:.2f}')
            else:
                cells.append("—")
        print("| " + " | ".join(cells) + " |")
    print("\nEntries give the median within-round change and its unscaled median absolute deviation (MAD) "
          "in percentage points. Above, ratios use separate medians. Negative changes mean less time.")


def render(report):
    mode = "ZTS" if report["zts"] else "NTS"
    title = "smoke test" if report["smoke"] else "benchmark"
    cpu = "CPU unpinned" if report["cpu"] is None else f'pinned to CPU {report["cpu"]}'
    comparisons = [k for k in ("baseline", "reference") if report.get(k + "_xid")]
    versions = f'ext-xid {report["xid"]}'
    for name in comparisons:
        versions += " vs " + report[name + "_xid"]
    groups = report.get("groups", 1)
    unit = "group" if groups == 1 else "groups"
    modes = report.get("conversion_modes", {})
    print(f'### PHP {report["php"]} {mode} and Go {title}\n')
    print(f'{versions}, {report["go"]}, rs/xid {report["go_xid"]}, {report["os"]} {report["arch"]}, {cpu}. '
          f'{groups} worker {unit}, {report["rounds"]} measured rounds in rotating order. '
          f'Single-ID operations use {report["warmup"]:,} warmups per group and '
          f'{report["iterations"]:,} iterations per round.\n')
    if modes:
        size = report["batch_size"]
        batches = report["batch_iterations"]
        print(f'Batch operations warm up with {report["batch_warmup"]:,} × {size:,} IDs per group and measure '
              f'{batches:,} × {size:,} IDs per round ({batches * size:,} IDs). '
              'Input and output are packed bytes and a list of strings.\n')
    headers = ["Operation", "PHP ns/ID"]
    for name in comparisons:
        version = report[name + "_xid"]
        headers += [f"{version} ns/ID", f"vs {version}"]
    headers += ["Go ns/ID", "PHP/Go time", "PHP IDs/s", "Go IDs/s"]
    print("| " + " | ".join(headers) + " |")
    print("| --- |" + " ---: |" * (len(headers) - 1))
    for op, result in report["operations"].items():
        php, go = result["php"], result["go"]
        row = [op, f'{php["median_ns"]:.2f}']
        for name in comparisons:
            if name not in result and modes.get(name) == "unsupported":
                row += ["—", "—"]
                continue
            row += [f'{result[name]["median_ns"]:.2f}', f'{result["php_over_" + name] - 1:+.1%}']
        row += [f'{go["median_ns"]:.2f}', f'{result["php_over_go"]:.2f}×',
                f'{php["ops_per_second"]:,}', f'{go["ops_per_second"]:,}']
        print("| " + " | ".join(row) + " |")
    print("\nTimes are medians of round averages, including loops and API calls. "
          "Startup, IPC and validation are excluded.")
    if comparisons:
        print("A negative change means less time per ID.")
    if modes:
        scalar = ["Go"] + [f'ext-xid {report[name + "_xid"]}' for name in comparisons if modes[name] == "scalar"]
        print("Batch results include scalar loops for " + " and ".join(scalar) + ".")
        if "unsupported" in modes.values():
            print("A dash means the extension lacks the conversion API.")
    if "container_xid" in report:
        if report["container_xid"] != report["xid"]:
            raise ValueError("Container mode must use the same extension as the default worker")
        print("\n**Generation with XID_CONTAINER_MODE=1**\n")
        print("| Operation | Default ns/ID | Container ns/ID | vs default | Go ns/ID | Container/Go time | Container IDs/s |")
        print("| --- | ---: | ---: | ---: | ---: | ---: | ---: |")
        for op in ("generate", "generateString"):
            result = report["operations"][op]
            default = result["php"]["median_ns"]
            go = result["go"]["median_ns"]
            container = result["container"]
            ns = container["median_ns"]
            if (len(container["samples_ns"]) != report["rounds"] or
                    abs(ns / default - result["container_over_php"]) > 0.00000501 or
                    abs(ns / go - result["container_over_go"]) > 0.00000501):
                raise ValueError(f"Invalid container comparison for {op}")
            print(f'| {op} | {default:.2f} | {ns:.2f} | {result["container_over_php"] - 1:+.2%} | '
                  f'{go:.2f} | {result["container_over_go"]:.2f}× | {container["ops_per_second"]:,} |')
        print("\nBoth PHP modes use separate workers with XID_MACHINE_ID unset. "
              "Machine ID initialization completes before steady-state timing begins.")
    if "first_call" in report:
        render_pairs(report, comparisons)
    if "memory" in report:
        memory = report["memory"]
        print(f'\n**Retained heap per item** for {memory["count"]:,} items including the container.\n')
        print("| PHP array / Go slice | PHP B/item | Go B/item |")
        print("| --- | ---: | ---: |")
        for key, label in (("id", "Id objects / `[]xid.ID`"), ("text", "Text / `[]string`")):
            values = memory[key]
            print(f'| {label} | {values["php"]["bytes_per_item"]:.2f} | {values["go"]["bytes_per_item"]:.2f} |')
        print("\nEach representation runs in a fresh process. Deltas use PHP `memory_get_usage(false)` "
              "and Go `HeapAlloc` after GC. Process RSS is outside this measurement.")
        if "batch_peak" in memory:
            peak = memory["batch_peak"]
            if peak["count"] != memory["count"] or peak["chunk_size"] != report["batch_size"]:
                raise ValueError("Unexpected batch peak workload")
            print(f'\n**Incremental PHP peak heap for {peak["count"]:,} IDs**\n')
            print(f'| Operation | One batch, bytes | Chunks of {peak["chunk_size"]}, bytes |')
            print("| --- | ---: | ---: |")
            for op in ("bytesToStrings", "stringsToBytes"):
                row = peak[op]
                if min(row["whole_bytes"], row["chunked_bytes"]) <= 0:
                    raise ValueError("Missing batch heap measurement")
                print(f'| {op} | {row["whole_bytes"]:,} | {row["chunked_bytes"]:,} |')
            print("\nExcludes prepared inputs and reference data. Includes slicing. Each output is consumed immediately.")
    print()


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    if len(sys.argv) < 2:
        sys.exit("Usage: summary.py compare.json [...]")
    for filename in sys.argv[1:]:
        render(json.loads(Path(filename).read_text(encoding="utf-8-sig")))
