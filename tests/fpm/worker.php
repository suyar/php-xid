<?php

declare(strict_types=1);

use Xid\Id;

require __DIR__ . '/../bench.inc';

$mode = $_SERVER['QUERY_STRING'];
if ($mode === 'one' || $mode === 'batch') {
    echo json_encode(generateXidBatch($mode), JSON_THROW_ON_ERROR);
    return;
}

// Keep simultaneous connections busy long enough for both workers to accept one.
if ($mode === 'multi') {
    usleep(10000);
}

$pid = getmypid();
$cpuset = (string) @file_get_contents('/proc/self/cpuset');
$expected = ($pid ^ (strlen($cpuset) > 1 ? crc32($cpuset) : 0)) & 0xffff;
$time = 1700000000;
$id = Id::generate($time);
$next = Id::fromString(Id::generateString($time));
if ($mode === 'identity') {
    require __DIR__ . '/identity.inc';
    verifyGoIdentity($id, __DIR__ . '/oracle');
}
if (PHP_SAPI !== 'fpm-fcgi' || !extension_loaded('xid') ||
    ($_SERVER['XID_MACHINE_ID'] ?? '') !== 'not-a-number' ||
    ($mode === 'multi' && $id->machine() !== "\x01\x02\x03") ||
    ($mode === 'recycle' && $id->machine() !== "\0\0\0") ||
    $id->pid() !== $expected || $next->pid() !== $expected ||
    $id->timestamp() !== $time || $next->timestamp() !== $time ||
    $id->machine() !== $next->machine() ||
    (($id->counter() + 1) & 0xffffff) !== $next->counter()) {
    throw new RuntimeException('Unexpected XID fields or inconsistent generation paths');
}

echo json_encode([
    'php' => PHP_VERSION,
    'zts' => (bool) PHP_ZTS,
    'xid' => phpversion('xid'),
    'pid' => $pid,
    'prefix' => bin2hex(substr($id->bytes(), 4, 5)),
    'counter' => $id->counter(),
    'ids' => [(string) $id, (string) $next],
], JSON_THROW_ON_ERROR);
