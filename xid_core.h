#ifndef XID_CORE_H
#define XID_CORE_H

#include <stdbool.h>
#include <stdint.h>
#ifdef _WIN32
# include <windows.h>
#else
# include <stdatomic.h>
#endif
#include <string.h>

#define XID_BYTES 12
#define XID_CHARS 20

static const char xid_alphabet[] = "0123456789abcdefghijklmnopqrstuv";

static inline uint32_t xid_u32(const uint8_t *p)
{
    return ((uint32_t)p[0] << 24) | ((uint32_t)p[1] << 16) | ((uint32_t)p[2] << 8) | p[3];
}

static inline uint32_t xid_u24(const uint8_t *p)
{
    return ((uint32_t)p[0] << 16) | ((uint32_t)p[1] << 8) | p[2];
}

static inline void xid_encode(char *s, const uint8_t *p)
{
    const char *a = xid_alphabet;
    const uint32_t w0 = xid_u32(p), w1 = xid_u32(p + 4), w2 = xid_u32(p + 8);

    /* Three big-endian words, split into 5-bit groups and four trailing zero bits. */
    s[0] = a[(w0 >> 27) & 31];
    s[1] = a[(w0 >> 22) & 31];
    s[2] = a[(w0 >> 17) & 31];
    s[3] = a[(w0 >> 12) & 31];
    s[4] = a[(w0 >> 7) & 31];
    s[5] = a[(w0 >> 2) & 31];
    s[6] = a[((w0 << 3) | (w1 >> 29)) & 31];
    s[7] = a[(w1 >> 24) & 31];
    s[8] = a[(w1 >> 19) & 31];
    s[9] = a[(w1 >> 14) & 31];
    s[10] = a[(w1 >> 9) & 31];
    s[11] = a[(w1 >> 4) & 31];
    s[12] = a[((w1 << 1) | (w2 >> 31)) & 31];
    s[13] = a[(w2 >> 26) & 31];
    s[14] = a[(w2 >> 21) & 31];
    s[15] = a[(w2 >> 16) & 31];
    s[16] = a[(w2 >> 11) & 31];
    s[17] = a[(w2 >> 6) & 31];
    s[18] = a[(w2 >> 1) & 31];
    s[19] = a[(w2 << 4) & 31];
}

/* All valid values fit in five bits. Set the high bit on invalid bytes so a
 * single test catches any error, including embedded NUL and non-ASCII bytes. */
static inline void xid_init_table(uint8_t table[256])
{
    memset(table, 0xff, 256);
    for (int i = 0; i < 32; i++) {
        table[(unsigned char)xid_alphabet[i]] = (uint8_t)i;
    }
}

/* Eight digits encode five bytes. Decode as we look up the digits, and
 * accumulate invalid flags without a 20-byte staging buffer. */
static inline uint8_t xid_decode_block(uint8_t *dst, const uint8_t *s, const uint8_t table[256])
{
    uint8_t a = table[s[0]], b = table[s[1]], c = table[s[2]], d = table[s[3]];
    uint8_t e = table[s[4]], f = table[s[5]], g = table[s[6]], h = table[s[7]];
    dst[0] = (a << 3) | (b >> 2);
    dst[1] = (b << 6) | (c << 1) | (d >> 4);
    dst[2] = (d << 4) | (e >> 1);
    dst[3] = (e << 7) | (f << 2) | (g >> 3);
    dst[4] = (g << 5) | h;
    return a | b | c | d | e | f | g | h;
}

/* The caller must discard raw when the input is not canonical. */
static inline bool xid_decode(uint8_t *raw, const uint8_t *s, const uint8_t table[256])
{
    uint8_t invalid = xid_decode_block(raw, s, table);
    invalid |= xid_decode_block(raw + 5, s + 8, table);
    uint8_t a = table[s[16]], b = table[s[17]], c = table[s[18]], d = table[s[19]];
    raw[10] = (a << 3) | (b >> 2);
    raw[11] = (b << 6) | (c << 1) | (d >> 4);
    invalid |= a | b | c | d;
    return ((invalid & 0x80) | (d & 15)) == 0;
}

typedef struct {
#ifdef _WIN32
    volatile LONG owner;
    volatile LONG counter;
#else
    _Atomic int owner;
    _Atomic uint32_t counter;
#endif
    uint8_t prefix[5];
} xid_generator;

/* Interlocked operations also cover PHP SDKs built with MSVC before C11 atomics. */
static inline int xid_owner(xid_generator *g)
{
#ifdef _WIN32
    return InterlockedCompareExchange(&g->owner, 0, 0);
#else
    return atomic_load_explicit(&g->owner, memory_order_acquire);
#endif
}

static inline bool xid_acquire(xid_generator *g, int owner, int pid)
{
#ifdef _WIN32
    return InterlockedCompareExchange(&g->owner, -pid, owner) == owner;
#else
    return atomic_compare_exchange_weak(&g->owner, &owner, -pid);
#endif
}

/* A positive owner publishes initialized state. Only -pid is in progress for
 * our process. A child may replace either state copied by fork from the parent. */
static inline bool xid_claim(xid_generator *g, int pid)
{
    int owner = xid_owner(g);
    while (owner != pid) {
        if (owner != -pid && xid_acquire(g, owner, pid)) {
            return true;
        }
        owner = xid_owner(g);
    }
    return false;
}

static inline void xid_publish(xid_generator *g, int pid, const uint8_t machine[3],
                               uint16_t effective_pid, uint32_t seed)
{
    memcpy(g->prefix, machine, 3);
    g->prefix[3] = effective_pid >> 8;
    g->prefix[4] = effective_pid;
#ifdef _WIN32
    InterlockedExchange(&g->counter, (LONG)seed);
    InterlockedExchange(&g->owner, pid);
#else
    atomic_store_explicit(&g->counter, seed, memory_order_relaxed);
    atomic_store_explicit(&g->owner, pid, memory_order_release);
#endif
}

static inline void xid_next(xid_generator *g, uint32_t seconds, uint8_t *raw)
{
#ifdef _WIN32
    uint32_t n = (uint32_t)InterlockedIncrement(&g->counter);
#else
    uint32_t n = atomic_fetch_add_explicit(&g->counter, 1, memory_order_relaxed) + 1u;
#endif
    raw[0] = seconds >> 24;
    raw[1] = seconds >> 16;
    raw[2] = seconds >> 8;
    raw[3] = seconds;
    memcpy(raw + 4, g->prefix, sizeof(g->prefix));
    raw[9] = n >> 16;
    raw[10] = n >> 8;
    raw[11] = n;
}

#endif
