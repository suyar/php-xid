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
    print(f'### PHP {report["php"]} {mode} and Go {title}\n')
    print(f'{versions}, {report["go"]}, rs/xid {report["go_xid"]}, {report["os"]} {report["arch"]}, {cpu}. '
          f'With {groups} worker {unit} and {report["warmup"]:,} warmups per group, each operation runs {report["rounds"]} rounds '
          f'of {report["iterations"]:,} iterations in rotating order.\n')
    headers = ["Operation", "PHP ns/op"]
    for name in comparisons:
        version = report[name + "_xid"]
        headers += [f"{version} ns/op", f"vs {version}"]
    headers += ["Go ns/op", "PHP/Go time", "PHP ops/s", "Go ops/s"]
    print("| " + " | ".join(headers) + " |")
    print("| --- |" + " ---: |" * (len(headers) - 1))
    for op, result in report["operations"].items():
        php, go = result["php"], result["go"]
        row = [op, f'{php["median_ns"]:.2f}']
        for name in comparisons:
            row += [f'{result[name]["median_ns"]:.2f}', f'{result["php_over_" + name] - 1:+.1%}']
        row += [f'{go["median_ns"]:.2f}', f'{result["php_over_go"]:.2f}×',
                f'{php["ops_per_second"]:,}', f'{go["ops_per_second"]:,}']
        print("| " + " | ".join(row) + " |")
    print("\nTimes are medians of round averages, including loops and API calls. "
          "Startup, IPC and validation are excluded.")
    if comparisons:
        print("A negative change means less time per operation.")
    print()


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    if len(sys.argv) < 2:
        sys.exit("Usage: summary.py compare.json [...]")
    for filename in sys.argv[1:]:
        render(json.loads(Path(filename).read_text(encoding="utf-8-sig")))
