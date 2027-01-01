--TEST--
JSON decoding, JSON error state and UTC date conversion across timestamp boundaries
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

date_default_timezone_set('Asia/Shanghai');
foreach ([0, 1, 1700000000, 2147483648, 0xffffffff] as $seconds) {
    $id = Id::generate($seconds);
    $date = $id->toDateTime();
    check($date instanceof DateTimeImmutable && $date->getTimestamp() === $seconds, 'exact timestamp');
    check($date->getOffset() === 0 && $date->format('u') === '000000', 'UTC, whole seconds');
    check(Id::fromJson(json: json_encode($id, JSON_THROW_ON_ERROR)) == $id, 'JSON roundtrip');
}
check(Id::fromJson(" null\n")->isNil(), 'null');
check(Id::fromJson('"\\u0039m4e2mr0ui3e8a215n4g"') == Id::fromString('9m4e2mr0ui3e8a215n4g'), 'escape');
json_decode('[');
$error = json_last_error();
foreach (['', 'nul', 'null x', '"unterminated', '"a' . chr(255) . '"'] as $invalid) {
    rejects(JsonException::class, fn () => Id::fromJson($invalid));
}
// rs/xid #125: stripping the outer bytes would turn both into valid IDs.
foreach (['true', '0', '[]', '{"id":1}', '""', '"9m4e2mr0ui3e8a215n4v"',
          '1111111111111111111101', '[11111111111111111110]'] as $json) {
    rejects(ValueError::class, fn () => Id::fromJson($json));
}
rejects(TypeError::class, fn () => Id::fromJson(null));
check(json_last_error() === $error, 'preserve global JSON error');
echo "ok\n";
?>
--EXPECT--
ok
