"""Check complete XID sequences without logging or sorting millions of IDs."""
import hashlib
import json
import subprocess
import sys
from contextlib import ExitStack
from pathlib import Path

VERSION, WORK = sys.argv[1:]
SECOND = 1700000000
COUNT = 6_000_000
LIMIT = 1 << 24
HOSTS = ['xid-a', 'xid-b', 'xid-c']
SOURCE = hashlib.sha256((Path(WORK) / 'machine-id').read_bytes()).digest()


def replicas(specs, count):
    with ExitStack() as stack:
        processes = []
        for host, env in specs:
            cmd = ['docker', 'run', '--rm', '-i', '--network', 'none', '--cgroupns=private',
                   '--hostname', host, '-v', WORK + ':/work:ro', '-v', WORK + '/machine-id:/etc/machine-id:ro']
            for setting in env:
                cmd.extend(['-e', setting])
            cmd.extend([f'php:{VERSION}-cli', 'php', '-n', '-ddisplay_errors=stderr', '-dextension=/work/xid.so',
                        '/work/worker.php', str(SECOND), str(count)])
            processes.append(stack.enter_context(subprocess.Popen(
                cmd, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)))
        for p in processes:
            if p.stdout.readline() != 'ready\n':
                raise RuntimeError('Container failed before generation')
        for p in processes:
            p.stdin.write('go\n')
            p.stdin.flush()
        results = []
        for (host, _), p in zip(specs, processes):
            data = json.load(p.stdout)
            if p.wait() or data['host'] != host or not data['php'].startswith(VERSION + '.') or data['count'] != count:
                raise RuntimeError('Unexpected container result')
            results.append(data)
        return results


def summarize(rows):
    # Workers checked every byte. At a fixed second, only intervals with the
    # same machine and effective PID can intersect. Split each wrap at zero.
    intervals = {}
    for row in rows:
        spans = intervals.setdefault((row['machine'], row['pid']), [])
        start = row['start']
        end = start + row['count']
        spans.append((start, min(end, LIMIT)))
        if end > LIMIT:
            spans.append((0, end - LIMIT))
    unique = 0
    for spans in intervals.values():
        cursor = 0
        for start, end in sorted(spans):
            unique += max(0, end - max(cursor, start))
            cursor = max(cursor, end)
    total = sum(r['count'] for r in rows)
    return {'machines': [r['machine'] for r in rows], 'effective_pids': [r['pid'] for r in rows],
            'counter_starts': [r['start'] for r in rows],
            'checked_ids': total, 'unique_ids': unique, 'duplicates': total - unique}


off = replicas(list(zip(HOSTS, [[], ['XID_CONTAINER_MODE=0'], []])), COUNT)
default = summarize(off)
if set(default['machines']) != {SOURCE[:3].hex()}:
    raise RuntimeError('Default machine differs from the shared Go-compatible identity')
# Distinct cpuset paths can change the effective PID even with private cgroup
# namespaces. Only a single shared prefix guarantees overlap in the control.
if len(set(default['effective_pids'])) == 1 and default['duplicates'] < default['checked_ids'] - LIMIT:
    raise RuntimeError('Expected overlap across 18 million IDs with a single 24-bit counter space')
if default['duplicates']:
    control_status = 'reproduced'
    print(f"PASS default collision control, {default['duplicates']:,} duplicates", file=sys.stderr)
else:
    control_status = 'inconclusive'
    print("INCONCLUSIVE default collision control, effective PIDs differ", file=sys.stderr)

enabled = ['XID_CONTAINER_MODE=1']
container = summarize(replicas([(host, enabled) for host in HOSTS], COUNT))
expected = [hashlib.sha256(b'xid:container:v1\0' + SOURCE + h.encode()).hexdigest()[:6] for h in HOSTS]
if container['machines'] != expected or len(set(expected)) != len(HOSTS) or container['duplicates']:
    raise RuntimeError('Container mode failed to isolate different hostnames')

same, override = replicas([(HOSTS[0], enabled), (HOSTS[0], enabled + ['XID_MACHINE_ID=66051'])], 1)
if same['machine'] != expected[0] or override['machine'] != '010203':
    raise RuntimeError('Unexpected repeated hostname or explicit machine override')

print("PASS distinct hostnames, 0 container-mode duplicates", file=sys.stderr)
print(json.dumps({'php': off[0]['php'], 'xid': off[0]['xid'], 'timestamp': SECOND,
                  'containers': len(HOSTS), 'ids_per_container': COUNT,
                  'control_status': control_status,
                  'default': default, 'container': container, 'same_hostname_matches': True,
                  'override': override['machine']}))
