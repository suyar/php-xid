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
$objects = Id::bytesToIds($packed);
check(count($objects) === count($texts) && array_is_list($objects), 'Go object batch size');
foreach ($objects as $i => $object) {
    check((string)$object === $texts[$i], 'batch object vs Go text');
}
unset($objects, $object);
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

// A fixed second makes the format's capacity observable on any CPU. Generate
// a full period, mixing object and string calls without retaining all IDs.
$period = 1 << 24;
$seconds = 1700000000;
$php = [(string)Id::generate($seconds), Id::generateString($seconds)];
for ($i = 2; $i < $period - 1; ++$i) {
    Id::generateString($seconds);
}
$php[] = (string)Id::generate($seconds);
$php[] = Id::generateString($seconds);
$php[] = (string)Id::generate($seconds + 1);

$process = proc_open([$argv[3], 'wrap'], [1 => ['pipe', 'w']], $pipes);
check(is_resource($process), 'start Go wrap test');
$go = [];
while (($line = fgets($pipes[1])) !== false) {
    $go[] = rtrim($line, "\r\n");
}
fclose($pipes[1]);
check(proc_close($process) === 0 && count($go) === 5, 'Go wrap checkpoints');

// PIDs and random seeds differ, so compare the exact sequence relative to
// each process's first ID. An extra second distinguishes equal counters.
foreach (['PHP' => $php, 'Go' => $go] as $runtime => $texts) {
    $first = Id::fromString($texts[0]);
    $identity = substr($first->bytes(), 4, 5);
    foreach ([0, 1, $period - 1, $period, $period + 1] as $index => $offset) {
        $timestamp = $seconds + (int)($offset > $period);
        $counter = substr(pack('N', $first->counter() + $offset), 1);
        check(Id::fromString($texts[$index])->bytes() === pack('N', $timestamp) . $identity . $counter,
            "$runtime counter at offset $offset");
    }
    check($texts[0] === $texts[3], "$runtime repeats after 2^24 increments at one second");
    check($texts[1] !== $texts[4], "$runtime differentiates equal counters across seconds");
}
echo "PHP and Go agree on the 24-bit counter period and cross-second IDs\n";
