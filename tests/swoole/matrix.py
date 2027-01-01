"""Build the integration matrix from the PHP bounds of the tested Swoole tags."""

import json
import re
import subprocess
import sys


def minor(version):
    return tuple(map(int, version.split(".")))


def supported_versions(swoole, targets):
    url = f"https://raw.githubusercontent.com/swoole/swoole-src/v{swoole}/composer.json"
    source = subprocess.check_output(["curl", "-fsSL", "--retry", "3", "--max-time", "30", url])
    constraint = json.loads(source)["require"]["php"]
    # Only handle the range form used in these releases. Fail on a changed
    # syntax instead of silently dropping combinations from CI.
    bounds = re.fullmatch(r">=(\d+\.\d+)\s+<(\d+\.\d+)", constraint)
    if not bounds:
        raise ValueError(f"Unexpected PHP requirement for Swoole {swoole}: {constraint}")
    lower, upper = map(minor, bounds.groups())
    versions = [v for v in targets if lower <= minor(v) < upper]
    if not versions:
        raise ValueError(f"No matching PHP version for Swoole {swoole}")
    print(f"Swoole {swoole} requires PHP {constraint} -> {', '.join(versions)}", file=sys.stderr)
    return versions


if __name__ == "__main__":
    jobs = []
    for release in ("6.1.15", "6.2.8", "6.3.3"):
        supported = supported_versions(release, ["8.2", "8.3", "8.4", "8.5", "8.6"])
        for php in supported:
            jobs.append({"swoole": release, "php": php, "mode": "nts"})
        jobs.append({"swoole": release, "php": max(supported, key=minor), "mode": "zts"})
    print(json.dumps({"include": jobs}))
