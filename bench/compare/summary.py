#!/usr/bin/env python3
"""Render one or more comparison JSON artifacts for the GitHub Actions summary."""
import json
import sys
from pathlib import Path


def render(report):
    mode = "ZTS" if report["zts"] else "NTS"
    title = "冒烟测试" if report["smoke"] else "对照基准"
    cpu = "未绑定 CPU" if report["cpu"] is None else f'绑定 CPU {report["cpu"]}'
    print(f'### PHP {report["php"]} {mode} 与 Go {title}\n')
    print(f'ext-xid {report["xid"]}，{report["go"]}，rs/xid {report["go_xid"]}，'
          f'{report["os"]} {report["arch"]}，{cpu}。每项预热 {report["warmup"]:,} 次，'
          f'交替先后顺序测 {report["rounds"]} 轮，每轮 {report["iterations"]:,} 次。\n')
    print("| 操作 | PHP ns/次 | Go ns/次 | 耗时 PHP/Go | PHP 次/秒 | Go 次/秒 |")
    print("| --- | ---: | ---: | ---: | ---: | ---: |")
    for op, result in report["operations"].items():
        php, go = result["php"], result["go"]
        print(f'| {op} | {php["median_ns"]:.2f} | {go["median_ns"]:.2f} | '
              f'{result["php_over_go"]:.2f}× | {php["ops_per_second"]:,} | {go["ops_per_second"]:,} |')
    print("\n耗时取每轮平均值的中位数，包含循环和 API 调用，进程启动、通信及校验不计时。\n")


if __name__ == "__main__":
    sys.stdout.reconfigure(encoding="utf-8")
    if len(sys.argv) < 2:
        sys.exit("Usage: summary.py compare.json [...]")
    for filename in sys.argv[1:]:
        render(json.loads(Path(filename).read_text(encoding="utf-8-sig")))
