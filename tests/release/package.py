"""Assemble release assets from one tested source commit and its CI reports."""
import argparse
from hashlib import sha256
import gzip
import json
from pathlib import Path
import re
import shutil
import subprocess
from zipfile import ZIP_DEFLATED, ZipFile

ROOT = Path(__file__).resolve().parents[2]
COMPILERS = {"8.2": "vs16", "8.3": "vs16", "8.4": "vs17", "8.5": "vs17", "8.6": "vs18"}
VERSION = re.search(r'^#define PHP_XID_VERSION "([0-9]+\.[0-9]+\.[0-9]+)"$',
                    (ROOT / "php_xid.h").read_text(), re.M)[1]
TAG = f"v{VERSION}"
PREFIX = f"php-xid-{VERSION}"
WINDOWS = f"{PREFIX}-windows-x64.zip"
SOURCE = f"{PREFIX}.tar.gz"
BENCHMARKS = f"{PREFIX}-benchmarks.zip"
REPORTS = ["README.md", "README.zh-CN.md", "benchmarks.csv", *(f"php-{v}.csv" for v in COMPILERS)]


def binaries():
    for php, compiler in COMPILERS.items():
        for ts in ("nts", "ts"):
            yield (f"php-{php}-windows-x64-{ts}/php_xid.dll",
                   f"php_xid-{TAG}-{php}-{ts}-{compiler}-x86_64")


def checksums(files):
    return "".join(f"{sha256(f.read_bytes()).hexdigest()}  {f.name}\n" for f in sorted(files))


def build(reports, out):
    out.mkdir(parents=True, exist_ok=True)
    # The input manifest is produced by tests/report.py after full matrix validation.
    subprocess.run(["sha256sum", "--strict", "--check", "SHA256SUMS"], cwd=reports, check=True)
    subprocess.run(["git", "archive", "--format=tar.gz", f"--prefix={PREFIX}/",
                    "-o", str((out / SOURCE).resolve()), "HEAD"], cwd=ROOT, check=True)
    with ZipFile(out / BENCHMARKS, "w", ZIP_DEFLATED) as archive:
        for name in REPORTS:
            archive.write(reports / name, name)
    shutil.copyfile(reports / WINDOWS, out / WINDOWS)
    with ZipFile(out / WINDOWS) as windows:
        for path, stem in binaries():
            with ZipFile(out / f"{stem}.zip", "w", ZIP_DEFLATED) as package:
                package.writestr(f"{stem}.dll", windows.read(path))
                package.write(ROOT / "LICENSE", "LICENSE")
    (out / "SHA256SUMS").write_text(checksums(out.glob(f"*{VERSION}*")), encoding="ascii")


def verify(out, tag):
    if tag != TAG:
        raise ValueError(f"Expected tag {TAG}, got {tag}")
    composer = json.loads((ROOT / "composer.json").read_text())
    if composer["name"] != "suyar/php-xid" or composer["php-ext"]["extension-name"] != "xid":
        raise ValueError("Unexpected PIE package")
    expected = {SOURCE, BENCHMARKS, WINDOWS, *(f"{stem}.zip" for _, stem in binaries())}
    if {f.name for f in out.iterdir()} != expected | {"SHA256SUMS"}:
        raise ValueError("Unexpected release file set")
    if (out / "SHA256SUMS").read_text() != checksums(out / name for name in expected):
        raise ValueError("Release checksum mismatch")
    commit = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT).decode().strip()
    source_commit = subprocess.check_output(["git", "get-tar-commit-id"], cwd=ROOT,
                                             input=gzip.decompress((out / SOURCE).read_bytes()))
    if source_commit.decode().strip() != commit:
        raise ValueError("Source archive and checkout differ")
    with ZipFile(out / BENCHMARKS) as reports:
        if sorted(reports.namelist()) != sorted(REPORTS) or commit.encode() not in reports.read("README.md"):
            raise ValueError("Benchmarks and checkout differ")
    with ZipFile(out / WINDOWS) as windows:
        for path, stem in binaries():
            with ZipFile(out / f"{stem}.zip") as package:
                if sorted(package.namelist()) != ["LICENSE", f"{stem}.dll"] or (
                        package.read(f"{stem}.dll") != windows.read(path)
                        or package.read("LICENSE") != (ROOT / "LICENSE").read_bytes()):
                    raise ValueError(f"PIE asset differs from tested Windows build: {stem}")
    print(f"Verified {len(expected)} assets for {tag} at {commit}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("assets", type=Path)
    parser.add_argument("--build", type=Path, help="CI reports directory. Omit to verify existing assets.")
    parser.add_argument("--tag", default=TAG)
    parser.add_argument("--published", type=Path, help="Verify a GitHub Release API response.")
    args = parser.parse_args()
    if args.build:
        build(args.build, args.assets)
    verify(args.assets, args.tag)
    if args.published:
        release = json.loads(args.published.read_text())
        actual = {a["name"]: a["digest"] for a in release["assets"] if a["state"] == "uploaded"}
        expected = {f.name: "sha256:" + sha256(f.read_bytes()).hexdigest() for f in args.assets.iterdir()}
        if (release["draft"] or release["prerelease"] or release["tag_name"] != TAG
                or actual != expected or len(release["assets"]) != len(expected)):
            raise ValueError("Published release does not match the tested assets")
        print(release["html_url"])
