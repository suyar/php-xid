--TEST--
Timestamp conversion follows the date extension's version-specific diagnostic behavior
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

foreach (['2023-02-31', 'invalid'] as $input) {
    DateTimeImmutable::createFromFormat('!Y-m-d', $input);
    $diagnostics = DateTimeImmutable::getLastErrors();
    check(is_array($diagnostics), 'date parser produced diagnostics');
    $id = Id::nil();
    check($id->timestamp() === 0 && DateTimeImmutable::getLastErrors() === $diagnostics, 'timestamp');
    $date = $id->toDateTime();
    check($date->getTimestamp() === 0 && $date->getOffset() === 0, 'UTC epoch');
    // Before PHP 8.4 ext/date parses "@0" and replaces the last diagnostic.
    $expected = PHP_VERSION_ID < 80400 ? false : $diagnostics;
    check(DateTimeImmutable::getLastErrors() === $expected, 'date conversion');
}
echo "ok\n";
?>
--EXPECT--
ok
