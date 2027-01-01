#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
mkdir -p "${1:-$tmp/report}"
report=$(realpath "${1:-$tmp/report}")
cd "$tmp"

# Small local defaults. CI sets larger workloads explicitly.
thread_ids=${XID_THREAD_IDS:-1024}
fuzz_cases=${XID_FUZZ_CASES:-1000}
stress_ids=${XID_STRESS_IDS:-10000}
limit=${XID_NATIVE_TIMEOUT:-120}
for n in "$thread_ids" "$fuzz_cases" "$stress_ids" "$limit"; do
    [[ "$n" =~ ^[1-9][0-9]{0,11}$ ]] || { echo "Invalid positive count: $n" >&2; exit 2; }
done

src="$root/tests/native"
flags=(-std=c11 -D_POSIX_C_SOURCE=200809L -Wall -Wextra -Werror -g -pthread -I"$root")
san=(-O1 -fno-omit-frame-pointer -no-pie -fsanitize=address,undefined -fno-sanitize-recover=all)
cc "${flags[@]}" "${san[@]}" "$src/windows.c" -o windows
timeout "$limit" ./windows | tee "$report/windows.log"

cc "${flags[@]}" "${san[@]}" -DXID_THREAD_IDS="$thread_ids" "$src/core.c" -o sanitized
timeout "$limit" ./sanitized | tee "$report/sanitizers.log"

cc "${flags[@]}" "${san[@]}" "$src/fuzz.c" -o fuzz
timeout "$limit" ./fuzz "$fuzz_cases" | tee "$report/fuzz.log"

# Exercise the scalar fallback against the same independent oracle.
cc "${flags[@]}" "${san[@]}" -DXID_FORCE_SCALAR "$src/fuzz.c" -o fuzz-scalar
timeout "$limit" ./fuzz-scalar "$fuzz_cases" | tee "$report/fuzz-scalar.log"

# Measure RSS outside the sanitizer runtime, which maintains its own allocator.
cc "${flags[@]}" -O2 "$src/stress.c" -o stress
timeout "$limit" ./stress "$stress_ids" | tee "$report/stress.log"

cc "${flags[@]}" -O0 --coverage -fprofile-update=atomic -DXID_THREAD_IDS="$thread_ids" "$src/core.c" -o core
timeout "$limit" ./core
gcov -b -c core.gcno >/dev/null
cp xid_core.h.gcov "$report/"
gcov -b -j core.gcno >/dev/null
python3 "$src/coverage.py" "$report/coverage.json"
