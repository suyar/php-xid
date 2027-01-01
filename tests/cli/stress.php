<?php
declare(strict_types=1);

use Xid\Id;
require __DIR__ . '/assert.inc';

function exercise(int $count): void
{
    $start = Id::generate()->counter();
    for ($i = 1; $i <= $count; ++$i) {
        $seconds = 1700000000 + ($i >> 22);
        $id = Id::fromString(Id::generateString($seconds));
        check($id->counter() === (($start + $i) & 0xffffff), 'unexpected sequence');
        check($id->timestamp() === $seconds, 'unexpected timestamp');
        if (($i & 255) === 0) {
            $json = json_encode($id, JSON_THROW_ON_ERROR);
            check(Id::fromJson($json) == $id, 'JSON');
            check($id->toDateTime()->getTimestamp() === $seconds, 'UTC');
            check(Id::fromBytes((clone $id)->bytes()) == $id, 'binary');
            rejects(ValueError::class, fn () => Id::fromString('bad'));
            rejects(JsonException::class, fn () => Id::fromJson('['));
        }
    }
}

$count = (int) ($argv[1] ?? 10000);
check($count > 0, 'invalid stress count');
exercise(4096);
gc_collect_cycles();
$before = memory_get_usage();
$start = hrtime(true);
exercise($count);
$elapsed = hrtime(true) - $start;
gc_collect_cycles();
$growth = memory_get_usage() - $before;
printf("Stress %d IDs in %.3f s, live PHP memory change %+d bytes\n", $count, $elapsed / 1e9, $growth);
check($growth < 262144, 'unexpected PHP memory growth after warmup');
