#ifndef XID_CORE_H
#define XID_CORE_H

#include <stdbool.h>
#include <stdint.h>
#ifdef _WIN32
# include <windows.h>
#else
# include <stdatomic.h>
# ifdef ZTS
#  include <time.h>
# endif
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

/* MSVC otherwise emits separate call frames for the codec and object
 * factory and spills the decoded 12 bytes between them. */
#if defined(_MSC_VER)
# define XID_INLINE __forceinline
#else
# define XID_INLINE inline
#endif

static const char xid_alphabet[] = "0123456789abcdefghijklmnopqrstuv";

static inline uint32_t xid_u32(const uint8_t *p)
{
    return ((uint32_t)p[0] << 24) | ((uint32_t)p[1] << 16) | ((uint32_t)p[2] << 8) | p[3];
}

static inline uint32_t xid_u24(const uint8_t *p)
{
    return ((uint32_t)p[0] << 16) | ((uint32_t)p[1] << 8) | p[2];
}

/* Write the 96-bit value in network byte order, even to an unaligned buffer. */
static inline void xid_store(uint8_t *raw, uint64_t high, uint32_t low)
{
#if defined(_MSC_VER)
    high = _byteswap_uint64(high);
    low = _byteswap_ulong(low);
#elif defined(__BYTE_ORDER__) && __BYTE_ORDER__ == __ORDER_LITTLE_ENDIAN__
    high = __builtin_bswap64(high);
    low = __builtin_bswap32(low);
#elif !defined(__BYTE_ORDER__) || __BYTE_ORDER__ != __ORDER_BIG_ENDIAN__
    for (int i = 0; i < 8; ++i) {
        raw[i] = (uint8_t)(high >> (56 - i * 8));
    }
    for (int i = 0; i < 4; ++i) {
        raw[8 + i] = (uint8_t)(low >> (24 - i * 8));
    }
    return;
#endif
    memcpy(raw, &high, 8);
    memcpy(raw + 8, &low, 4);
}

/* Index ten bits at a time. memcpy keeps unaligned, byte-addressed buffers safe. */
static char xid_pairs[1024][2];

static inline void xid_encode_time(char *s, uint32_t w0)
{
    memcpy(s,     xid_pairs[w0 >> 22], 2);
    memcpy(s + 2, xid_pairs[(w0 >> 12) & 1023], 2);
    memcpy(s + 4, xid_pairs[(w0 >> 2) & 1023], 2);
}

static inline void xid_encode_middle(char *s, uint32_t w0, uint32_t w1, uint32_t w2)
{
    memcpy(s,     xid_pairs[((w0 << 8) | (w1 >> 24)) & 1023], 2);
    memcpy(s + 2, xid_pairs[(w1 >> 14) & 1023], 2);
    memcpy(s + 4, xid_pairs[(w1 >> 4) & 1023], 2);
    memcpy(s + 6, xid_pairs[((w1 << 6) | (w2 >> 26)) & 1023], 2);
}

static inline void xid_encode_tail(char *s, uint32_t w2)
{
    memcpy(s,     xid_pairs[(w2 >> 16) & 1023], 2);
    memcpy(s + 2, xid_pairs[(w2 >> 6) & 1023], 2);
    memcpy(s + 4, xid_pairs[(w2 << 4) & 1023], 2);
}

static inline void xid_encode(char *s, const uint8_t *p)
{
    uint32_t w0 = xid_u32(p), w1 = xid_u32(p + 4), w2 = xid_u32(p + 8);
    xid_encode_time(s, w0);
    xid_encode_middle(s + 6, w0, w1, w2);
    xid_encode_tail(s + 14, w2);
}

#if defined(XID_SSE2) || defined(XID_NEON)
/* The final four characters encode 16 bits. Pre-shift the valid digits and
 * reserve the high bits for errors, including non-canonical padding. */
static uint32_t xid_tail[4][256];
#else
static uint8_t xid_table[256];
#endif

static inline void xid_init_tables(void)
{
    for (int i = 0; i < 1024; ++i) {
        xid_pairs[i][0] = xid_alphabet[i >> 5];
        xid_pairs[i][1] = xid_alphabet[i & 31];
    }
#if defined(XID_SSE2) || defined(XID_NEON)
    memset(xid_tail, 0xff, sizeof(xid_tail));
    for (uint32_t i = 0; i < 32; ++i) {
        unsigned char c = xid_alphabet[i];
        xid_tail[0][c] = i << 11;
        xid_tail[1][c] = i << 6;
        xid_tail[2][c] = i << 1;
    }
    xid_tail[3]['0'] = 0;
    xid_tail[3]['g'] = 1;
#else
    memset(xid_table, 0xff, sizeof(xid_table));
    for (int i = 0; i < 32; i++) {
        xid_table[(unsigned char)xid_alphabet[i]] = (uint8_t)i;
    }
#endif
}

#if defined(XID_SSE2) || defined(XID_NEON)
/* The first 16 digits form four groups of 20 bits. Each byte must belong to
 * one of two disjoint ASCII ranges. The last four bytes stay scalar so no
 * vector load can read past the caller's 20-byte input. */
static XID_INLINE uint32_t xid_decode16(uint64_t blocks[2], const uint8_t *s)
{
#ifdef XID_SSE2
    __m128i bytes = _mm_loadu_si128((const __m128i *)s);
    __m128i digits = _mm_sub_epi8(bytes, _mm_set1_epi8('0'));
    __m128i letters = _mm_sub_epi8(bytes, _mm_set1_epi8('a'));
    /* Invalid bytes set the sign bit in both saturated sums. */
    __m128i bad = _mm_min_epu8(_mm_adds_epu8(digits, _mm_set1_epi8(128 - 10)),
                               _mm_adds_epu8(letters, _mm_set1_epi8(128 - 22)));
    __m128i values = _mm_min_epu8(digits, _mm_add_epi8(letters, _mm_set1_epi8(10)));
    __m128i pairs = _mm_or_si128(_mm_slli_epi16(_mm_and_si128(values, _mm_set1_epi16(31)), 5),
                                  _mm_srli_epi16(values, 8));
    __m128i quads = _mm_madd_epi16(pairs, _mm_set1_epi32(0x00010400));
    /* Each lane holds B << 32 | A. Place A and B consecutively in bits 51..12. */
    __m128i packed = _mm_or_si128(_mm_slli_epi64(quads, 32), _mm_srli_epi64(quads, 20));
    _mm_storeu_si128((__m128i *)blocks, packed);
    return (uint32_t)_mm_movemask_epi8(bad);
#else
    uint8x16_t bytes = vld1q_u8(s);
    uint8x16_t digits = vsubq_u8(bytes, vdupq_n_u8('0'));
    uint8x16_t letters = vsubq_u8(bytes, vdupq_n_u8('a'));
    uint8x16_t good = vorrq_u8(vcltq_u8(digits, vdupq_n_u8(10)), vcltq_u8(letters, vdupq_n_u8(22)));
    uint16x8_t values = vreinterpretq_u16_u8(vminq_u8(digits, vaddq_u8(letters, vdupq_n_u8(10))));
    /* SLI keeps the low digit and inserts the preceding one above it.
     * Only the low 10 bits of a pair and 20 bits of a quad are needed.
     * Discard the spare bits once, before joining two quads. */
    uint16x8_t pairs = vsliq_n_u16(vshrq_n_u16(values, 8), values, 5);
    uint32x4_t wide = vreinterpretq_u32_u16(pairs);
    uint32x4_t quads = vsliq_n_u32(vshrq_n_u32(wide, 16), wide, 10);
    uint64x2_t lanes = vreinterpretq_u64_u32(vandq_u32(quads, vdupq_n_u32(0xfffff)));
    vst1q_u64(blocks, vsliq_n_u64(vshrq_n_u64(lanes, 20), lanes, 32));
    return vminvq_u8(good) ^ 255u;
#endif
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
static XID_INLINE bool xid_decode(uint8_t *raw, const uint8_t *s)
{
#if defined(XID_SSE2) || defined(XID_NEON)
    uint32_t tail = xid_tail[0][s[16]] | xid_tail[1][s[17]] |
                    xid_tail[2][s[18]] | xid_tail[3][s[19]];
    uint64_t blocks[2];
    uint32_t invalid = xid_decode16(blocks, s);
    uint64_t high = (blocks[0] << 12) | (blocks[1] >> 28);
    uint32_t low = ((uint32_t)blocks[1] << 4) | tail;
    xid_store(raw, high, low);
    return (invalid | (tail >> 16)) == 0;
#else
    const uint8_t *table = xid_table;
    uint8_t a = table[s[16]], b = table[s[17]], c = table[s[18]], d = table[s[19]];
    uint8_t invalid = xid_decode_block(raw, s, table);
    invalid |= xid_decode_block(raw + 5, s + 8, table);
    raw[10] = (a << 3) | (b >> 2);
    raw[11] = (b << 6) | (c << 1) | (d >> 4);
    invalid |= a | b | c | d;
    return ((invalid & 0x80) | (d & 15)) == 0;
#endif
}

typedef struct {
#ifdef _WIN32
    volatile LONG owner;
#else
    _Atomic int owner;
#endif
    uint32_t prefix;  /* Machine and the high PID byte. */
    uint32_t pid_low; /* Low PID byte above the 24-bit counter. */
    char middle[4][8];
    /* Keep writes to the shared counter off the cache line holding the
     * read-only process identity. There is still one sequence per process. */
#ifdef _MSC_VER
    __declspec(align(64)) volatile LONG counter;
#elif defined(_WIN32)
    _Alignas(64) volatile LONG counter;
#else
    _Alignas(64) _Atomic uint32_t counter;
#endif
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
        /* Host discovery may require I/O. Yield on contention, never on
         * the normal generation path or on a child taking over after fork. */
#ifdef ZTS
        if (owner == -pid) {
# ifdef _WIN32
            Sleep(1);
# else
            const struct timespec pause = {0, 50000};
            nanosleep(&pause, NULL);
# endif
        }
#endif
        if (owner != -pid && xid_acquire(g, owner, pid)) {
            return true;
        }
        owner = xid_owner(g);
    }
    return false;
}

static inline void xid_set_owner(xid_generator *g, int owner)
{
#ifdef _WIN32
    InterlockedExchange(&g->owner, owner);
#else
    atomic_store_explicit(&g->owner, owner, memory_order_release);
#endif
}

static inline void xid_publish(xid_generator *g, int pid, const uint8_t machine[3],
                               uint16_t effective_pid, uint32_t seed)
{
    g->prefix = (xid_u24(machine) << 8) | (effective_pid >> 8);
    g->pid_low = (uint32_t)effective_pid << 24;
    /* Digits 6..13 contain two timestamp bits and 38 fixed machine/PID
     * bits. Publish all four encodings with the rest of the process state. */
    for (uint32_t i = 0; i < 4; ++i) {
        xid_encode_middle(g->middle[i], i, g->prefix, g->pid_low);
    }
#ifdef _WIN32
    InterlockedExchange(&g->counter, (LONG)seed);
#else
    atomic_store_explicit(&g->counter, seed, memory_order_relaxed);
#endif
    xid_set_owner(g, pid);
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
    xid_encode_time(s, seconds);
    memcpy(s + 6, g->middle[seconds & 3], 8);
    xid_encode_tail(s + 14, g->pid_low | (n & 0xffffff));
}

static inline void xid_next(xid_generator *g, uint32_t seconds, uint8_t *raw)
{
    uint32_t n = xid_increment(g);
    uint64_t high = ((uint64_t)seconds << 32) | g->prefix;
    uint32_t low = g->pid_low | (n & 0xffffff);
    xid_store(raw, high, low);
}

#endif
