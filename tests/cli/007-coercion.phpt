--TEST--
Weak scalar coercion, Stringable factories and exceptions during conversion
--FILE--
<?php
declare(strict_types=0);
use Xid\Id;
require __DIR__ . '/assert.inc';

check(Id::generate('123')->timestamp() === 123, 'integer string');
check(Id::fromString(Id::generateString(-1.0))->timestamp() === 0xffffffff, 'float');
$number = 123456789012;
$alias =& $number;
check(Id::fromBytes($alias)->bytes() === '123456789012' && $number === 123456789012, 'integer reference');
check(Id::bytesToString($alias) === (string)Id::fromBytes('123456789012'), 'integer bytes to text');
rejects(ValueError::class, fn () => Id::fromString($number));
rejects(ValueError::class, fn () => Id::stringToBytes($number));
rejects(TypeError::class, fn () => Id::generate('123 seconds'));
rejects(TypeError::class, fn () => Id::generateString(INF));

$id = Id::fromString('9m4e2mr0ui3e8a215n4g');
check(Id::fromString($id) == $id, 'Stringable');
check(Id::stringToBytes($id) === $id->bytes(), 'Stringable to bytes');
check(Id::fromNullableString($id) == $id, 'nullable Stringable');
$input = new class implements Stringable {
    public string $bytes = "12345678901\0";
    public function __toString(): string {
        return $this->bytes ?: throw new RuntimeException('conversion failed');
    }
};
check(Id::bytesToIds($input)[0]->bytes() === $input->bytes, 'batch Stringable');
check(Id::fromBytes($input)->bytes() === $input->bytes, 'binary Stringable');
check(Id::bytesToString($input) === (string)Id::fromBytes($input->bytes), 'binary Stringable to text');
rejects(ValueError::class, fn () => Id::fromString($input));
$input->bytes = '';
$weak = WeakReference::create($input);
foreach (['fromString', 'fromNullableString', 'fromBytes', 'bytesToIds', 'stringToBytes', 'bytesToString'] as $method) {
    rejects(RuntimeException::class, fn () => Id::$method($input));
    rejects(TypeError::class, fn () => Id::$method(new stdClass()));
}
unset($input);
check($weak->get() === null, 'failed conversion released Stringable');
echo "ok\n";
?>
--EXPECT--
ok
