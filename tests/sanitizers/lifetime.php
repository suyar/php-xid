<?php
declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/../cli/assert.inc';

check(PHP_DEBUG && getenv('USE_ZEND_ALLOC') === '0', 'debug PHP with system allocator');
putenv('XID_CONTAINER_MODE=invalid');
for ($i = 0; $i < 100; ++$i) {
    rejects(ValueError::class, fn () => Id::generateString());
}
putenv('XID_CONTAINER_MODE=1');
$map = new WeakMap();
for ($i = 0; $i < 1000; ++$i) {
    $id = Id::generate();
    $cycle = new stdClass();
    $cycle->self = $cycle;
    $cycle->id = clone $id;
    $weak = WeakReference::create($cycle->id);
    $map[$cycle->id] = $id;
    unset($cycle, $id);
    gc_collect_cycles();
    check($weak->get() === null && count($map) === 0, 'collected clone and weak map entry');

    // Fail after the output buffer has been allocated and mostly filled.
    // Mutate a referenced last element and retry with the same array.
    $text = Id::generateString();
    $batch = array_fill(0, 255, $text);
    $batch[] = &$last;
    $last = substr($text, 0, 19) . 'h';
    rejects(ValueError::class, fn () => Id::stringsToBytes($batch));
    $last = Id::nil();
    rejects(TypeError::class, fn () => Id::stringsToBytes($batch));
    $last = $text;
    check(Id::bytesToStrings(Id::stringsToBytes($batch)) === $batch, 'batch retry');
}
echo "PASS debug object lifetime, weak references, failed initialization and batch retries\n";
