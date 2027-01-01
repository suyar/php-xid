--TEST--
Mixed operators use Zend comparison rules while compare() requires an Id
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

$text = '9m4e2mr0ui3e8a215n4g';
$id = Id::fromString($text);
check($id == $text && $text == $id, 'string on either side');
check($id != 'different' && 'different' != $id, 'different string');
foreach ([new stdClass(), new DateTimeImmutable('@0')] as $other) {
    check($id != $other && $other != $id, 'unrelated class');
}
rejects(TypeError::class, fn () => $id->compare($text));
check($id->compare(Id::fromString($text)) === 0, 'same bytes');
echo "ok\n";
?>
--EXPECT--
ok
