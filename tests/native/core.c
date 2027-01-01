#include <assert.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdbool.h>
#include <stdio.h>
#include <sys/wait.h>
#include <unistd.h>

// Force one lost claim without relying on how the OS schedules the pthreads.
// The actual compare-exchange sees the peer's write and must return false.
static atomic_int *contended_owner;

static bool claim_cas(atomic_int *owner, int *expected, int desired)
{
    if (owner == contended_owner) {
        assert(*expected == 0);
        atomic_store(owner, desired);
    }
    return atomic_compare_exchange_weak(owner, expected, desired);
}

static int claim_load(atomic_int *owner, memory_order order)
{
    int value = atomic_load_explicit(owner, order);
    if (owner == contended_owner && value < 0) {
        // Publish after the loser has read -pid. Its next load will see +pid.
        atomic_store_explicit(owner, -value, memory_order_release);
    }
    return value;
}

#pragma push_macro("atomic_compare_exchange_weak")
#pragma push_macro("atomic_load_explicit")
#undef atomic_compare_exchange_weak
#undef atomic_load_explicit
#define atomic_compare_exchange_weak claim_cas
#define atomic_load_explicit claim_load
#include "xid_core.h"
#pragma pop_macro("atomic_load_explicit")
#pragma pop_macro("atomic_compare_exchange_weak")

static void check_lost_claim(void)
{
    xid_generator g = {0};
    contended_owner = &g.owner;
    assert(!xid_claim(&g, 42));
    assert(g.owner == 42);
    contended_owner = NULL;
}

static const uint8_t sample[] = {
    0x4d, 0x88, 0xe1, 0x5b, 0x60, 0xf4, 0x86, 0xe4, 0x28, 0x41, 0x2d, 0xc9
};
static uint8_t table[256];

static void check_vector(const uint8_t *raw, const char *text)
{
    char encoded[XID_CHARS];
    uint8_t decoded[XID_BYTES];
    xid_encode(encoded, raw);
    assert(memcmp(encoded, text, XID_CHARS) == 0);
    assert(xid_decode(decoded, (const uint8_t *) text, table));
    assert(memcmp(decoded, raw, XID_BYTES) == 0);
}

static void check_codec(void)
{
    xid_init_table(table);
    check_vector(sample, "9m4e2mr0ui3e8a215n4g");
    uint8_t raw[XID_BYTES] = {0};
    check_vector(raw, "00000000000000000000");
    memset(raw, 0xff, sizeof(raw));
    check_vector(raw, "vvvvvvvvvvvvvvvvvvvg");

    // A single set bit has a known Base32 digit and position.
    char text[XID_CHARS];
    for (int bit = 0; bit < 96; ++bit) {
        memset(raw, 0, sizeof(raw));
        memset(text, '0', sizeof(text));
        raw[bit / 8] = 0x80 >> (bit % 8);
        text[bit / 5] = "g8421"[bit % 5];
        check_vector(raw, text);
    }

    for (int i = 0; i < XID_CHARS; ++i) {
        uint8_t input[] = "9m4e2mr0ui3e8a215n4g";
        for (int c = 0; c <= 255; ++c) {
            input[i] = c;
            bool valid = i == 19 ? (c == '0' || c == 'g')
                : ((c >= '0' && c <= '9') || (c >= 'a' && c <= 'v'));
            assert(xid_decode(raw, input, table) == valid);
            if (valid) {
                xid_encode(text, raw);
                assert(memcmp(text, input, sizeof(text)) == 0);
            }
        }
    }
}

static void check_fields(void)
{
    xid_generator g = {0};
    const int pid = 0x1e428;
    uint8_t raw[XID_BYTES];
    assert(xid_claim(&g, pid));
    xid_publish(&g, pid, sample + 4, (uint16_t) pid, 0x412dc8);
    assert(!xid_claim(&g, pid));
    xid_next(&g, 1300816219, raw);
    assert(memcmp(raw, sample, XID_BYTES) == 0);
    assert(xid_u32(raw) == 1300816219 && xid_u24(raw + 9) == 4271561);

    char direct[XID_CHARS], expected[XID_CHARS];
    atomic_store(&g.counter, 0x412dc8);
    xid_next_text(&g, 1300816219, direct);
    xid_encode(expected, raw);
    assert(memcmp(direct, expected, XID_CHARS) == 0);

    // Ownership uses the full PID, even when the two encoded bytes coincide.
    assert(xid_claim(&g, pid + 65536));
    xid_publish(&g, pid + 65536, sample + 4, (uint16_t) pid, 0xfffffe);
    xid_next(&g, UINT32_MAX, raw);
    assert(xid_u32(raw) == UINT32_MAX && xid_u24(raw + 9) == 0xffffff);
    xid_next(&g, 0, raw);
    assert(xid_u32(raw) == 0 && xid_u24(raw + 9) == 0 && g.counter == 0x1000000);
    xid_next(&g, 1, raw);
    assert(xid_u24(raw + 9) == 1);

    atomic_store(&g.counter, UINT32_MAX);
    xid_next(&g, 2, raw);
    assert(g.counter == 0 && xid_u24(raw + 9) == 0);
    atomic_store(&g.counter, UINT32_MAX);
    xid_next_text(&g, 2, direct);
    xid_encode(expected, raw);
    assert(memcmp(direct, expected, XID_CHARS) == 0);
}

static void check_packed_fields(void)
{
    // Exercise both sides of the PID split, unaligned writes and counter wrap.
    const uint8_t machine[] = {0xff, 0x00, 0x81};
    const uint16_t pids[] = {0, 0x00ff, 0xff00, 0xffff};
    xid_generator g = {0};
    for (size_t i = 0; i < sizeof(pids) / sizeof(pids[0]); ++i) {
        uint8_t expected[] = {0x80, 0, 0, 1, 0xff, 0, 0x81, pids[i] >> 8,
                              (uint8_t)pids[i], 0, 0, 0};
        _Alignas(8) uint8_t buf[XID_BYTES + 2];
        memset(buf, 0xa5, sizeof(buf));
        xid_publish(&g, 123, machine, pids[i], 0x00ffffff);
        xid_next(&g, 0x80000001, buf + 1);
        assert(buf[0] == 0xa5 && buf[XID_BYTES + 1] == 0xa5);
        assert(memcmp(buf + 1, expected, XID_BYTES) == 0);
        char direct[XID_CHARS], encoded[XID_CHARS];
        for (uint32_t bits = 0; bits < 4; ++bits) {
            xid_next_text(&g, 0x80000000 | bits, direct);
            expected[3] = bits;
            expected[11] = bits + 1;
            xid_encode(encoded, expected);
            assert(memcmp(direct, encoded, XID_CHARS) == 0);
        }
    }
}

static void check_fork(bool published)
{
    xid_generator g = {0};
    int parent = getpid();
    assert(xid_claim(&g, parent));
    if (published) {
        xid_publish(&g, parent, sample + 4, (uint16_t) parent, 123);
    }
    // The child must replace a completed or partially initialized parent.
    pid_t child = fork();
    assert(child >= 0);
    if (child == 0) {
        uint8_t raw[XID_BYTES];
        int pid = getpid();
        assert(g.owner == (published ? parent : -parent));
        assert(xid_claim(&g, pid));
        xid_publish(&g, pid, sample + 4, (uint16_t) pid, 456);
        xid_next(&g, 0, raw);
        assert(g.owner == pid && xid_u24(raw + 9) == 457);
        assert((raw[7] << 8 | raw[8]) == (uint16_t) pid);
        _exit(0);
    }
    int status;
    assert(waitpid(child, &status, 0) == child);
    assert(WIFEXITED(status) && WEXITSTATUS(status) == 0);
    assert(g.owner == (published ? parent : -parent));
    assert(g.counter == (published ? 123u : 0u));
}

enum { THREADS = 8, PER_THREAD = XID_THREAD_IDS, SEED = 0xfff000 };
_Static_assert(PER_THREAD <= (1 << 24) / THREADS, "counter space exhausted");
static pthread_barrier_t start;
static xid_generator shared;
static atomic_int publishers;
static atomic_bool seen[THREADS * PER_THREAD];

static void *generate(void *unused)
{
    (void) unused;
    int pid = getpid();
    int rc = pthread_barrier_wait(&start);
    assert(rc == 0 || rc == PTHREAD_BARRIER_SERIAL_THREAD);
    if (xid_claim(&shared, pid)) {
        ++publishers;
        xid_publish(&shared, pid, sample + 4, 0xe428, SEED);
    }
    for (int i = 0; i < PER_THREAD; ++i) {
        uint8_t raw[XID_BYTES];
        xid_next(&shared, 1300816219, raw);
        assert(memcmp(raw, sample, 9) == 0);
        // Unique offsets inside this interval prove there are no gaps, even at wrap.
        uint32_t offset = (xid_u24(raw + 9) - SEED - 1) & 0xffffff;
        assert(offset < THREADS * PER_THREAD);
        assert(!atomic_exchange(&seen[offset], true));
    }
    return NULL;
}

int main(void)
{
    check_codec();
    check_fields();
    check_packed_fields();
    check_lost_claim();
    check_fork(false);
    check_fork(true);

    pthread_t threads[THREADS];
    assert(pthread_barrier_init(&start, NULL, THREADS) == 0);
    for (int i = 0; i < THREADS; ++i) {
        assert(pthread_create(&threads[i], NULL, generate, NULL) == 0);
    }
    for (int i = 0; i < THREADS; ++i) {
        assert(pthread_join(threads[i], NULL) == 0);
    }
    assert(pthread_barrier_destroy(&start) == 0);
    assert(publishers == 1 && shared.counter == SEED + THREADS * PER_THREAD);
    printf("PASS codec, counters, fork, %d threads and %d IDs\n", THREADS, THREADS * PER_THREAD);
    return 0;
}
