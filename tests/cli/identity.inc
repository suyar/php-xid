<?php

declare(strict_types=1);

use Xid\Id;

// Run the pinned Go implementation in the same container, cgroup and user
// context as PHP. The host running Docker can have a different identity.
function verifyGoIdentity(Id $id, string $oracle): void
{
    $process = proc_open([$oracle, 'identity'], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the Go identity oracle');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $mask = ($id->pid() ^ getmypid()) & 0xffff;
    if (proc_close($process) !== 0 || trim($output) !== sprintf('%s %04x', bin2hex($id->machine()), $mask)) {
        throw new RuntimeException('Machine ID or effective PID mask differs from rs/xid');
    }
}
