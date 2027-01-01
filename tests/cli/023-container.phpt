--TEST--
Container mode uses the system hostname once and preserves the PID and sequence
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
require __DIR__ . '/identity.inc';

putenv('XID_MACHINE_ID');
putenv('XID_CONTAINER_MODE=1');
putenv('HOSTNAME=spoofed-host-name');
$first = Id::fromString(Id::generateString(42));
check($first->machine() === xidExpectedMachine(true), 'mixed machine');
$cpuset = PHP_OS_FAMILY === 'Linux' ? (string) @file_get_contents('/proc/self/cpuset') : '';
$pid = (getmypid() ^ (strlen($cpuset) > 1 ? crc32($cpuset) : 0)) & 0xffff;
check($first->pid() === $pid, 'unchanged effective PID');
putenv('XID_CONTAINER_MODE=0');
putenv('XID_MACHINE_ID=42');
$next = Id::generate(43);
check($next->machine() === $first->machine(), 'cached identity');
check($next->counter() === (($first->counter() + 1) & 0xffffff), 'shared counter');
echo "ok\n";
?>
--EXPECT--
ok
