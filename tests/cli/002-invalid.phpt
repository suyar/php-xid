--TEST--
Reject noncanonical base32hex, invalid lengths and types
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
$text = '9m4e2mr0ui3e8a215n4g';
foreach (['', 'c6e52g2mrqcjl44hf179', substr($text, 1), "$text\n", strtoupper($text),
          ' ' . substr($text, 1), "\0" . substr($text, 1), substr($text, 0, 19) . '=',
          substr($text, 0, 19) . 'h'] as $bad) { // Same final data bit as 'g', nonzero padding.
    rejects(ValueError::class, fn () => Id::fromString($bad));
    rejects(ValueError::class, fn () => Id::fromNullableString($bad));
    rejects(ValueError::class, fn () => Id::stringToBytes($bad));
}
foreach ([0, 1, 11, 13, 20] as $len) {
    rejects(ValueError::class, fn () => Id::fromBytes(str_repeat("\0", $len)));
    rejects(ValueError::class, fn () => Id::bytesToString(str_repeat("\0", $len)));
}
rejects(TypeError::class, fn () => Id::bytesToString(123456789012));
rejects(TypeError::class, fn () => Id::stringToBytes(Id::nil()));
rejects(TypeError::class, fn () => Id::fromString(null));
rejects(TypeError::class, fn () => Id::fromBytes([]));
rejects(TypeError::class, fn () => Id::generate('123'));
rejects(TypeError::class, fn () => Id::generateString(false));
rejects(TypeError::class, fn () => Id::fromNullableString(0));
rejects(TypeError::class, fn () => Id::nil()->compare(new stdClass()));
rejects(ArgumentCountError::class, fn () => Id::nil()->bytes('extra'));
echo "ok\n";
?>
--EXPECT--
ok
