--TEST--
Packed XID batches preserve order, duplicates, references and raw bytes
--FILE--
<?php
declare(strict_types=1);
use Xid\Id;
require __DIR__ . '/assert.inc';

check(Id::bytesToStrings(bytes: '') === [], 'empty records');
check(Id::stringsToBytes(texts: []) === '', 'empty list');
$zero = str_repeat("\0", 12);
$ones = str_repeat("\xff", 12);
$sample = '9m4e2mr0ui3e8a215n4g';
$packed = $zero . $ones . hex2bin('4d88e15b60f486e428412dc9') . $zero;
$texts = [str_repeat('0', 20), str_repeat('v', 19).'g', $sample, str_repeat('0', 20)];
check(Id::bytesToStrings($packed) === $texts, 'ordered canonical text');
check(Id::stringsToBytes($texts) === $packed, 'full byte range');
foreach ([1, 2, 3, 64, 1025] as $n) {
    $bytes = str_repeat($packed, $n);
    $list = Id::bytesToStrings($bytes);
    check(array_is_list($list) && count($list) === $n * 4 && Id::stringsToBytes($list) === $bytes, 'size '.$n);
}

// A valid list can have a non-packed internal representation.
$list = ['removed' => null, &$sample];
unset($list['removed']);
check(Id::stringsToBytes($list) === Id::stringToBytes($sample), 'list with a reference');
$encoded = Id::stringsToBytes($list);
$sample[0] = 'a';
check($encoded === substr($packed, 24, 12), 'copied reference');
foreach ([1, 11, 13, 23, 25] as $size) {
    rejects(ValueError::class, fn () => Id::bytesToStrings(str_repeat('0', $size)));
}
rejects(TypeError::class, fn () => Id::bytesToStrings([]));
rejects(TypeError::class, fn () => Id::stringsToBytes(''));
foreach ([[1 => $sample], ['key' => $sample], [0 => $sample, 2 => $sample]] as $bad) {
    rejects(ValueError::class, fn () => Id::stringsToBytes($bad));
}
foreach ([123, null, Id::nil(), [], new stdClass()] as $bad) {
    rejects(TypeError::class, fn () => Id::stringsToBytes([$sample, $bad]));
}
foreach (['', $sample . '0', strtoupper($sample), substr($sample, 0, 19).'h', "\0".substr($sample, 1)] as $bad) {
    try {
        Id::stringsToBytes([$sample, $bad, $sample]);
        throw new RuntimeException('invalid element accepted');
    } catch (ValueError $error) {
        check(str_contains($error->getMessage(), 'index 1'), 'position of invalid ID');
    }
}
check(Id::stringsToBytes($texts) === $packed, 'subsequent conversion');
echo "ok\n";
?>
--EXPECT--
ok
