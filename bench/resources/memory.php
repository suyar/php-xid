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

// Measure incremental PHP heap above the prepared input and reference output.
// Streaming includes the temporary input slice and releases each output before
// the next conversion. Validate in place without collecting a second output.
function batchPeak(string $op, string $packed, array $texts, int $size): int
{
    $count = count($texts);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage(false);
    for ($offset = 0; $offset < $count; $offset += $size) {
        $n = min($size, $count - $offset);
        if ($op === 'bytesToStrings') {
            $output = Id::bytesToStrings($n === $count ? $packed : substr($packed, $offset * 12, $n * 12));
            if (count($output) !== $n) {
                throw new RuntimeException('Unexpected text batch size');
            }
            for ($i = 0; $i < $n; ++$i) {
                if ($output[$i] !== $texts[$offset + $i]) {
                    throw new RuntimeException('Wrong text batch output');
                }
            }
        } else {
            $output = Id::stringsToBytes($n === $count ? $texts : array_slice($texts, $offset, $n));
            if (strlen($output) !== $n * 12 || substr_compare($packed, $output, $offset * 12, $n * 12) !== 0) {
                throw new RuntimeException('Wrong packed batch output');
            }
        }
        unset($output);
    }
    return memory_get_peak_usage(false) - $before;
}

function measureBatchPeak(int $count): array
{
    $packed = '';
    $texts = [];
    for ($i = 0; $i < $count; ++$i) {
        $bytes = pack('N3', 1700000000, 0x01020304, $i);
        $packed .= $bytes;
        $texts[] = Id::bytesToString($bytes);
    }
    $result = ['count' => $count, 'chunk_size' => BATCH_SIZE];
    foreach (BATCH_CONVERSIONS as $op) {
        $result[$op] = [
            'whole_bytes' => batchPeak($op, $packed, $texts, $count),
            'chunked_bytes' => batchPeak($op, $packed, $texts, BATCH_SIZE),
        ];
    }
    return $result;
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
    $result['batch_peak'] = measureBatchPeak($count);
    return $result;
}
