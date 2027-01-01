--TEST--
Container mode rejects invalid settings at initialization and accepts retry
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
require __DIR__ . '/identity.inc';

putenv('XID_MACHINE_ID');
foreach (['true', 'false', '01', '2', '-1', ' 1', "1\n"] as $value) {
    check(putenv("XID_CONTAINER_MODE=$value"), 'configure container mode');
    rejects(ValueError::class, fn () => Id::generate());
    rejects(ValueError::class, fn () => Id::generateString());
}
check(Id::fromString('9m4e2mr0ui3e8a215n4g')->machine() === "\x60\xf4\x86", 'parse independent of mode');
putenv('XID_CONTAINER_MODE=');
check(Id::generate()->machine() === xidExpectedMachine(false), 'empty mode');
echo "ok\n";
?>
--EXPECT--
ok
