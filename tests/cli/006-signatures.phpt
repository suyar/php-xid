--TEST--
Every public method enforces its declared arity, including aliases
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
$id = Id::nil();
$valid = [
    'fromString' => (string)$id, 'stringToBytes' => (string)$id,
    'fromBytes' => $id->bytes(), 'bytesToString' => $id->bytes(),
];
$class = new ReflectionClass(Id::class);
check($class->isFinal() && $class->isInternal(), 'internal final class');
foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
    $name = $method->getName();
    $extra = array_fill(0, $method->getNumberOfParameters() + 1, $valid[$name] ?? null);
    rejects(ArgumentCountError::class, fn () => $id->$name(...$extra));
    if ($method->getNumberOfRequiredParameters()) {
        rejects(ArgumentCountError::class, fn () => $id->$name());
    }
}
rejects(TypeError::class, fn () => Id::fromNullableString([]));
rejects(TypeError::class, fn () => Id::generateString([]));
rejects(TypeError::class, fn () => $id->compare(null));
echo "ok\n";
?>
--EXPECT--
ok
