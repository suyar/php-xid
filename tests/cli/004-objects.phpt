--TEST--
Immutable, cloneable objects with strict byte ordering even for numeric strings
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

foreach ([
    [Id::fromString('0e000000000000000010'), Id::fromString('0e000000000000000020')],
    [Id::fromBytes('0e0000000010'), Id::fromBytes('0e0000000020')],
    [Id::nil(), Id::fromBytes(str_repeat("\xff", 12))],
] as [$a, $b]) {
    $copy = clone $b;
    check($copy !== $b && $copy == $b && $copy->bytes() === $b->bytes(), 'clone');
    check($a < $b && $b > $a && $a != $b && ($a <=> $b) === -1, 'object operators');
    check($a->compare($b) === -1 && $b->compare($copy) === 0 && $b->compare($a) === 1, 'compare');
    $list = [$b, $a];
    usort($list, fn (Id $left, Id $right) => $left->compare($right));
    check($list === [$a, $b], 'sort');
}
rejects(Error::class, fn () => new Id());
rejects(Error::class, fn () => (new ReflectionMethod(Id::class, '__construct'))->invoke($a));
rejects(Error::class, fn () => $a->value = 'forbidden');
rejects(Exception::class, fn () => serialize($a));
rejects(Exception::class, fn () => unserialize('O:6:"Xid\Id":0:{}'));
echo "ok\n";
?>
--EXPECT--
ok
