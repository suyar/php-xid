<?php

declare(strict_types=1);

use Swoole\Thread;
use Swoole\Thread\Barrier;
use Swoole\Thread\Map;
use Xid\Id;

const THREADS = 4;
const FIXED_TIME = 1700000000;

if (!Thread::getInfo()['is_main_thread']) {
    [$index, $barrier, $results] = Thread::getArguments();
    $barrier->wait();
    try {
        $results[$index] = '0' . Id::generateString(FIXED_TIME);
    } catch (Error $e) {
        if ($e->getMessage() !== 'XID_CONTAINER_MODE requires a non-empty system hostname') {
            throw $e;
        }
        $results[$index] = '1' . Id::generateString(FIXED_TIME);
    }
    return;
}

require __DIR__ . '/../cli/assert.inc';
require __DIR__ . '/../cli/identity.inc';
check(PHP_ZTS && str_starts_with(PHP_VERSION, $argv[1] . '.') && swoole_version() === $argv[2], 'ZTS runtime');

$barrier = new Barrier(THREADS);
$results = new Map();
for ($i = 0; $i < THREADS; ++$i) {
    $threads[] = new Thread(__FILE__, $i, $barrier, $results);
}
foreach ($threads as $thread) {
    check($thread->join() && $thread->getExitStatus() === 0, 'thread completion');
}
check(count($results) === THREADS, 'all concurrent callers returned');

// The successful publisher must also supply the next ID in the main thread.
$next = Id::generate(FIXED_TIME);
check($next->machine() === xidExpectedMachine(true), 'container machine');
$retries = 0;
$seen = [];
foreach ($results->values() as $result) {
    $retries += (int)$result[0];
    $id = Id::fromString(substr($result, 1));
    check(substr($id->bytes(), 0, 9) === substr($next->bytes(), 0, 9), 'shared timestamp, machine and PID');
    $seen[$id->counter()] = true;
}
check($retries === (int)getenv('FIXTURE_FAIL_HOST_ONCE'), 'exact initialization retry count');
for ($i = 1; $i <= THREADS; ++$i) {
    check(isset($seen[($next->counter() - $i) & 0xffffff]), 'one uninterrupted counter sequence');
}
