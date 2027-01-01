--TEST--
Signed zero is a valid decimal machine override
--ENV--
XID_MACHINE_ID=-000
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
check(Id::generate()->machine() === "\0\0\0", 'negative zero');
echo "ok\n";
?>
--EXPECT--
ok
