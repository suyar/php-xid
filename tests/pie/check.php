<?php

declare(strict_types=1);

use Xid\Id;

// A new process without -d extension=... must load the module enabled by PIE.
if (!str_starts_with(PHP_VERSION . '.', $argv[1] . '.') || PHP_INT_SIZE !== 8 ||
    !extension_loaded('xid') || phpversion('xid') !== $argv[2]) {
    throw new RuntimeException('Wrong PHP build or PIE did not enable the expected xid version');
}

$first = Id::generate(1234567890);
$second = Id::fromString(Id::generateString(1234567890));
if ($second->timestamp() !== 1234567890 || $second->counter() !== (($first->counter() + 1) & 0xffffff)) {
    throw new RuntimeException('XID generation failed after installation');
}
if (bin2hex(Id::fromString('9m4e2mr0ui3e8a215n4g')->bytes()) !== '4d88e15b60f486e428412dc9') {
    throw new RuntimeException('Go fixture mismatch after installation');
}
if (Id::bytesToIds($first->bytes() . $second->bytes()) != [$first, $second]) {
    throw new RuntimeException('Binary batch round trip failed after installation');
}

printf("PIE verified ext-xid %s on PHP %s %s\n", phpversion('xid'), PHP_VERSION, PHP_ZTS ? 'ZTS' : 'NTS');
