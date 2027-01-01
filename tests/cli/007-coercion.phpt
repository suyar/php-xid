--TEST--
Weak scalar coercion, Stringable factories and exceptions during conversion
--FILE--
<?php
declare(strict_types=0);
use Xid\Id;
require __DIR__ . '/assert.inc';

check(Id::generate('123')->timestamp() === 123, 'integer string');
check(Id::fromString(Id::generateString(-1.0))->timestamp() === 0xffffffff, 'float');
check(Id::fromBytes(123456789012)->bytes() === '123456789012', 'integer bytes');
rejects(TypeError::class, fn () => Id::generate('123 seconds'));
rejects(TypeError::class, fn () => Id::generateString(INF));

$id = Id::fromString('9m4e2mr0ui3e8a215n4g');
check(Id::fromString($id) == $id, 'Stringable');
check(Id::fromNullableString($id) == $id, 'nullable Stringable');
$input = new class implements Stringable {
    public string $bytes = "12345678901\0";
    public function __toString(): string {
        return $this->bytes ?: throw new RuntimeException('conversion failed');
    }
};
check(Id::fromBytes($input)->bytes() === $input->bytes, 'binary Stringable');
rejects(ValueError::class, fn () => Id::fromString($input));
$input->bytes = '';
foreach (['fromString', 'fromNullableString', 'fromBytes'] as $factory) {
    rejects(RuntimeException::class, fn () => Id::$factory($input));
    rejects(TypeError::class, fn () => Id::$factory(new stdClass()));
}
echo "ok\n";
?>
--EXPECT--
ok
