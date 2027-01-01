#include "xid_core.h"

#include <inttypes.h>
#include <stdio.h>
#include <stdlib.h>

// Deterministic xorshift32 stream so a failing iteration can be replayed.
static uint32_t state = 0x528bb20a;

static uint32_t next_random(void)
{
    state ^= state << 13;
    state ^= state >> 17;
    state ^= state << 5;
    return state;
}

// Independent bit-stream decoder. Do not share the production lookup table.
static bool reference(uint8_t *raw, const uint8_t *s)
{
    uint32_t window = 0;
    int bits = 0;
    for (int i = 0; i < 20; ++i) {
        unsigned c = s[i];
        if (c >= '0' && c <= '9') {
            c -= '0';
        } else if (c >= 'a' && c <= 'v') {
            c = c - 'a' + 10;
        } else {
            return false;
        }
        window = (window << 5) | c;
        bits += 5;
        if (bits >= 8) {
            bits -= 8;
            *raw++ = (uint8_t) (window >> bits);
        }
    }
    return (window & 15) == 0;
}

static bool fuzz_case(uint64_t i, const uint8_t table[256])
{
    uint8_t raw[XID_BYTES], decoded[XID_BYTES], expected[XID_BYTES], text[XID_CHARS];
    for (int j = 0; j < XID_BYTES; ++j) {
        raw[j] = (uint8_t) next_random();
    }
    xid_encode((char *) text, raw);
    if (!reference(expected, text) || memcmp(expected, raw, XID_BYTES) ||
        !xid_decode(decoded, text, table) || memcmp(decoded, raw, XID_BYTES)) {
        return false;
    }

    // Exercise both canonical mutations and malformed inputs, including NULs.
    if (i % 3 == 0) {
        for (int j = 0; j < XID_CHARS; ++j) {
            text[j] = (uint8_t) next_random();
        }
    } else if (i % 3 == 1) {
        int edits = 1 + next_random() % 4;
        while (edits--) {
            unsigned index = next_random() % XID_CHARS;
            text[index] = (uint8_t) next_random();
        }
    } else {
        unsigned index = next_random() % XID_CHARS;
        text[index] = "0123456789abcdefghijklmnopqrstuv"[next_random() & 31];
    }
    bool valid = reference(expected, text);
    return xid_decode(decoded, text, table) == valid && (!valid || !memcmp(decoded, expected, XID_BYTES));
}

int main(int argc, char **argv)
{
    if (argc != 2) {
        return 1;
    }
    uint64_t count = strtoull(argv[1], NULL, 10);
    uint8_t table[256];
    xid_init_table(table);
    for (uint64_t i = 0; i < count; ++i) {
        uint32_t seed = state;
        if (!fuzz_case(i, table)) {
            fprintf(stderr, "Codec mismatch at case %" PRIu64 ", seed 0x%08" PRIx32 "\n", i, seed);
            return 1;
        }
    }
    printf("PASS %" PRIu64 " random vectors and %" PRIu64 " mutated or binary inputs\n", count, count);
    return 0;
}
