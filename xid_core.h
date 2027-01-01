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

#if !defined(XID_FORCE_SCALAR) && (defined(__SSE2__) || defined(_M_X64))
# include <emmintrin.h>
# define XID_SSE2
#elif !defined(XID_FORCE_SCALAR) && defined(__aarch64__) && defined(__AARCH64EL__)
# include <arm_neon.h>
# define XID_NEON
#endif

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

/* Index ten bits at a time. memcpy keeps unaligned, byte-addressed buffers safe. */
static char xid_pairs[1024][2];

static inline void xid_encode_words(char *s, uint32_t w0, uint32_t w1, uint32_t w2)
{
    memcpy(s,      xid_pairs[w0 >> 22], 2);
    memcpy(s + 2,  xid_pairs[(w0 >> 12) & 1023], 2);
    memcpy(s + 4,  xid_pairs[(w0 >> 2) & 1023], 2);
    memcpy(s + 6,  xid_pairs[((w0 << 8) | (w1 >> 24)) & 1023], 2);
    memcpy(s + 8,  xid_pairs[(w1 >> 14) & 1023], 2);
    memcpy(s + 10, xid_pairs[(w1 >> 4) & 1023], 2);
    memcpy(s + 12, xid_pairs[((w1 << 6) | (w2 >> 26)) & 1023], 2);
    memcpy(s + 14, xid_pairs[(w2 >> 16) & 1023], 2);
    memcpy(s + 16, xid_pairs[(w2 >> 6) & 1023], 2);
    memcpy(s + 18, xid_pairs[(w2 << 4) & 1023], 2);
}

static inline void xid_encode(char *s, const uint8_t *p)
{
    xid_encode_words(s, xid_u32(p), xid_u32(p + 4), xid_u32(p + 8));
}

/* All valid values fit in five bits. Set the high bit on invalid bytes so a
 * single test catches any error, including embedded NUL and non-ASCII bytes. */
static inline void xid_init_table(uint8_t table[256])
{
    for (int i = 0; i < 1024; ++i) {
        xid_pairs[i][0] = xid_alphabet[i >> 5];
        xid_pairs[i][1] = xid_alphabet[i & 31];
    }
    memset(table, 0xff, 256);
    for (int i = 0; i < 32; i++) {
        table[(unsigned char)xid_alphabet[i]] = (uint8_t)i;
    }
}

#if defined(XID_SSE2) || defined(XID_NEON)
/* The first 16 digits form four groups of 20 bits. Each byte must belong to
 * one of two disjoint ASCII ranges. The last four bytes stay scalar so no
 * vector load can read past the caller's 20-byte input. */
static inline uint8_t xid_decode16(uint8_t *dst, const uint8_t *s)
{
    uint32_t words[4];
#ifdef XID_SSE2
    __m128i bytes = _mm_loadu_si128((const __m128i *)s);
    __m128i digits = _mm_sub_epi8(bytes, _mm_set1_epi8('0'));
    __m128i letters = _mm_sub_epi8(bytes, _mm_set1_epi8('a'));
    /* Unsigned saturated subtraction gives zero inside a valid range. */
    __m128i bad = _mm_min_epu8(_mm_subs_epu8(digits, _mm_set1_epi8(9)),
                               _mm_subs_epu8(letters, _mm_set1_epi8(21)));
    __m128i values = _mm_min_epu8(digits, _mm_add_epi8(letters, _mm_set1_epi8(10)));
    __m128i pairs = _mm_or_si128(_mm_slli_epi16(_mm_and_si128(values, _mm_set1_epi16(31)), 5),
                                  _mm_srli_epi16(values, 8));
    __m128i quads = _mm_madd_epi16(pairs, _mm_set1_epi32(0x00010400));
    _mm_storeu_si128((__m128i *)words, quads);
    int valid = _mm_movemask_epi8(_mm_cmpeq_epi8(bad, _mm_setzero_si128())) == 0xffff;
#else
    uint8x16_t bytes = vld1q_u8(s);
    uint8x16_t digits = vsubq_u8(bytes, vdupq_n_u8('0'));
    uint8x16_t letters = vsubq_u8(bytes, vdupq_n_u8('a'));
    uint8x16_t good = vorrq_u8(vcltq_u8(digits, vdupq_n_u8(10)), vcltq_u8(letters, vdupq_n_u8(22)));
    uint16x8_t values = vreinterpretq_u16_u8(vminq_u8(digits, vaddq_u8(letters, vdupq_n_u8(10))));
    uint16x8_t pairs = vorrq_u16(vshlq_n_u16(vandq_u16(values, vdupq_n_u16(31)), 5),
                                 vshrq_n_u16(values, 8));
    uint32x4_t wide = vreinterpretq_u32_u16(pairs);
    uint32x4_t quads = vorrq_u32(vshlq_n_u32(vandq_u32(wide, vdupq_n_u32(1023)), 10),
                                 vshrq_n_u32(wide, 16));
    vst1q_u32(words, quads);
    int valid = vminvq_u8(good) == 255;
#endif
    for (int i = 0; i < 2; ++i) {
        uint32_t top = (words[2*i] << 12) | (words[2*i+1] >> 8);
#ifdef _MSC_VER
        top = _byteswap_ulong(top);
#else
        top = __builtin_bswap32(top);
#endif
        memcpy(dst + 5*i, &top, 4);
        dst[5*i+4] = (uint8_t)words[2*i+1];
    }
    return (uint8_t)(valid - 1);
}
#else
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

#endif

/* The caller must discard raw when the input is not canonical. */
static inline bool xid_decode(uint8_t *raw, const uint8_t *s, const uint8_t table[256])
{
#if defined(XID_SSE2) || defined(XID_NEON)
    uint8_t invalid = xid_decode16(raw, s);
#else
    uint8_t invalid = xid_decode_block(raw, s, table);
    invalid |= xid_decode_block(raw + 5, s + 8, table);
#endif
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
    /* Only publication needs an exchange. ReadAcquire is an aligned load
     * with acquire ordering, including when MSVC uses /volatile:iso. */
    return ReadAcquire(&g->owner);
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

static inline uint32_t xid_increment(xid_generator *g)
{
#ifdef _WIN32
    return (uint32_t)InterlockedIncrement(&g->counter);
#else
    return atomic_fetch_add_explicit(&g->counter, 1, memory_order_relaxed) + 1u;
#endif
}

static inline void xid_next_text(xid_generator *g, uint32_t seconds, char *s)
{
    uint32_t n = xid_increment(g);
    xid_encode_words(s, seconds, xid_u32(g->prefix), ((uint32_t)g->prefix[4] << 24) | (n & 0xffffff));
}

static inline void xid_next(xid_generator *g, uint32_t seconds, uint8_t *raw)
{
    uint32_t n = xid_increment(g);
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
