<?php

declare(strict_types=1);

use Swoole\Coroutine;
use Swoole\Http\Server;
use Xid\Id;

require __DIR__ . '/../bench.inc';

// Deliberately initialize in the parent. Workers must replace inherited PID and seed.
Id::generate();
$port = (int)$argv[1];
$http = new Server('127.0.0.1', $port, SWOOLE_PROCESS);
$http->set(['worker_num' => 2, 'reactor_num' => 1, 'enable_coroutine' => true]);
$http->on('WorkerStart', static function () use ($port) {
    file_put_contents("workers-$port", getmypid() . "\n", FILE_APPEND | LOCK_EX);
});
$http->on('Request', static function ($request, $response) {
    $mode = substr($request->server['request_uri'], 1);
    if ($mode === 'check') {
        // Interleave calls from concurrent requests in the same worker.
        $first = Id::generate(1700000000);
        Coroutine::sleep(0.002);
        $payload = [getmypid(), Coroutine::getCid(), (string) $first, Id::generateString(1700000000)];
    } else {
        $payload = generateXidBatch($mode);
    }
    $response->end(json_encode($payload, JSON_THROW_ON_ERROR));
});
$http->start();
