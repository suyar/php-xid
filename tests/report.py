"""Validate the complete GitHub Actions matrix and publish bilingual summaries."""
import csv
import json
import os
import re
import sys
from hashlib import sha256
from pathlib import Path
from statistics import median
from zipfile import ZIP_DEFLATED, ZipFile

from release.package import VERSION

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))
from bench.compare.summary import check_first_calls, check_stats
from bench.resources.summary import change, check_pair, throughput

BASE, REF, GO = "0.4.2", "0.4.1", "v1.6.0"
PHP = ["8.2", "8.3", "8.4", "8.5", "8.6"]
PLATFORMS = "debian-X64 debian-ARM64 alpine-x64 ubuntu-x64 macos-arm64 windows-x64-nts windows-x64-ts".split()
OPS = ("generate generateString encode fromString fromStringVaried fromBytes fromBytesVaried "
       "bytesToString stringToBytes bytesToStrings stringsToBytes bytesToIds").split()
TEXT_BATCHES = ("bytesToStrings", "stringsToBytes")
PAIRS = "php_over_baseline php_over_reference php_over_go container_over_php container_over_go".split()
FIRST_PAIRS = ("php_over_baseline php_over_reference container_over_php "
               "container_over_baseline_container baseline_container_over_baseline").split()
PHPT = len(list((ROOT / "tests/cli").glob("*.phpt")))


def check(ok, context):
    if not ok:
        raise ValueError(f"Invalid or incomplete results in {context}")


def read(path, php=None):
    data = json.loads(path.read_text(encoding="utf-8-sig"))
    if php:
        check(data["php"].startswith(php + ".") and data["xid"] == VERSION, path)
    return data


def cli(folder, php, platform):
    log = folder / ("cli.log" if platform.startswith("debian") else "phpt.log")
    check(re.search(rf"^Tests passed\s*:\s*{PHPT}\b", log.read_text(errors="replace"), re.M), log)
    d = read(folder / "compare.json", php)
    system = {"windows": "Windows", "macos": "Darwin"}.get(platform.split("-")[0], "Linux")
    arches = ("arm64", "aarch64") if "arm64" in platform.lower() else ("amd64", "x86_64")
    check(d["os"] == system and d["arch"].lower() in arches
          and (system != "Windows" or d["zts"] == platform.endswith("-ts")), folder)
    check([d[k + "_xid"] for k in ("container", "baseline", "reference", "go")] == [VERSION, BASE, REF, GO], folder)
    check(not d["smoke"] and (d["groups"], d["rounds"], d["iterations"]) == (5, 50, 200000)
          and set(d["operations"]) == set(OPS), folder)
    check((d["batch_iterations"], d["batch_warmup"]) == (782, 40)
          and d["conversion_modes"] == dict(php="batch", baseline="batch", reference="batch", go="scalar")
          and d["bytes_to_ids_modes"] == dict(php="batch", baseline="batch", reference="scalar", go="scalar"), folder)
    check(d["first_call"]["baseline_container_xid"] == BASE, folder)
    cold = check_first_calls(d)
    peak = d["memory"]["batch_peak"]
    check(peak["count"] == d["memory"]["count"] == 65536 and peak["chunk_size"] == d["batch_size"] == 256, folder)
    for op in OPS:
        row = d["operations"][op]
        workers = ["php", "baseline", "reference", "go", "container"]
        active = workers if op in OPS[:2] else workers[:-1]
        pairs = PAIRS if op in OPS[:2] else PAIRS[:3]
        check(set(row["paired"]) == set(pairs), f"{folder}/{op}")
        check_stats(row, active, 50)
        result = dict(platform=platform, php=d["php"], zts=d["zts"], xid=VERSION, baseline=BASE, reference=REF,
                      go=d["go"], go_xid=GO, operation=op)
        for key in ("median_ns", "mad_ns"):
            for w in workers:
                result[f"{w}_{key}"] = row.get(w, {}).get(key, "")
            for w in ("php", "container", "baseline", "baseline_container", "reference"):
                result[f"{w}_first_{key}"] = cold[w][key] if op == "generateString" else ""
        result["first_rounds"] = d["first_call"]["rounds"] if op == "generateString" else ""
        for pair in FIRST_PAIRS:
            for key in ("median_pct", "mad_pct"):
                result[f"first_{pair}_{key}"] = cold["paired"][pair][key] if op == "generateString" else ""
        for pair in PAIRS:
            for key in ("median_pct", "mad_pct"):
                result[f"{pair}_{key}"] = row["paired"].get(pair, {}).get(key, "")
        for key in ("whole_bytes", "chunked_bytes"):
            result[key] = peak[op][key] if op in TEXT_BATCHES else ""
            check(result[key] == "" or result[key] > 0, folder)
        modes = d["conversion_modes"] if op in TEXT_BATCHES else {}
        if op == "bytesToIds":
            modes = d["bytes_to_ids_modes"]
        for w in ("php", "baseline", "reference", "go"):
            result[f"{w}_batch_mode"] = modes.get(w, "")
        yield result


def containers(folder, php):
    d = read(folder / "containers.json", php)
    check((d["containers"], d["ids_per_container"], d["timestamp"]) == (3, 6000000, 1700000000)
          and d["same_hostname_matches"] and d["override"] == "010203", folder)
    for mode, machines in (("default", 1), ("container", 3)):
        row = d[mode]
        check(row["checked_ids"] == row["unique_ids"] + row["duplicates"] == 18000000
              and len(set(row["machines"])) == machines and len(row["effective_pids"]) == 3, folder)
    same = len(set(d["default"]["effective_pids"])) == 1
    reproduced = d["default"]["duplicates"] > 0
    check(d["control_status"] == ("reproduced" if reproduced else "inconclusive") and not d["container"]["duplicates"]
          and d["default"]["duplicates"] >= (18000000 - 2**24 if same else 0), folder)
    return reproduced


def service(label, default, container):
    cells = [label]
    for i, (count, requests) in enumerate(((1, 2000), (1000, 200))):
        values = [default["bench"][i], container[i]]
        check(all(b["ids_per_request"] == count and b["requests"] == requests and b["ns_per_id_p50"] >= 0
                  and b["roundtrip_us_p95"] >= b["roundtrip_us_p50"] > 0 for b in values), label)
        cells.append(" / ".join(f'{b["ns_per_id_p50"]:.2f}' for b in values))
        paired = default["paired_bench"][i]
        pair = paired["ns_per_id"]
        check(paired["ids_per_request"] == count and paired["roundtrip"]["pairs"] == requests
              and pair["pairs"] <= requests, label)
        cells.append(change(pair))
    return cells


def swoole(src, services, threads):
    jobs = read(src / "swoole-matrix.json")["include"]
    check(len(jobs) == 14 and sum(j["mode"] == "zts" for j in jobs) == 3, "Swoole matrix")
    seen = set()
    for job in jobs:
        version, php, mode = job["swoole"], job["php"], job["mode"]
        folder = src / f"swoole-{version}-php{php}-{mode}"
        check(folder not in seen and mode in ("nts", "zts") and php in PHP, folder)
        seen.add(folder)
        runs = [read(folder / name, php) for name in ("swoole.json", "swoole-container.json")]
        check(runs[0]["paired_bench"] == runs[1]["paired_bench"], folder)
        label = f"Swoole {version} · PHP {php}"
        for enabled, d in enumerate(runs):
            check(d["swoole"] == version and d["container_mode"] is bool(enabled), folder)
            if mode == "nts":
                check(d["sapi"] == "swoole-http" and d["workers"] == 2 and d["reloads"] == 1, folder)
                continue
            p = d["parallel"]
            check(d["sapi"] == "swoole-thread" and d["threads"] == 4 and d["checked_ids"] == 40000
                  and p["go_xid"] == GO and p["rounds"] == 6 and p["ids_per_worker"] == 200000, folder)
            for op in OPS[:2]:
                for n in ("1", "2", "4"):
                    row = p["operations"][op][n]
                    rates = [throughput(row[w], int(n) * p["ids_per_worker"], 6) for w in ("php", "go")]
                    check_pair(row["paired_php_over_go"], row["php"]["samples_wall_ns"], row["go"]["samples_wall_ns"])
                    if enabled:
                        base = runs[0]["parallel"]["operations"][op][n]
                        check(row["go"] == base["go"], folder)
                        check_pair(d["paired_bench"][op][n], row["php"]["samples_wall_ns"], base["php"]["samples_wall_ns"])
                    if n == "4":
                        threads.append([label, enabled, op, *(f"{rate/1e6:.2f}" for rate in rates)])
        if mode == "nts":
            services.append(service(label, runs[0], runs[1]["bench"]))


def coverage(src):
    for name, file in (("xid_core.h", "core/coverage"), ("xid.c", "extension/coverage"),
                       ("xid_machine.h", "extension/xid_machine")):
        data = read(src / "coverage" / (file + ".json"))
        cells = [name]
        for metric in (["lines", "branches"] if name == "xid_core.h" else ["lines", "branches", "branches_executed"]):
            row = data[metric]
            n, total = row["covered"], row["total"]
            check(0 < n <= total and 100 * n >= total * row["minimum_percent"], name)
            cells.append(f"{n}/{total} ({100*n/total:.2f}%)")
        yield cells if len(cells) == 4 else [*cells, "—"]


def windows(src, path, url):
    with ZipFile(path, "w", ZIP_DEFLATED) as archive:
        hashes = []
        for php in PHP:
            for mode in ("nts", "ts"):
                name = f"php-{php}-windows-x64-{mode}/php_xid.dll"
                data = (src / name).read_bytes()
                offset = int.from_bytes(data[60:64], "little")
                dependency = b"php8ts.dll" if mode == "ts" else b"php8.dll"
                check(data[:2] == b"MZ" and data[offset:offset+6] == b"PE\0\0\x64\x86"
                      and dependency in data.lower() and b"get_module" in data, name)
                hashes.append(f"{sha256(data).hexdigest()}  {name}")
                archive.writestr(name, data)
        archive.write(ROOT / "LICENSE", "LICENSE")
        archive.writestr("SHA256SUMS", "\n".join(hashes) + "\n")
        archive.writestr("README.txt", f"ext-xid {VERSION} · Windows x64 · {url}\n"
                         "Unsigned CI builds. Match PHP version and Thread Safety (enabled = ts, disabled = nts).\n"
                         "Copy php_xid.dll to extension_dir, add extension=php_xid.dll to php.ini and restart.\n"
                         "未经签名的 CI 构建。按 PHP 版本和线程安全设置选择 DLL（启用选 ts，关闭选 nts）。\n"
                         "复制到 extension_dir，在 php.ini 添加 extension=php_xid.dll 后重启。\nphp --ri xid\n")


def table(header, rows):
    return "\n".join("| " + " | ".join(map(str, row)) + " |" for row in [header, ["---"] * len(header), *rows])


def cli_medians(rows, labels, group_by):
    """Give each measured platform/PHP combination equal weight in each column."""
    groups = {}
    for row in rows:
        groups.setdefault((group_by(row), row["operation"]), []).append(row)
    timings, startup = [], []
    for label in labels:
        for op in OPS:
            group = groups[label, op]

            def mid(key):
                return median(r[key] for r in group)

            def paired(key):
                return f'{mid(key+"_median_pct"):+.2f}% / {mid(key+"_mad_pct"):.2f}'

            timings.append([label, op, f'{mid("php_median_ns"):.2f}', paired("php_over_baseline"), paired("php_over_reference"),
                            f'{1+mid("php_over_go_median_pct")/100:.3f}×', paired("container_over_php") if op in OPS[:2] else "—"])
            if op == "generateString":
                startup.append([
                    label, f'{mid("php_first_median_ns")/1000:.2f}', f'{mid("baseline_first_median_ns")/1000:.2f}',
                    paired("first_php_over_baseline"),
                    f'{mid("container_first_median_ns")/1000:.2f}', f'{mid("baseline_container_first_median_ns")/1000:.2f}',
                    paired("first_container_over_baseline_container"),
                ])
    return timings, startup


def report(zh, url, rows, services, threads, controls, cov):
    def tr(en, cn):
        return cn if zh else en

    title = tr("CI results", "CI 结果")
    text = [f"# ext-xid {VERSION} · {title}", f"[GitHub Actions]({url}) · `{os.environ['GITHUB_SHA']}`",
            f"PHP 8.2–8.6 · 35 CLI × {PHPT} PHPT · 20 FPM · 14 Swoole · 10 PIE · 10 Windows x64 DLL · rs/xid {GO}",
            table(["C", tr("Lines", "行覆盖"), tr("Branches taken", "分支命中"), tr("Branches executed", "分支执行")], cov),
            tr("At a fixed second, each of 10 jobs checked 18 million IDs per mode. Default mode "
               f"reproduced collisions in {controls}/10 jobs ({10-controls} inconclusive). Distinct hostnames with "
               "container mode yielded zero duplicates in these tests. This does not guarantee uniqueness.",
               f"10 组多容器测试在固定秒内每种模式各检查 1800 万个 ID。默认模式下 {controls}/10 组复现同前缀碰撞，"
               f"{10-controls} 组无法得出结论。容器模式配合不同主机名在本次测试中未见重复，无法保证绝对唯一。"),
            "## CLI", tr("Each platform row takes the median across five PHP versions. Each PHP row takes the median "
                         "across seven platform configurations. Each job reports the median paired time change and "
                         "unscaled MAD in percentage points. Negative changes mean less time. Steady-state results "
                         "use 50 rounds. Go batch conversions use scalar loops. [All versions](benchmarks.csv)",
                         "按平台汇总时取五个 PHP 版本的中位数，按 PHP 版本汇总时取七种平台配置的中位数。各任务报告配对耗时"
                         "变化的中位数及未缩放的 MAD（百分点），负值表示耗时下降。稳态测试每项 50 轮。"
                         "Go 批量转换使用单条循环。[全部版本](benchmarks.csv)"),
            tr(f"`bytesToIds` reads 256 packed IDs per call. ext-xid {VERSION} and {BASE} create the list in one native call. "
               f"Version {REF} loops over `substr` and `Id::fromBytes`. Go calls `xid.FromBytes` on "
               "12-byte views and allocates one contiguous `[]xid.ID` per batch. The time ratio includes PHP object "
               "allocation and reference counting.",
               f"`bytesToIds` 每批读取 256 个紧密排列的二进制 ID。扩展 {VERSION} 和 {BASE} 均通过一次原生调用创建独立对象列表，{REF} "
               "逐条调用 `substr` 与 `Id::fromBytes`。Go 在原缓冲区上逐条切出 12 字节，调用 `xid.FromBytes`，"
               "每批分配一段连续的 `[]xid.ID`。耗时比包含 PHP 对象分配和引用计数的开销。"),
            tr("CSV files include the extra PHP peak heap for text conversions of 65,536 IDs in one batch or chunks of 256.",
               "CSV 包含文本转换 65,536 个 ID 一次完成及每 256 个分块完成的 PHP 增量峰值内存。"),
            " · ".join(f"[PHP {v}](php-{v}.csv)" for v in PHP)]
    platforms, cold_platforms = cli_medians(rows, PLATFORMS, lambda r: r["platform"])
    versions, cold_versions = cli_medians(rows, PHP, lambda r: ".".join(r["php"].split(".")[:2]))
    host, operation = tr("Platform", "平台"), tr("Operation", "操作")
    timing_header = [operation, "ns/ID", f"Δ {BASE} / MAD", f"Δ {REF} / MAD", "PHP/Go", "Δ XID_CONTAINER_MODE=1 / MAD"]
    default, container = tr("Default", "默认"), tr("Container", "容器")
    cold_header = [f"{default} {VERSION}", f"{default} {BASE}", "Δ / MAD",
                   f"{container} {VERSION}", f"{container} {BASE}", "Δ / MAD"]
    text.extend([tr("### Steady state by PHP version", "### 按 PHP 版本汇总稳态耗时"),
                 table(["PHP", *timing_header], versions),
                 tr("### Steady state by platform", "### 按平台汇总稳态耗时"),
                 table([host, *timing_header], platforms),
                 tr("## First generateString() in a fresh process (µs)", "## 新进程首次 generateString()（µs）"),
                 tr(f"Each mode compares {VERSION} with {BASE} in 20 paired rounds. Each observation uses a "
                    "fresh process. The versions take turns running first. Timing includes lazy initialization "
                    "and excludes PHP startup and extension loading.",
                    f"每种模式单独比较 {VERSION} 与 {BASE}，共 20 轮配对测量。每次测量均使用新进程，两版本轮流先测。"
                    "计入延迟初始化，排除启动 PHP 和加载扩展的时间。"),
                 table(["PHP", *cold_header], cold_versions),
                 table([host, *cold_header], cold_platforms),
                 "## FPM · Swoole HTTP", tr("Median ns/ID, default / container, and paired changes.",
                                          "每个 ID 的中位耗时（ns），默认 / 容器模式及配对变化。"),
                 table([host, "1 ID", "Δ / MAD", "1000 IDs", "Δ / MAD"], services),
                 tr("## Swoole ZTS · 4 threads / goroutines (million IDs/s)", "## Swoole ZTS · 4 线程 / goroutine（百万 ID/s）"),
                 table([host, "XID_CONTAINER_MODE", operation, "PHP", "Go"], threads)])
    return "\n\n".join(text) + "\n"


def main(src, out):
    repo = os.environ.get("GITHUB_REPOSITORY", "suyar/php-xid")
    url = f"https://github.com/{repo}/actions/runs/{os.environ['GITHUB_RUN_ID']}"
    rows, services, threads, controls = [], [], [], 0
    for php in PHP:
        for platform in PLATFORMS:
            folder = src / f"php-{php}-{platform}"
            rows.extend(cli(folder, php, platform))
            if platform.startswith("debian"):
                pie = (folder / "pie.log").read_text(errors="replace")
                check(pie.count(f"PIE verified ext-xid {VERSION} on PHP {php}.") == 2, folder / "pie.log")
                controls += containers(folder, php)
            if platform.startswith(("debian", "ubuntu", "alpine")):
                fpm = read(folder / "fpm.json", php)
                check(fpm["sapi"] == "fpm-fcgi", folder)
                services.append(service(folder.name, fpm, fpm["container_bench"]))
    swoole(src, services, threads)
    cov = list(coverage(src))
    out.mkdir(parents=True, exist_ok=True)
    files = [f"php-xid-{VERSION}-windows-x64.zip", "README.md", "README.zh-CN.md"]
    windows(src, out / files[0], url)
    for name in files[1:]:
        (out / name).write_text(report("zh" in name, url, rows, services, threads, controls, cov), encoding="utf-8")
    for version in ["", *PHP]:
        files.append(f"php-{version}.csv" if version else "benchmarks.csv")
        with (out / files[-1]).open("w", encoding="utf-8", newline="") as stream:
            writer = csv.DictWriter(stream, fieldnames=rows[0])
            writer.writeheader()
            writer.writerows(r for r in rows if not version or r["php"].startswith(version + "."))
    sums = "".join(f"{sha256((out / name).read_bytes()).hexdigest()}  {name}\n" for name in files)
    (out / "SHA256SUMS").write_text(sums, encoding="utf-8")


if __name__ == "__main__":
    main(*map(Path, sys.argv[1:]))
