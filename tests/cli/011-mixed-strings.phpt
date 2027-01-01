--TEST--
Mixed ID and string comparisons are binary in both directions
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

$first = '0e000000000000000010';
$second = '0e000000000000000020';
$a = Id::fromString($first);
$b = Id::fromString($second);
check($a != $b && $a != $second && $second != $a, 'distinct numeric-looking IDs');
check($a == $first && $first == $a, 'same text');
foreach ([$first, $second, '0', '', substr($first, 0, 19), "$first\0", "\xff", strtoupper($first)] as $text) {
    $cmp = strcmp($first, $text) <=> 0;
    check(($a <=> $text) === $cmp && ($text <=> $a) === -$cmp, 'binary order');
    check(($a == $text) === ($cmp === 0) && ($text == $a) === ($cmp === 0), 'binary equality');
}
check($a == true && $a != false && $a != null, 'non-string Zend comparisons');
echo "ok\n";
?>
--EXPECT--
ok
