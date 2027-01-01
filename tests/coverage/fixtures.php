<?php

declare(strict_types=1);

use Xid\Id;
require __DIR__ . '/../cli/assert.inc';

$machine = "machine-id\n";
$uuid = "product-uuid\n";
$host = 'worker.example';
$case = $argv[1];
[$first, $second, $hostname, $cpuset, $expected] = match ($case) {
    'machine', 'mmap', 'madvise' => [$machine, $uuid, $host, "/\n", $machine],
    'uuid', 'container-uuid' => ['', $uuid, $host, '/', $uuid],
    'hostname', 'container-host' => [null, '', $host, null, $host],
    'container-machine' => [$machine, $uuid, $host, '/', $machine],
    'random' => [null, null, null, "/docker/test\n", null],
    'empty-host' => [null, null, '', '', null],
    'error' => [':EIO:', $uuid, $host, ':EIO:', $uuid],
    'long' => [str_repeat($machine, 200), null, null, str_repeat('/x', 1025), str_repeat($machine, 200)],
    'contender' => ['loser', $uuid, $host, '/', $machine],
};
foreach (['MACHINE' => $first, 'UUID' => $second, 'HOST' => $hostname, 'CPUSET' => $cpuset] as $key => $value) {
    putenv("FIXTURE_$key" . ($value === null ? '' : "=$value"));
}

if (str_starts_with($case, 'container-')) {
    putenv('XID_CONTAINER_MODE=1');
    foreach (['FIXTURE_HOST', 'FIXTURE_HOST='] as $missing) {
        putenv($missing);
        rejects(Error::class, fn () => Id::generate());
    }
    putenv("FIXTURE_HOST=$host");
    $expected = "xid:container:v1\0" . hash('sha256', $expected, true) . $host;
}
// Failure during machine fallback or counter seeding must allow a clean retry.
putenv('FIXTURE_FAIL_RANDOM=1');
rejects(Error::class, fn () => Id::generate());
putenv('FIXTURE_FAIL_RANDOM');
$crc = $case !== 'error' && strlen($cpuset ?? '') > 1 ? crc32($cpuset) : 0;
$prefix = ($expected === null ? "\xff\xff\xfe" : substr(hash('sha256', $expected, true), 0, 3))
    . pack('n', 0x1e428 ^ $crc);

// A deterministic interleaving during entropy collection, before the first publication.
function fixture_contender(): void
{
    global $machine, $winner;
    putenv('FIXTURE_CONTENDER');
    putenv("FIXTURE_MACHINE=$machine");
    $winner = Id::generate(0);
}

if ($case === 'contender') {
    putenv('FIXTURE_CONTENDER=1');
    $secondId = Id::fromString(Id::generateString(-1));
    check($winner->bytes() === pack('N', 0) . $prefix . "\xff\xff\xff", 'winner');
} else {
    check(Id::generate(0)->bytes() === pack('N', 0) . $prefix . "\xff\xff\xff", 'first ID');
    $secondId = Id::fromString(Id::generateString(-1));
}
check($secondId->bytes() === pack('N', -1) . $prefix . "\0\0\0", 'wrap');
if ($case === 'mmap' || $case === 'madvise') {
    // With the cache disabled, every call must observe a PID change.
    putenv('FIXTURE_CHILD=1');
    $child = Id::generate(0);
    check($child->pid() === ((0x1e429 ^ $crc) & 0xffff), 'uncached PID');
    check($child->counter() === 0xffffff, 'child reseeded');
}
echo "PASS deterministic generation ($argv[1])\n";
