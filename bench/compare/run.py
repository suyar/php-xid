#!/usr/bin/env python3
"""Run the comparison with an existing native PHP build and xid extension."""
import argparse
import os
from pathlib import Path
import subprocess
import sys
import tempfile


def extension_path(value):
    path = Path(value)
    if not path.is_file():
        raise argparse.ArgumentTypeError(f"Expected an extension file, got {value!r}")
    return path.resolve().as_posix()


def pin_cpu():
    # Both child processes inherit the affinity of this launcher.
    if sys.platform == "linux":
        cpu = min(os.sched_getaffinity(0))
        os.sched_setaffinity(0, {cpu})
        return str(cpu)
    if os.name == "nt":
        import ctypes

        kernel = ctypes.WinDLL("kernel32", use_last_error=True)
        kernel.GetCurrentProcess.restype = ctypes.c_void_p
        handle = ctypes.c_void_p(kernel.GetCurrentProcess())
        allowed, system = ctypes.c_size_t(), ctypes.c_size_t()
        if not kernel.GetProcessAffinityMask(handle, ctypes.byref(allowed), ctypes.byref(system)):
            raise ctypes.WinError(ctypes.get_last_error())
        bit = allowed.value & -allowed.value
        if not kernel.SetProcessAffinityMask(handle, ctypes.c_size_t(bit)):
            raise ctypes.WinError(ctypes.get_last_error())
        return str(bit.bit_length() - 1)
    # macOS schedules both single-threaded loops without a hard CPU binding.
    return "-"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("version", choices=["8.2", "8.3", "8.4", "8.5", "8.6"])
    parser.add_argument("--php", default="php")
    parser.add_argument("--extension", required=True, type=extension_path)
    parser.add_argument("--baseline", type=extension_path, help="Previously built xid extension for the same PHP")
    parser.add_argument("--reference", type=extension_path, help="Optional second comparison build for the same PHP")
    parser.add_argument("--smoke", action="store_true")
    args = parser.parse_args()
    extension = args.extension
    here = Path(__file__).resolve().parent
    with tempfile.TemporaryDirectory() as work:
        go = Path(work) / ("go-xid.exe" if os.name == "nt" else "go-xid")
        sources = [here / "main.go"]
        if os.name == "nt":
            sources.append(here / "clock_windows.go")
        subprocess.run(
            ["go", "build", "-mod=readonly", "-o", go, *sources],
            cwd=here.parents[1] / "tests/reference",
            env=dict(os.environ, GOWORK="off", CGO_ENABLED="0"), check=True,
        )
        command = [
            args.php, "-n", "-d", "display_errors=stderr", "-d", f"extension={extension}", here / "main.php",
            args.version, go, pin_cpu(),
        ]
        command.extend(["--smoke" if args.smoke else "--full", extension])
        command.extend([args.baseline or "", args.reference or ""])
        report = Path(work) / "compare.json"
        with report.open("wb") as out:
            subprocess.run(command, stdout=out, check=True)
        subprocess.run([sys.executable, here / "summary.py", report], stdout=sys.stderr, check=True)
        sys.stdout.buffer.write(report.read_bytes())


if __name__ == "__main__":
    try:
        main()
    except subprocess.CalledProcessError as exc:
        sys.exit(exc.returncode)
    except OSError as exc:
        sys.exit(str(exc))
