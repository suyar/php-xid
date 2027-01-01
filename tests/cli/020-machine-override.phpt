--TEST--
Machine override validation is lazy, repeatable on error and cached on success
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

foreach (['-', '+', '--0', '+-1', '-1', '-001', ' 1', '1 ', "1\n", '1.0', '1e2', '0x10',
          '12_34', '16777216', '4294967296', str_repeat('9', 256)] as $value) {
    check(putenv("XID_MACHINE_ID=$value"), 'configure invalid override');
    rejects(ValueError::class, fn () => Id::generate());
    rejects(ValueError::class, fn () => Id::generateString());
}
check(Id::fromString('9m4e2mr0ui3e8a215n4g')->machine() === "\x60\xf4\x86", 'parsing independent of override');
putenv('XID_MACHINE_ID=+' . str_repeat('0', 64) . '66051');
$first = Id::fromString(Id::generateString(1));
check($first->machine() === "\x01\x02\x03", 'decimal, big endian, no hashing');
putenv('XID_MACHINE_ID=invalid');
$next = Id::generate(2);
check($next->machine() === $first->machine(), 'cached machine');
check($next->counter() === (($first->counter() + 1) & 0xffffff), 'cached counter');
echo "ok\n";
?>
--EXPECT--
ok
