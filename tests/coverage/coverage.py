"""Report extension branches, including Zend macro expansions, with gcov's two metrics."""

import gzip
import json
import sys
from pathlib import Path

directory = Path(sys.argv[1])
source = sys.argv[2] if len(sys.argv) > 2 else 'xid.c'
output = 'coverage.json' if source == 'xid.c' else Path(source).stem + '.json'
with gzip.open(directory / "xid.gcov.json.gz") as stream:
    files = json.load(stream)["files"]
(lines,) = (f["lines"] for f in files if f["file"] == source)
branches = [branch for line in lines for branch in line["branches"]]

# JSON records edge counts. The text report additionally distinguishes a
# zero-count edge at a visited decision from one gcov says was never executed.
edges = [
    line for line in (directory / (source + ".gcov")).read_text().splitlines()
    if line.startswith("branch ")
]
if len(edges) != len(branches):
    sys.exit(f"{source} branch counts differ between gcov text and JSON")

report = {}
passed = True
for name, covered, total, target in [
    ("lines", sum(line["count"] > 0 for line in lines), len(lines), 95),
    ("branches", sum(branch["count"] > 0 for branch in branches), len(branches), 80),
    ("branches_executed", sum(" taken " in edge for edge in edges), len(edges), 90),
]:
    passed &= total > 0 and 100 * covered >= target * total
    percent = round(100 * covered / total, 2) if total else 0
    report[name] = {"covered": covered, "total": total, "percent": percent, "minimum_percent": target}
    print(f"{source} {name} {covered}/{total} ({percent}%), minimum {target}%")

(directory / output).write_text(json.dumps(report, indent=2) + "\n")
if not passed:
    sys.exit(f"{source} failed coverage thresholds")
