<?php

declare(strict_types=1);

use Xid\Id;

// Run each representation in a fresh process. Measure the packed PHP array
// and its live values together, then validate every value after the snapshot.
if (($argv[1] ?? '') === '--memory') {
    $kind = $argv[2];
    $count = (int)$argv[3];
    if (!in_array($kind, ['id', 'text'], true) || $count < 1 || $count > (1 << 20)) {
        throw new InvalidArgumentException('Invalid memory measurement');
    }
    $first = Id::generate()->counter();
    gc_collect_cycles();
    $before = memory_get_usage(false);
    $items = array_fill(0, $count, null);
    for ($i = 0; $i < $count; ++$i) {
        $items[$i] = $kind === 'id' ? Id::generate() : Id::generateString();
    }
    gc_collect_cycles();
    $retained = memory_get_usage(false) - $before;
    foreach ($items as $i => $item) {
        $id = $kind === 'id' ? $item : Id::fromString($item);
        if ($id->counter() !== (($first + $i + 1) & 0xffffff) || ($kind === 'text' && (string)$id !== $item)) {
            throw new RuntimeException('Invalid retained ID');
        }
    }
    echo $retained, PHP_EOL;
    exit;
}

function measureMemory(string $extension, string $go, bool $smoke): array
{
    $count = $smoke ? 4096 : 65536;
    $result = ['count' => $count];
    $php = [PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-d', "extension=$extension", __FILE__];
    foreach (['id', 'text'] as $kind) {
        foreach (['php' => $php, 'go' => [$go]] as $lang => $command) {
            $worker = startWorker([...$command, '--memory', $kind, (string)$count]);
            fclose($worker['input']);
            $raw = trim(stream_get_contents($worker['output']));
            fclose($worker['output']);
            if (proc_close($worker['process']) !== 0 || !preg_match('/^[1-9][0-9]*$/D', $raw)) {
                throw new RuntimeException("Invalid $lang $kind memory measurement");
            }
            $result[$kind][$lang] = ['retained_bytes' => (int)$raw, 'bytes_per_item' => round((int)$raw / $count, 3)];
        }
    }
    return $result;
}
