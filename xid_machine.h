#ifndef XID_MACHINE_H
#define XID_MACHINE_H

#include "ext/standard/basic_functions.h"

/* Match rs/xid's decimal strconv.Atoi plus its 24-bit range check.
 * In particular, allow a sign and leading zeroes but no whitespace. */
static bool xid_parse_machine(const char *p, uint8_t machine[3])
{
    bool negative = *p == '-';
    if (negative || *p == '+') {
        ++p;
    }
    if (!*p) {
        return false;
    }
    uint32_t value = 0;
    do {
        if (*p < '0' || *p > '9') {
            return false;
        }
        /* The previous iteration bounded value, so this cannot overflow. */
        value = value * 10 + (unsigned)(*p - '0');
        if (value > 0xffffff) {
            return false;
        }
    } while (*++p);
    if (negative && value != 0) {
        return false;
    }
    machine[0] = (uint8_t)(value >> 16);
    machine[1] = (uint8_t)(value >> 8);
    machine[2] = (uint8_t)value;
    return true;
}

/* Read the process environment, never a SAPI/FastCGI request parameter.
 * No zend_string escapes initialization or survives into the next request. */
static bool xid_machine_override(uint8_t machine[3], bool *overridden)
{
    zend_string *env = php_getenv(ZEND_STRL("XID_MACHINE_ID"));
    *overridden = env && ZSTR_LEN(env) != 0;
    if (!env) {
        return true;
    }
    bool ok = !*overridden || xid_parse_machine(ZSTR_VAL(env), machine);
    zend_string_release(env);
    if (!ok) {
        zend_value_error("XID_MACHINE_ID must be a decimal integer from 0 to 16777215");
    }
    return ok;
}

/* Only consulted when there is no explicit machine ID. Reject typos instead
 * of silently sharing the default identity between replicas. */
static bool xid_container_mode(bool *enabled)
{
    zend_string *env = php_getenv(ZEND_STRL("XID_CONTAINER_MODE"));
    *enabled = false;
    if (!env) {
        return true;
    }
    *enabled = zend_string_equals_literal(env, "1");
    bool ok = *enabled || !ZSTR_LEN(env) || zend_string_equals_literal(env, "0");
    zend_string_release(env);
    if (!ok) {
        zend_value_error("XID_CONTAINER_MODE must be 0 or 1");
    }
    return ok;
}

#endif
