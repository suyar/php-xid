#!/usr/bin/env python3
"""Render one or more comparison JSON artifacts for the GitHub Actions summary."""
import json
import sys
from pathlib import Path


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
              "Machine ID initialization completes before timing begins.")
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
    print()


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    if len(sys.argv) < 2:
        sys.exit("Usage: summary.py compare.json [...]")
    for filename in sys.argv[1:]:
        render(json.loads(Path(filename).read_text(encoding="utf-8-sig")))
