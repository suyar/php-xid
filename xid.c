#ifdef HAVE_CONFIG_H
# include "config.h"
#endif

#include "php_xid.h"
#include "xid_core.h"
#include "xid_machine.h"
#include "Zend/zend_interfaces.h"
#include "ext/date/php_date.h"
#include "ext/hash/php_hash.h"
#include "ext/hash/php_hash_sha.h"
#include "ext/json/php_json.h"
#include "ext/random/php_random.h"
#include "ext/standard/crc32.h"
#include "ext/standard/info.h"
#include <stddef.h>
#include <time.h>
#ifndef PHP_WIN32
# include <unistd.h>
#endif
#ifdef __linux__
# include <sys/mman.h>
#elif defined(__APPLE__)
# include <CoreFoundation/CoreFoundation.h>
# include <IOKit/IOKitLib.h>
#endif

typedef struct {
    uint8_t raw[XID_BYTES];
    zend_object std;
} xid_object;

static zend_class_entry *xid_ce;
static zend_object_handlers xid_handlers;
static const uint8_t xid_nil[XID_BYTES] = {0};
/* Shared by every thread and request in the process, never request-allocated. */
static xid_generator generator;

#if defined(__linux__) && defined(MADV_WIPEONFORK)
/* Linux clears this anonymous page in every descendant, including nested
 * forks. The parent keeps its PID. No callback into an unloaded DSO is needed. */
static _Atomic int *xid_pid_cache;

static void xid_init_pid_cache(void)
{
    const size_t size = sizeof(*xid_pid_cache);
    void *page = mmap(NULL, size, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
    if (page == MAP_FAILED) {
        return;
    }
    if (madvise(page, size, MADV_WIPEONFORK) != 0) {
        munmap(page, size);
        return;
    }
    xid_pid_cache = page;
    atomic_init(xid_pid_cache, 0);
}
#endif

#ifndef PHP_WIN32
static inline int xid_current_pid(void)
{
#if defined(__linux__) && defined(MADV_WIPEONFORK)
    if (EXPECTED(xid_pid_cache != NULL)) {
        int pid = atomic_load_explicit(xid_pid_cache, memory_order_relaxed);
        if (UNEXPECTED(pid == 0)) {
            pid = getpid();
            atomic_store_explicit(xid_pid_cache, pid, memory_order_relaxed);
        }
        return pid;
    }
#endif
    return getpid();
}
#endif

#ifdef PHP_WIN32
# include "xid_windows.h"

static bool xid_host_hash(PHP_SHA256_CTX *hash)
{
    /* rs/xid reads the 64-bit registry view, preserving the GUID's case. */
    HKEY key;
    if (RegOpenKeyExW(HKEY_LOCAL_MACHINE, L"SOFTWARE\\Microsoft\\Cryptography", 0,
                      KEY_READ | KEY_WOW64_64KEY, &key) != ERROR_SUCCESS) {
        return false;
    }
    WCHAR guid[37] = {0};
    DWORD bytes = sizeof(guid);
    LSTATUS result = RegQueryValueExW(key, L"MachineGuid", NULL, NULL, (BYTE *)guid, &bytes);
    RegCloseKey(key);
    char utf8[37];
    if (result != ERROR_SUCCESS || guid[36] != 0 ||
        WideCharToMultiByte(CP_UTF8, 0, guid, -1, utf8, sizeof(utf8), NULL, NULL) != 37) {
        return false;
    }
    PHP_SHA256Init(hash);
    PHP_SHA256Update(hash, (unsigned char *)utf8, 36);
    return true;
}
#elif defined(__APPLE__)
/* Match rs/xid's lowercase IOPlatformUUID without starting an ioreg process. */
static bool xid_host_hash(PHP_SHA256_CTX *hash)
{
    io_service_t service = IOServiceGetMatchingService(kIOMainPortDefault,
        IOServiceMatching("IOPlatformExpertDevice"));
    if (!service) {
        return false;
    }
    CFTypeRef uuid = IORegistryEntryCreateCFProperty(service, CFSTR("IOPlatformUUID"),
        kCFAllocatorDefault, 0);
    IOObjectRelease(service);
    if (!uuid) {
        return false;
    }
    char value[64];
    bool ok = CFGetTypeID(uuid) == CFStringGetTypeID() &&
        CFStringGetCString((CFStringRef)uuid, value, sizeof(value), kCFStringEncodingASCII) &&
        value[0] != '\0';
    CFRelease(uuid);
    if (ok) {
        size_t len = strlen(value);
        zend_str_tolower(value, len);
        PHP_SHA256Init(hash);
        PHP_SHA256Update(hash, (unsigned char *)value, len);
    }
    return ok;
}
#else
static bool xid_hash_file(const char *path, PHP_SHA256_CTX *hash)
{
    FILE *file = fopen(path, "rb");
    if (!file) {
        return false;
    }
    PHP_SHA256Init(hash);
    unsigned char buf[1024];
    size_t n;
    bool any = false;
    while ((n = fread(buf, 1, sizeof(buf), file)) != 0) {
        PHP_SHA256Update(hash, buf, n);
        any = true;
    }
    bool ok = any && !ferror(file);
    fclose(file);
    return ok;
}

static bool xid_host_hash(PHP_SHA256_CTX *hash)
{
    return xid_hash_file("/etc/machine-id", hash) ||
        xid_hash_file("/sys/class/dmi/id/product_uuid", hash);
}
#endif

/* Only the publishing thread reads the host identity. Do not enter Zend
 * or raise errors while other threads are waiting for this process. */
static bool xid_machine(uint8_t machine[3], bool container)
{
    PHP_SHA256_CTX hash;
    bool have_host_id = xid_host_hash(&hash);
    char hostname[256] = {0};
    bool need_hostname = container || !have_host_id;
#ifdef PHP_WIN32
    if (container && have_host_id && xid_windows_container_name(hostname)) {
        need_hostname = false;
    }
#endif
    if (need_hostname) {
        if (gethostname(hostname, sizeof(hostname) - 1) != 0 || !hostname[0]) {
            return false;
        }
    }
    if (!have_host_id) {
        PHP_SHA256Init(&hash);
        PHP_SHA256Update(&hash, (unsigned char *)hostname, strlen(hostname));
    }
    unsigned char digest[32];
    PHP_SHA256Final(digest, &hash);
    if (container) {
        /* Include the terminating NUL and the full fixed-width source digest.
         * Read the system hostname once, independently of HTTP Host or HOSTNAME. */
        static const unsigned char domain[] = "xid:container:v1";
        PHP_SHA256Init(&hash);
        PHP_SHA256Update(&hash, domain, sizeof(domain));
        PHP_SHA256Update(&hash, digest, sizeof(digest));
        PHP_SHA256Update(&hash, (unsigned char *)hostname, strlen(hostname));
        PHP_SHA256Final(digest, &hash);
    }
    memcpy(machine, digest, 3);
    return true;
}

static uint16_t xid_effective_pid(int pid)
{
#ifdef __linux__
    FILE *file = fopen("/proc/self/cpuset", "rb");
    if (!file) {
        return (uint16_t)pid;
    }
    char buf[1024];
    size_t n, len = 0;
    uint32_t crc = php_crc32_bulk_init();
    while ((n = fread(buf, 1, sizeof(buf), file)) != 0) {
        crc = php_crc32_bulk_update(crc, buf, n);
        len += n;
    }
    /* rs/xid includes trailing newlines and checks the original byte length. */
    bool mix = len > 1 && !ferror(file);
    fclose(file);
    return (uint16_t)(mix ? (uint32_t)pid ^ php_crc32_bulk_end(crc) : (uint32_t)pid);
#else
    return (uint16_t)pid;
#endif
}

static ZEND_COLD zend_never_inline bool xid_initialize(int pid)
{
    /* Environment parsing and entropy collection can throw or re-enter.
     * Reserve independent fallback bytes in the same random read. */
    uint8_t machine[3], random[6];
    bool overridden, container = false;
    if (!xid_machine_override(machine, &overridden) ||
            (!overridden && !xid_container_mode(&container)) ||
            php_random_bytes_throw(random, sizeof(random)) != SUCCESS) {
        return false;
    }
    if (!xid_claim(&generator, pid)) {
        return true;
    }
    if (!overridden && !xid_machine(machine, container)) {
        if (container) {
            xid_set_owner(&generator, 0);
            zend_throw_error(NULL, "XID_CONTAINER_MODE requires a non-empty system hostname");
            return false;
        }
        memcpy(machine, random + 3, 3);
    }
    xid_publish(&generator, pid, machine, xid_effective_pid(pid), xid_u24(random));
    return true;
}

static inline xid_object *xid_from_obj(zend_object *obj)
{
    return (xid_object *)((char *)obj - offsetof(xid_object, std));
}

static XID_INLINE zend_object *xid_new(zend_class_entry *ce)
{
    /* Id is final and declares no properties. The one slot in zend_object is
     * needed only for a property guard. Keep both allocation sizes constant. */
    ZEND_ASSERT(ce == xid_ce && ce->default_properties_count == 0);
    xid_object *id = (ce->ce_flags & ZEND_ACC_USE_GUARDS)
        ? emalloc(sizeof(*id)) : emalloc(sizeof(*id) - sizeof(zval));
    zend_object_std_init(&id->std, ce);
#if PHP_VERSION_ID < 80300
    id->std.handlers = &xid_handlers;
#endif
#if PHP_VERSION_ID < 80700
    /* Id is final, with no __destruct and the standard dtor_obj. There
     * is no user destructor to run. free_obj and weak cleanup still run. */
    ZEND_ASSERT(!ce->destructor && id->std.handlers->dtor_obj == zend_get_std_object_handlers()->dtor_obj);
    GC_ADD_FLAGS(&id->std, IS_OBJ_DESTRUCTOR_CALLED);
#endif
    return &id->std;
}

static zend_object *xid_create(zend_class_entry *ce)
{
    /* Factories and clones overwrite all 12 bytes. Zend's create_object
     * callback must also be safe when no payload follows. */
    zend_object *obj = xid_new(ce);
    memset(xid_from_obj(obj)->raw, 0, XID_BYTES);
    return obj;
}

static XID_INLINE void xid_return_id(zval *return_value, const uint8_t *raw)
{
    zend_object *obj = xid_new(xid_ce);
    memcpy(xid_from_obj(obj)->raw, raw, XID_BYTES);
    ZVAL_OBJ(return_value, obj);
}

/* macOS arm64 benchmarks favor Zend's own free_obj handler. */
#if PHP_VERSION_ID < 80700 && !defined(__APPLE__)
#define XID_FAST_FREE

/* A plain Id owns only its inline bytes. Delegate any engine-managed
 * state to Zend. With no declared properties, the optional guard occupies
 * slot zero. Recheck zend_object_std_dtor before extending the fast path. */
static void xid_free(zend_object *obj)
{
    ZEND_ASSERT(obj->ce == xid_ce && obj->ce->default_properties_count == 0);
    uint32_t flags = OBJ_FLAGS(obj) & IS_OBJ_WEAKLY_REFERENCED;
#ifdef OBJ_EXTRA_FLAGS
    flags |= OBJ_EXTRA_FLAGS(obj);
#endif
    if (flags || obj->properties ||
            ((obj->ce->ce_flags & ZEND_ACC_USE_GUARDS) &&
             Z_TYPE(obj->properties_table[0]) != IS_UNDEF)) {
        zend_object_std_dtor(obj);
    }
}
#endif

static zend_object *xid_clone(zend_object *original)
{
    zend_object *copy = xid_new(xid_ce);
    memcpy(xid_from_obj(copy)->raw, xid_from_obj(original)->raw, XID_BYTES);
    zend_objects_clone_members(copy, original);
    return copy;
}

static inline int xid_compare_raw(const uint8_t *a, const uint8_t *b)
{
    int cmp = memcmp(a, b, XID_BYTES);
    return (cmp > 0) - (cmp < 0);
}

static int xid_compare(zval *a, zval *b)
{
    /* Zend's string comparison treats distinct canonical IDs such as
     * 0e...010 and 0e...020 as the same number. Compare the exact bytes. */
    if (Z_TYPE_P(a) == IS_STRING || Z_TYPE_P(b) == IS_STRING) {
        bool reverse = Z_TYPE_P(a) == IS_STRING;
        zval *id = reverse ? b : a;
        zval *str = reverse ? a : b;
        char text[XID_CHARS];
        xid_encode(text, xid_from_obj(Z_OBJ_P(id))->raw);
        int cmp = zend_binary_strcmp(text, XID_CHARS, Z_STRVAL_P(str), Z_STRLEN_P(str));
        return reverse ? -ZEND_NORMALIZE_BOOL(cmp) : ZEND_NORMALIZE_BOOL(cmp);
    }
    ZEND_COMPARE_OBJECTS_FALLBACK(a, b);
    return xid_compare_raw(xid_from_obj(Z_OBJ_P(a))->raw, xid_from_obj(Z_OBJ_P(b))->raw);
}

static inline zend_string *xid_string(const uint8_t *raw)
{
    zend_string *s = zend_string_alloc(XID_CHARS, 0);
    xid_encode(ZSTR_VAL(s), raw);
    ZSTR_VAL(s)[XID_CHARS] = '\0';
    return s;
}

PHP_METHOD(Xid_Id, __construct)
{
    zend_throw_error(NULL, "Use an Xid\\Id factory method");
}

static inline uint32_t xid_unix_seconds(void)
{
#ifdef PHP_WIN32
    /* UTC, in 100 ns ticks since 1601. Only whole seconds are encoded. */
    FILETIME ft;
    GetSystemTimeAsFileTime(&ft);
    uint64_t ticks = ((uint64_t)ft.dwHighDateTime << 32) | ft.dwLowDateTime;
    return (uint32_t)(ticks / UINT64_C(10000000) - UINT64_C(11644473600));
#else
    return (uint32_t)time(NULL);
#endif
}

static zend_never_inline bool xid_seconds_arg(zend_execute_data *execute_data, uint32_t *timestamp)
{
    zend_long seconds = 0;
    bool now = true;
    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG_OR_NULL(seconds, now)
    ZEND_PARSE_PARAMETERS_END_EX(return false);
    *timestamp = now ? xid_unix_seconds() : (uint32_t)seconds;
    return true;
}

static inline bool xid_prepare(zend_execute_data *execute_data, uint32_t *timestamp)
{
    if (EXPECTED(ZEND_NUM_ARGS() == 0)) {
        *timestamp = xid_unix_seconds();
    } else if (!xid_seconds_arg(execute_data, timestamp)) {
        return false;
    }
#ifdef PHP_WIN32
    /* No fork on Windows. Only the first use needs to read the OS PID. */
    if (UNEXPECTED(xid_owner(&generator) <= 0)
            && !xid_initialize((int)GetCurrentProcessId())) {
#else
    int pid = xid_current_pid();
    if (UNEXPECTED(xid_owner(&generator) != pid)
            && !xid_initialize(pid)) {
#endif
        return false;
    }
    return true;
}

PHP_METHOD(Xid_Id, generate)
{
    uint32_t timestamp;
    if (!xid_prepare(execute_data, &timestamp)) {
        RETURN_THROWS();
    }
    zend_object *obj = xid_new(xid_ce);
    xid_next(&generator, timestamp, xid_from_obj(obj)->raw);
    ZVAL_OBJ(return_value, obj);
}

PHP_METHOD(Xid_Id, generateString)
{
    uint32_t timestamp;
    if (!xid_prepare(execute_data, &timestamp)) {
        RETURN_THROWS();
    }
    zend_string *s = zend_string_alloc(XID_CHARS, 0);
    xid_next_text(&generator, timestamp, ZSTR_VAL(s));
    ZSTR_VAL(s)[XID_CHARS] = '\0';
    RETURN_NEW_STR(s);
}

static XID_INLINE bool xid_parse_text(zend_string *text, uint8_t *raw)
{
    if (ZSTR_LEN(text) != XID_CHARS ||
            !xid_decode(raw, (const uint8_t *)ZSTR_VAL(text))) {
        zend_value_error("Invalid XID: expected 20 lowercase base32hex characters ending in 0 or g");
        return false;
    }
    return true;
}

static XID_INLINE void xid_parse(zval *return_value, zend_string *text)
{
    uint8_t raw[XID_BYTES];
    if (xid_parse_text(text, raw)) {
        xid_return_id(return_value, raw);
    }
}

/* Leave coercion, references and argument errors to Zend. */
static zend_never_inline zend_string *xid_parse_arg(zend_execute_data *execute_data, bool nullable)
{
    zend_string *value;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR_EX(value, nullable, 0)
    ZEND_PARSE_PARAMETERS_END_EX(return NULL);
    return value;
}

static XID_INLINE bool xid_required_string(zend_execute_data *execute_data, zend_string **out)
{
    if (EXPECTED(ZEND_NUM_ARGS() == 1)) {
        zval *arg = ZEND_CALL_ARG(execute_data, 1);
        if (EXPECTED(Z_TYPE_P(arg) == IS_STRING)) {
            *out = Z_STR_P(arg);
            return true;
        }
    }
    *out = xid_parse_arg(execute_data, false);
    return *out != NULL;
}

PHP_METHOD(Xid_Id, fromString)
{
    zend_string *text;
    if (!xid_required_string(execute_data, &text)) {
        return;
    }
    xid_parse(return_value, text);
}

PHP_METHOD(Xid_Id, fromNullableString)
{
    zend_string *text = xid_parse_arg(execute_data, true);
    if (!text) {
        if (UNEXPECTED(EG(exception))) {
            RETURN_THROWS();
        }
        xid_return_id(return_value, xid_nil);
        return;
    }
    xid_parse(return_value, text);
}

PHP_METHOD(Xid_Id, fromJson)
{
    zend_string *json;
    if (!xid_required_string(execute_data, &json)) {
        return;
    }

    zval value;
    if (php_json_decode_ex(&value, ZSTR_VAL(json), ZSTR_LEN(json),
            PHP_JSON_THROW_ON_ERROR | PHP_JSON_OBJECT_AS_ARRAY, PHP_JSON_PARSER_DEFAULT_DEPTH) != SUCCESS) {
        RETURN_THROWS();
    }
    if (Z_TYPE(value) == IS_NULL) {
        xid_return_id(return_value, xid_nil);
    } else if (Z_TYPE(value) == IS_STRING) {
        xid_parse(return_value, Z_STR(value));
    } else {
        zend_value_error("Expected an XID string or null in JSON");
    }
    zval_ptr_dtor(&value);
}

static XID_INLINE bool xid_bytes_arg(zend_execute_data *execute_data, const uint8_t **raw)
{
    zend_string *bytes;
    if (!xid_required_string(execute_data, &bytes)) {
        return false;
    }
    if (UNEXPECTED(ZSTR_LEN(bytes) != XID_BYTES)) {
        zend_value_error("Invalid XID: expected exactly 12 bytes");
        return false;
    }
    *raw = (const uint8_t *)ZSTR_VAL(bytes);
    return true;
}

PHP_METHOD(Xid_Id, fromBytes)
{
    const uint8_t *raw;
    if (xid_bytes_arg(execute_data, &raw)) {
        xid_return_id(return_value, raw);
    }
}

PHP_METHOD(Xid_Id, bytesToString)
{
    const uint8_t *raw;
    if (xid_bytes_arg(execute_data, &raw)) {
        RETURN_NEW_STR(xid_string(raw));
    }
}

PHP_METHOD(Xid_Id, stringToBytes)
{
    zend_string *text;
    uint8_t raw[XID_BYTES];
    if (xid_required_string(execute_data, &text) && xid_parse_text(text, raw)) {
        RETURN_STRINGL((const char *)raw, XID_BYTES);
    }
}

/* Packed input has no separators. All 12-byte values are valid IDs. */
static zend_always_inline void xid_unpack_batch(zend_execute_data *execute_data, zval *return_value, bool objects)
{
    zend_string *bytes;
    if (!xid_required_string(execute_data, &bytes)) {
        return;
    }
    size_t len = ZSTR_LEN(bytes);
    if (UNEXPECTED(len % XID_BYTES != 0 || len / XID_BYTES > HT_MAX_SIZE)) {
        zend_value_error("Expected a whole number of 12-byte IDs that fit in a PHP array");
        RETURN_THROWS();
    }
    if (!len) {
        RETURN_EMPTY_ARRAY();
    }
    uint32_t count = (uint32_t)(len / XID_BYTES);
    const uint8_t *raw = (const uint8_t *)ZSTR_VAL(bytes);
    HashTable *result = zend_new_array(count);
    zend_hash_real_init_packed(result);
    ZEND_HASH_FILL_PACKED(result) {
        for (uint32_t i = 0; i < count; ++i, raw += XID_BYTES) {
            if (objects) {
                zval item;
                xid_return_id(&item, raw);
                ZEND_HASH_FILL_SET(&item);
            } else {
                zend_string *text = xid_string(raw);
                ZEND_HASH_FILL_SET_STR(text);
            }
            ZEND_HASH_FILL_NEXT();
        }
    } ZEND_HASH_FILL_END();
    RETURN_ARR(result);
}

PHP_METHOD(Xid_Id, bytesToStrings)
{
    xid_unpack_batch(execute_data, return_value, false);
}

PHP_METHOD(Xid_Id, bytesToIds)
{
    xid_unpack_batch(execute_data, return_value, true);
}

PHP_METHOD(Xid_Id, stringsToBytes)
{
    if (UNEXPECTED(ZEND_NUM_ARGS() != 1)) {
        zend_wrong_parameters_count_error(1, 1);
        return;
    }
    zval *arg = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_TYPE_P(arg) != IS_ARRAY)) {
        zend_argument_type_error(1, "must be of type array, %s given", zend_zval_type_name(arg));
        RETURN_THROWS();
    }
    HashTable *texts = Z_ARRVAL_P(arg);
    if (!zend_array_is_list(texts)) {
        zend_argument_value_error(1, "must be a list");
        RETURN_THROWS();
    }
    size_t count = zend_hash_num_elements(texts);
    if (!count) {
        RETURN_EMPTY_STRING();
    }
    /* count is bounded by HT_MAX_SIZE and the extension requires 64-bit PHP. */
    zend_string *bytes = zend_string_alloc(count * XID_BYTES, 0);
    uint8_t *raw = (uint8_t *)ZSTR_VAL(bytes);
    size_t i = 0;
    zval *item;
    ZEND_HASH_FOREACH_VAL(texts, item) {
        ZVAL_DEREF(item);
        if (UNEXPECTED(Z_TYPE_P(item) != IS_STRING)) {
            zend_string_release(bytes);
            zend_argument_type_error(1, "must contain strings, element %zu is %s", i, zend_zval_type_name(item));
            RETURN_THROWS();
        }
        if (UNEXPECTED(Z_STRLEN_P(item) != XID_CHARS ||
                !xid_decode(raw, (const uint8_t *)Z_STRVAL_P(item)))) {
            zend_string_release(bytes);
            zend_value_error("Invalid XID at index %zu", i);
            RETURN_THROWS();
        }
        raw += XID_BYTES;
        ++i;
    } ZEND_HASH_FOREACH_END();
    *raw = 0;
    RETURN_NEW_STR(bytes);
}

PHP_METHOD(Xid_Id, nil)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_OBJ(xid_create(xid_ce));
}

#define XID_RAW() (xid_from_obj(Z_OBJ_P(ZEND_THIS))->raw)

PHP_METHOD(Xid_Id, bytes)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_STRINGL((const char *)XID_RAW(), XID_BYTES);
}

PHP_METHOD(Xid_Id, __toString)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_NEW_STR(xid_string(XID_RAW()));
}

PHP_METHOD(Xid_Id, toNullableString)
{
    ZEND_PARSE_PARAMETERS_NONE();
    const uint8_t *raw = XID_RAW();
    if (memcmp(raw, xid_nil, XID_BYTES) == 0) {
        RETURN_NULL();
    }
    RETURN_NEW_STR(xid_string(raw));
}

PHP_METHOD(Xid_Id, timestamp)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG(xid_u32(XID_RAW()));
}

PHP_METHOD(Xid_Id, toDateTime)
{
    ZEND_PARSE_PARAMETERS_NONE();
    uint32_t seconds = xid_u32(XID_RAW());
    php_date_instantiate(php_date_get_immutable_ce(), return_value);
#if PHP_VERSION_ID >= 80400
    php_date_initialize_from_ts_long(Z_PHPDATE_P(return_value), seconds, 0);
#else
    /* PHP 8.2/8.3 only expose the parser, which also updates getLastErrors().
     * Leave ownership of its diagnostics with ext/date. */
    char timestamp[12];
    int len = snprintf(timestamp, sizeof(timestamp), "@%u", seconds);
    php_date_initialize(Z_PHPDATE_P(return_value), timestamp, len, NULL, NULL, PHP_DATE_INIT_CTOR);
#endif
}

PHP_METHOD(Xid_Id, machine)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_STRINGL((const char *)XID_RAW() + 4, 3);
}

PHP_METHOD(Xid_Id, pid)
{
    ZEND_PARSE_PARAMETERS_NONE();
    const uint8_t *raw = XID_RAW();
    RETURN_LONG((raw[7] << 8) | raw[8]);
}

PHP_METHOD(Xid_Id, counter)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG(xid_u24(XID_RAW() + 9));
}

PHP_METHOD(Xid_Id, isNil)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(memcmp(XID_RAW(), xid_nil, XID_BYTES) == 0);
}

PHP_METHOD(Xid_Id, compare)
{
    /* Id is final. Check the exact class once, then skip the mixed-type
     * operator fallback for the common sorting path. */
    if (UNEXPECTED(ZEND_NUM_ARGS() != 1)) {
        zend_wrong_parameters_count_error(1, 1);
        return;
    }
    zval *other = ZEND_CALL_ARG(execute_data, 1);
    if (UNEXPECTED(Z_TYPE_P(other) != IS_OBJECT || Z_OBJCE_P(other) != xid_ce)) {
        zend_argument_type_error(1, "must be of type Xid\\Id, %s given", zend_zval_type_name(other));
        return;
    }
    RETURN_LONG(xid_compare_raw(XID_RAW(), xid_from_obj(Z_OBJ_P(other))->raw));
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_construct, 0, 0, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_generate, 0, 0, Xid\\Id, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, unixSeconds, IS_LONG, 1, "null")
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_generate_string, 0, 0, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, unixSeconds, IS_LONG, 1, "null")
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_parse, 0, 1, Xid\\Id, 0)
    ZEND_ARG_TYPE_INFO(0, text, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_nullable_parse, 0, 1, Xid\\Id, 0)
    ZEND_ARG_TYPE_INFO(0, text, IS_STRING, 1)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_json, 0, 1, Xid\\Id, 0)
    ZEND_ARG_TYPE_INFO(0, json, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_date, 0, 0, DateTimeImmutable, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_bytes, 0, 1, Xid\\Id, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(arginfo_nil, 0, 0, Xid\\Id, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_encode_bytes, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_decode_text, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, text, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_packed_batch, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, bytes, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_decode_batch, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, texts, IS_ARRAY, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_string, 0, 0, IS_STRING, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_nullable, 0, 0, IS_STRING, 1)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_int, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_bool, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_compare, 0, 1, IS_LONG, 0)
    ZEND_ARG_OBJ_INFO(0, other, Xid\\Id, 0)
ZEND_END_ARG_INFO()

static const zend_function_entry xid_methods[] = {
    PHP_ME(Xid_Id, __construct, arginfo_construct, ZEND_ACC_PRIVATE)
    PHP_ME(Xid_Id, generate, arginfo_generate, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, generateString, arginfo_generate_string, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, fromString, arginfo_parse, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, fromNullableString, arginfo_nullable_parse, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, fromJson, arginfo_json, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, fromBytes, arginfo_bytes, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, bytesToString, arginfo_encode_bytes, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, stringToBytes, arginfo_decode_text, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, bytesToIds, arginfo_packed_batch, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, bytesToStrings, arginfo_packed_batch, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, stringsToBytes, arginfo_decode_batch, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, nil, arginfo_nil, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
    PHP_ME(Xid_Id, bytes, arginfo_string, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, __toString, arginfo_string, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, toNullableString, arginfo_nullable, ZEND_ACC_PUBLIC)
    PHP_MALIAS(Xid_Id, jsonSerialize, toNullableString, arginfo_nullable, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, timestamp, arginfo_int, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, toDateTime, arginfo_date, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, machine, arginfo_string, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, pid, arginfo_int, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, counter, arginfo_int, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, isNil, arginfo_bool, ZEND_ACC_PUBLIC)
    PHP_MALIAS(Xid_Id, isZero, isNil, arginfo_bool, ZEND_ACC_PUBLIC)
    PHP_ME(Xid_Id, compare, arginfo_compare, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

PHP_MINIT_FUNCTION(xid)
{
    zend_class_entry ce;
#if defined(__linux__) && defined(MADV_WIPEONFORK)
    xid_init_pid_cache();
#endif
    xid_init_tables();
    INIT_NS_CLASS_ENTRY(ce, "Xid", "Id", xid_methods);
    xid_ce = zend_register_internal_class(&ce);
    xid_ce->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NO_DYNAMIC_PROPERTIES | ZEND_ACC_NOT_SERIALIZABLE;
    xid_ce->create_object = xid_create;
    zend_class_implements(xid_ce, 1, php_json_serializable_ce);
    memcpy(&xid_handlers, zend_get_std_object_handlers(), sizeof(xid_handlers));
    xid_handlers.offset = offsetof(xid_object, std);
#ifdef XID_FAST_FREE
    xid_handlers.free_obj = xid_free;
#endif
    xid_handlers.clone_obj = xid_clone;
    xid_handlers.compare = xid_compare;
#if PHP_VERSION_ID >= 80300
    xid_ce->default_object_handlers = &xid_handlers;
#endif
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(xid)
{
#if defined(__linux__) && defined(MADV_WIPEONFORK)
    if (xid_pid_cache) {
        munmap(xid_pid_cache, sizeof(*xid_pid_cache));
        xid_pid_cache = NULL;
    }
#endif
    return SUCCESS;
}

PHP_MINFO_FUNCTION(xid)
{
    php_info_print_table_start();
    php_info_print_table_row(2, "XID support", "enabled");
    php_info_print_table_row(2, "Version", PHP_XID_VERSION);
    php_info_print_table_end();
}

zend_module_entry xid_module_entry = {
    STANDARD_MODULE_HEADER,
    "xid", NULL, PHP_MINIT(xid), PHP_MSHUTDOWN(xid), NULL, NULL, PHP_MINFO(xid),
    PHP_XID_VERSION, STANDARD_MODULE_PROPERTIES
};

#ifdef COMPILE_DL_XID
ZEND_GET_MODULE(xid)
#endif
