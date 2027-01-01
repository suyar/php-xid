--TEST--
Worker identity, Unix seconds, cross-second and interleaved sequence semantics
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
require __DIR__ . '/identity.inc';

// An empty override must still use the platform machine identifier.
putenv('XID_MACHINE_ID=');
putenv('XID_CONTAINER_MODE=0');
$cpuset = PHP_OS_FAMILY === 'Linux' ? (string) @file_get_contents('/proc/self/cpuset') : '';
$pid = (getmypid() ^ (strlen($cpuset) > 1 ? crc32($cpuset) : 0)) & 0xffff;
$host = xidMachineSource();
// PHP can read a finer clock than libc time() or Windows FILETIME.
// Include a clock tick in the interval without allowing a whole second of skew.
$start = time();
usleep(30000);
$first = Id::generate();
$next = Id::fromString(Id::generateString(null));
$end = time();
foreach ([$first, $next] as $id) {
    $timestamp = $id->timestamp();
    check($timestamp >= $start && $timestamp <= $end, "clock $timestamp outside [$start, $end]");
    check($id->pid() === $pid, 'effective PID');
    if ($host !== false && $host !== '') {
        check($id->machine() === substr(hash('sha256', $host, true), 0, 3), 'machine');
    }
}
check($next->counter() === (($first->counter() + 1) & 0xffffff), 'shared state');
foreach ([0, 2147483647, 2147483648, -1, 4294967296, PHP_INT_MAX, PHP_INT_MIN] as $seconds) {
    $a = Id::generate(unixSeconds: $seconds);
    $b = Id::fromString(Id::generateString(unixSeconds: $seconds));
    foreach ([$a, $b] as $id) {
        check($id->timestamp() === ($seconds & 0xffffffff), '32-bit seconds');
        check($id->counter() === (($next->counter() + 1) & 0xffffff), 'sequence');
        check($id->machine() === $first->machine() && $id->pid() === $pid, 'stable prefix');
        $next = $id;
    }
}
echo "ok\n";
?>
--EXPECT--
ok
