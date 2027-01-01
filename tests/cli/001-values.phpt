--TEST--
rs/xid binary fields, text conversion, JSON and nullable database values
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

$raw = hex2bin('4d88e15b60f486e428412dc9');
$text = '9m4e2mr0ui3e8a215n4g';
$id = Id::fromBytes($raw);
check($id instanceof Stringable && $id instanceof JsonSerializable, 'interfaces');
check($id->timestamp() === 1300816219, 'timestamp');
check($id->machine() === hex2bin('60f486'), 'machine');
check($id->pid() === 0xe428 && $id->counter() === 4271561, 'pid and counter');
check($id->bytes() === $raw && (string)$id === $text, 'encode');
check(Id::fromString(text: $text)->bytes() === $raw, 'decode');
check(Id::bytesToString(bytes: $raw) === $text && Id::stringToBytes(text: $text) === $raw, 'direct conversion');
$binary = str_repeat("\0\xff", 6);
check(Id::stringToBytes(Id::bytesToString($binary)) === $binary, 'binary round trip');
check(!$id->isNil() && !$id->isZero(), 'nonzero');
check($id->toNullableString() === $text && Id::fromNullableString($text) == $id, 'nullable');
$zero = Id::nil();
check($zero->isZero() && $zero->isNil() && Id::fromNullableString(null) == $zero, 'nil');
check((string)$zero === str_repeat('0', 20) && $zero->bytes() === str_repeat("\0", 12), 'nil bytes');
check($zero->toNullableString() === null, 'SQL NULL');
check(json_encode([$id, $zero], JSON_THROW_ON_ERROR) === '["' . $text . '",null]', 'JSON');
$max = Id::fromBytes(str_repeat("\xff", 12));
check($max->timestamp() === 4294967295 && $max->pid() === 65535, 'unsigned fields');
check($max->counter() === 16777215 && (string)$max === str_repeat('v', 19) . 'g', 'max');
echo "ok\n";
?>
--EXPECT--
ok
