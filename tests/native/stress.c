#include "xid_core.h"

#include <assert.h>
#include <inttypes.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/resource.h>

static void exercise(uint64_t count)
{
    const uint8_t prefix[] = {0xaa, 0xbb, 0xcc, 0xdd, 0xee};
    const uint32_t seed = UINT32_MAX - 2047;
    uint8_t table[256];
    xid_init_table(table);
    xid_generator g = {0};
    assert(xid_claim(&g, 123));
    xid_publish(&g, 123, prefix, 0xddee, seed);
    for (uint64_t i = 0; i < count; ++i) {
        // Change the timestamp before a 24-bit sequence can repeat.
        uint32_t seconds = (uint32_t) (i >> 22);
        uint8_t raw[XID_BYTES], decoded[XID_BYTES];
        char text[XID_CHARS];
        xid_next(&g, seconds, raw);
        assert(xid_u32(raw) == seconds && !memcmp(raw + 4, prefix, sizeof(prefix)));
        assert(xid_u24(raw + 9) == ((seed + i + 1) & 0xffffff));
        xid_encode(text, raw);
        assert(xid_decode(decoded, (const uint8_t *) text, table));
        assert(!memcmp(decoded, raw, sizeof(raw)));
    }
    assert(g.counter == (uint32_t) (seed + count));
}

static long peak_kib(void)
{
    struct rusage usage;
    assert(getrusage(RUSAGE_SELF, &usage) == 0);
    return usage.ru_maxrss;  // Linux reports the process high-water mark in KiB.
}

int main(int argc, char **argv)
{
    if (argc != 2) {
        return 1;
    }
    uint64_t count = strtoull(argv[1], NULL, 10);
    exercise(4096);
    long before = peak_kib();
    exercise(count);
    long after = peak_kib();
    printf("Stress IDs=%" PRIu64 " peak RSS before=%ld KiB after=%ld KiB\n", count, before, after);
    if (after - before > 4096) {
        fputs("Peak RSS grew by more than 4 MiB after warmup\n", stderr);
        return 1;
    }
    return 0;
}
