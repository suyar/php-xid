"""Gate only the production header, excluding all test and system code."""

import gzip
import json
import sys
from pathlib import Path

with gzip.open("core.gcov.json.gz") as stream:
    files = json.load(stream)["files"]

(lines,) = (f["lines"] for f in files if Path(f["file"]).name == "xid_core.h")
branches = [branch for line in lines for branch in line["branches"]]
report = {}
passed = True
for kind, records, target in [("lines", lines, 100), ("branches", branches, 100)]:
    covered = sum(record["count"] > 0 for record in records)
    total = len(records)
    passed &= total > 0 and 100 * covered >= target * total
    percent = round(100 * covered / total, 2) if total else 0
    report[kind] = {"covered": covered, "total": total, "percent": percent, "minimum_percent": target}
    print(f"xid_core.h {kind} {covered}/{total} ({percent}%), minimum {target}%")

Path(sys.argv[1]).write_text(json.dumps(report, indent=2) + "\n")
if not passed:
    sys.exit("xid_core.h failed coverage thresholds")
