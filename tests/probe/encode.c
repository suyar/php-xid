#include <php.h>

static inline uint32_t word(const unsigned char *p)
{
    return ((uint32_t)p[0] << 24) | ((uint32_t)p[1] << 16) | ((uint32_t)p[2] << 8) | p[3];
}

PHP_FUNCTION(xid_probe)
{
    zend_string *buf;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(buf)
    ZEND_PARSE_PARAMETERS_END();
    if (ZSTR_LEN(buf) != 12) {
        zend_value_error("Expected 12 bytes");
        RETURN_THROWS();
    }

    static const char a[] = "0123456789abcdefghijklmnopqrstuv";
    const unsigned char *p = (const unsigned char *)ZSTR_VAL(buf);
    const uint32_t w0 = word(p), w1 = word(p + 4), w2 = word(p + 8);
    zend_string *out = zend_string_alloc(20, 0);
    char *s = ZSTR_VAL(out);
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
    s[20] = '\0';
    RETURN_STR(out);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(args, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_STRING, 0)
ZEND_END_ARG_INFO()
static const zend_function_entry methods[] = {
    PHP_FE(xid_probe, args)
    PHP_FE_END
};
zend_module_entry xid_probe_module_entry = {
    STANDARD_MODULE_HEADER, "xid_probe", methods,
    NULL, NULL, NULL, NULL, NULL, "0.0.1", STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(xid_probe)
