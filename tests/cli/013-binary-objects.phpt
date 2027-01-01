--TEST--
Binary batches create independent IDs and preserve object lifetimes
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

check(Id::bytesToIds('') === [], 'empty batch');
rejects(TypeError::class, fn () => Id::bytesToIds([]));
foreach ([1, 11, 13, 23, 25] as $n) {
    rejects(ValueError::class, fn () => Id::bytesToIds(str_repeat('x', $n)));
}
$raw = hex2bin('4d88e15b60f486e428412dc9');
$packed = $raw . str_repeat("\0", 12) . str_repeat("\xff", 12) . $raw;
$alias =& $packed;
$objects = Id::bytesToIds(bytes: $alias);
check(array_is_list($objects) && count($objects) === 4, 'packed array');
foreach ($objects as $index => $item) {
    check($item == Id::fromBytes(substr($packed, $index * 12, 12)), 'binary order');
}
unset($item);
$packed[0] = 'x';
check($objects[0]->bytes() === $raw && $objects[1]->isNil(), 'independent storage');
check($objects[0] !== $objects[3] && $objects[0] == $objects[3], 'independent duplicate objects');

$map = new WeakMap();
$weak = WeakReference::create($objects[0]);
$map[$objects[0]] = $objects[3];
unset($objects[0]);
check($weak->get() === null && count($map) === 0, 'weak key released');
check($objects[3]->bytes() === $raw, 'equal record survives');

// Force object store growth, then collect a cycle with a real user destructor.
$owner = new class {
    public array $objects;
    public object $self;
    public static int $calls = 0;
    public function __destruct() {
        check(count($this->objects) === 4097 && $this->objects[4096]->isNil(), 'objects live in destructor');
        ++self::$calls;
    }
};
$class = $owner::class;
$owner->self = $owner;
$owner->objects = Id::bytesToIds(str_repeat("\0", 4097 * 12));
$weak = WeakReference::create($owner->objects[4096]);
$map[$owner->objects[0]] = $owner->objects[4096];
unset($owner);
gc_collect_cycles();
check($class::$calls === 1 && $weak->get() === null && count($map) === 0, 'cycle released');
echo "ok\n";
?>
--EXPECT--
ok
