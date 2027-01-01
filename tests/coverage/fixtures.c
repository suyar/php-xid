/* Linked into a separate test module only. No test switches in the shipped extension. */
#include "php.h"
#include <errno.h>
#include <sys/mman.h>

/* A non-empty read followed by EIO. Neither the partial digest nor CRC is usable. */
static ssize_t partial_read(void *cookie, char *buf, size_t size)
{
    bool *sent = cookie;
    if (*sent) {
        errno = EIO;
        return -1;
    }
    *sent = true;
    memset(buf, 'x', size);
    return size;
}

FILE *__wrap_fopen(const char *path, const char *mode)
{
    const char *key = NULL;
    if (strcmp(path, "/etc/machine-id") == 0) {
        key = "FIXTURE_MACHINE";
    } else if (strcmp(path, "/sys/class/dmi/id/product_uuid") == 0) {
        key = "FIXTURE_UUID";
    } else if (strcmp(path, "/proc/self/cpuset") == 0) {
        key = "FIXTURE_CPUSET";
    }
    char *s = key ? getenv(key) : NULL;
    if (s && strcmp(s, ":EIO:") == 0) {
        static bool sent;
        sent = false;
        return fopencookie(&sent, mode, (cookie_io_functions_t){ .read = partial_read });
    }
    return s ? fmemopen(s, strlen(s), mode) : NULL;
}

int __wrap_gethostname(char *buf, size_t size)
{
    const char *s = getenv("FIXTURE_HOST");
    if (!s || strlen(s) >= size) {
        return -1;
    }
    strcpy(buf, s);
    return 0;
}

int __wrap_getpid(void)
{
    return getenv("FIXTURE_CHILD") ? 0x1e429 : 0x1e428;
}

void *__real_mmap(void *, size_t, int, int, int, off_t);
int __real_madvise(void *, size_t, int);

void *__wrap_mmap(void *addr, size_t len, int prot, int flags, int fd, off_t offset)
{
    if (getenv("FIXTURE_FAIL_MMAP")) {
        errno = ENOMEM;
        return MAP_FAILED;
    }
    return __real_mmap(addr, len, prot, flags, fd, offset);
}

int __wrap_madvise(void *addr, size_t len, int advice)
{
    if (advice == MADV_WIPEONFORK && getenv("FIXTURE_FAIL_MADVISE")) {
        errno = EINVAL;
        return -1;
    }
    return __real_madvise(addr, len, advice);
}

zend_result __wrap_php_random_bytes(void *buf, size_t size, bool should_throw)
{
    if (getenv("FIXTURE_FAIL_RANDOM") || size != 6) {
        if (should_throw) {
            zend_throw_error(NULL, "Test entropy unavailable");
        }
        return FAILURE;
    }
    /* Let a second caller publish the generator before the first claims it. */
    if (getenv("FIXTURE_CONTENDER")) {
        zval name, result;
        ZVAL_STRING(&name, "fixture_contender");
        ZVAL_UNDEF(&result);
        zend_result status = call_user_function(EG(function_table), NULL, &name, &result, 0, NULL);
        zval_ptr_dtor(&name);
        zval_ptr_dtor(&result);
        if (status != SUCCESS || EG(exception)) {
            return FAILURE;
        }
    }
    memcpy(buf, "\xff\xff\xfe\x01\x02\x03", 6);
    return SUCCESS;
}
