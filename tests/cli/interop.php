<?php

declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/assert.inc';
require __DIR__ . '/identity.inc';

check(str_starts_with(PHP_VERSION, $argv[2] . '.'), 'unexpected PHP version');
// The v1.6.0 reference predates the optional machine override.
putenv('XID_MACHINE_ID');
putenv('XID_CONTAINER_MODE');
verifyGoIdentity(Id::generate(), $argv[3]);
echo "PHP and Go agree on machine ID and PID mask\n";
$dir = $argv[1];
$valid = file("$dir/vectors", FILE_IGNORE_NEW_LINES);
check(count($valid) === 4096, 'fixture count');
$packed = '';
$texts = [];
foreach ($valid as $line) {
    [$hex, $text] = explode(' ', $line);
    $raw = hex2bin($hex);
    $packed .= $raw;
    $texts[] = $text;
    $id = Id::fromString($text);
    check($id->bytes() === $raw && (string)Id::fromBytes($raw) === $text, $line);
    check(Id::stringToBytes($text) === $raw && Id::bytesToString($raw) === $text, 'direct ' . $line);
    check($id->timestamp() === unpack('N', $raw)[1] && $id->machine() === substr($raw, 4, 3)
        && $id->pid() === unpack('n', $raw, 7)[1]
        && $id->counter() === unpack('N', "\0" . substr($raw, 9))[1], 'fields ' . $line);
}
check(Id::bytesToStrings($packed) === $texts, 'batch encoder vs 4096 Go texts');
check(Id::stringsToBytes($texts) === $packed, 'batch decoder vs 4096 Go raw IDs');
$cases = file("$dir/mutations", FILE_IGNORE_NEW_LINES);
check(count($cases) === 5120, 'mutation count');
foreach ($cases as $line) {
    [$hex, $expected] = explode(' ', $line);
    $text = hex2bin($hex);
    if ($expected === '-') {
        rejects(ValueError::class, fn () => Id::fromString($text));
        rejects(ValueError::class, fn () => Id::stringToBytes($text));
    } else {
        check(bin2hex(Id::fromString($text)->bytes()) === $expected, $line);
        $raw = hex2bin($expected);
        check(Id::stringToBytes($text) === $raw && Id::bytesToString($raw) === $text, 'direct ' . $line);
    }
}
echo "PHP verified 4096 Go vectors and 5120 mutations\n";

// Keep seconds fixed so a duplicate counter cannot hide behind a changing timestamp.
$out = fopen("$dir/php-ids", 'wb');
for ($i = 0; $i < 4096; ++$i) {
    $id = $i % 2 ? Id::generate(1700000000) : Id::fromString(Id::generateString(1700000000));
    fprintf($out, "%s %s\n", bin2hex($id->bytes()), (string)$id);
}
fclose($out);
