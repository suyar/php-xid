<?php

declare(strict_types=1);

function encodePhp(string $input): string
{
    if (strlen($input) !== 12) {
        throw new ValueError('Expected 12 bytes');
    }
    $a = '0123456789abcdefghijklmnopqrstuv';
    [, $w0, $w1, $w2] = unpack('N3', $input);
    return $a[($w0 >> 27) & 31]
        . $a[($w0 >> 22) & 31]
        . $a[($w0 >> 17) & 31]
        . $a[($w0 >> 12) & 31]
        . $a[($w0 >> 7) & 31]
        . $a[($w0 >> 2) & 31]
        . $a[(($w0 << 3) | ($w1 >> 29)) & 31]
        . $a[($w1 >> 24) & 31]
        . $a[($w1 >> 19) & 31]
        . $a[($w1 >> 14) & 31]
        . $a[($w1 >> 9) & 31]
        . $a[($w1 >> 4) & 31]
        . $a[(($w1 << 1) | ($w2 >> 31)) & 31]
        . $a[($w2 >> 26) & 31]
        . $a[($w2 >> 21) & 31]
        . $a[($w2 >> 16) & 31]
        . $a[($w2 >> 11) & 31]
        . $a[($w2 >> 6) & 31]
        . $a[($w2 >> 1) & 31]
        . $a[($w2 << 4) & 31];
}
