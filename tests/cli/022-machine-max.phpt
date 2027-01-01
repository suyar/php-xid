--TEST--
The full unsigned 24-bit machine override fits
--ENV--
XID_MACHINE_ID=16777215
XID_CONTAINER_MODE=1
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';
check(Id::generate()->machine() === "\xff\xff\xff", 'maximum machine');
echo "ok\n";
?>
--EXPECT--
ok
