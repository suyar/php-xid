<?php

declare(strict_types=1);

use Xid\Id;

$timestamp = (int)$argv[1];
$count = (int)$argv[2];
if (getmypid() !== 1) {
    throw new RuntimeException('Expected a private PID namespace and PHP as PID 1');
}

// Wait for all peers before starting. The supplied second is independent of scheduling.
echo "ready\n";
fflush(STDOUT);
if (fgets(STDIN) !== "go\n") {
    throw new RuntimeException('Container test aborted');
}

$id = Id::generate($timestamp);
$machine = $id->machine();
$pid = $id->pid();
$start = $id->counter();
$prefix = pack('N', $timestamp) . $machine . pack('n', $pid);
for ($i = 0; $i < $count; ++$i) {
    if ($i !== 0) {
        $id = ($i & 1) ? Id::fromString(Id::generateString($timestamp)) : Id::generate($timestamp);
    }
    if ($id->bytes() !== $prefix . substr(pack('N', $start + $i), 1)) {
        throw new RuntimeException("Unexpected identifier at index $i");
    }
}
echo json_encode([
    'php' => PHP_VERSION, 'xid' => phpversion('xid'), 'host' => gethostname(),
    'machine' => bin2hex($machine), 'pid' => $pid, 'start' => $start, 'count' => $count,
], JSON_THROW_ON_ERROR), PHP_EOL;
