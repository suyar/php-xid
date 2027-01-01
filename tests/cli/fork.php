<?php

declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/assert.inc';

putenv('XID_MACHINE_ID=1');
$parent = Id::generate(42);
check($parent->machine() === "\0\0\1", 'parent override');
$child = pcntl_fork();
check($child !== -1, 'fork');
if ($child === 0) {
    putenv('XID_MACHINE_ID=2');
    $cpuset = (string) @file_get_contents('/proc/self/cpuset');
    $pid = (getmypid() ^ (strlen($cpuset) > 1 ? crc32($cpuset) : 0)) & 0xffff;
    $a = Id::fromString(Id::generateString(42));
    $b = Id::generate(42);
    check($a->machine() === "\0\0\2" && $b->machine() === "\0\0\2", 'child override');
    check($a->pid() === $pid && $b->pid() === $pid, 'child pid');
    check($b->counter() === (($a->counter() + 1) & 0xffffff), 'child counter');
    $grandchild = pcntl_fork();
    check($grandchild !== -1, 'second fork');
    if ($grandchild === 0) {
        putenv('XID_MACHINE_ID=3');
        $expected = (getmypid() ^ (strlen($cpuset) > 1 ? crc32($cpuset) : 0)) & 0xffff;
        $id = Id::generate();
        check($id->pid() === $expected && $id->machine() === "\0\0\3", 'grandchild identity');
        exit(0);
    }
    check(pcntl_waitpid($grandchild, $status) === $grandchild && pcntl_wifexited($status)
        && pcntl_wexitstatus($status) === 0, 'grandchild success');
    check(Id::generate()->counter() === (($b->counter() + 1) & 0xffffff), 'child after fork');
    exit(0);
}
check(pcntl_waitpid($child, $status) === $child && pcntl_wifexited($status)
    && pcntl_wexitstatus($status) === 0, 'child success');
$next = Id::generate(42);
check($next->machine() === $parent->machine(), 'parent kept override');
check($next->pid() === $parent->pid() && $next->counter() === (($parent->counter() + 1) & 0xffffff), 'parent');
echo "Parent and child verified\n";
