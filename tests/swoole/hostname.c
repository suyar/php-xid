/* Wrap calls from the test module only. The real hostname remains available
 * to PHP so it can compute the expected machine ID independently. */
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <unistd.h>

int __real_gethostname(char *name, size_t len);

int __wrap_gethostname(char *name, size_t len)
{
    static atomic_uint calls;
    unsigned int index = atomic_fetch_add_explicit(&calls, 1, memory_order_relaxed);
    fputs("xid_gethostname\n", stderr);
    /* Give the other three callers time to enter initialization. */
    usleep(75000);
    const char *fail = getenv("FIXTURE_FAIL_HOST_ONCE");
    if (index == 0 && fail && *fail == '1') {
        return -1;
    }
    return __real_gethostname(name, len);
}
