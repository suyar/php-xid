/* Exercise the Windows name selection with deterministic OS responses.
 * Real Windows jobs also check the resulting machine field against PHP. */
#include <assert.h>
#include <stdbool.h>
#include <stddef.h>
#include <stdio.h>
#include <string.h>
#include <wchar.h>

typedef wchar_t WCHAR;
typedef unsigned int DWORD;
enum { ComputerNameDnsFullyQualified = 3 };
static const WCHAR *dns_name;
static bool cluster;

static DWORD GetEnvironmentVariableW(const WCHAR *name, WCHAR *value, DWORD size)
{
    assert(!wcscmp(name, L"CLUSTER_NETWORK_NAME") && !value && !size);
    return cluster ? 8 : 0;
}

static bool GetComputerNameExW(int format, WCHAR *name, DWORD *length)
{
    assert(!cluster && format == ComputerNameDnsFullyQualified);
    if (!dns_name || *length <= wcslen(dns_name)) {
        return false;
    }
    *length = (DWORD)wcslen(dns_name);
    wcscpy(name, dns_name);
    return true;
}

#include "xid_windows.h"

int main(void)
{
    char hostname[256] = {0};
    dns_name = L"Worker-42";
    assert(xid_windows_container_name(hostname) && !strcmp(hostname, "Worker-42"));
    cluster = true;
    assert(!xid_windows_container_name(hostname));
    cluster = false;
    WCHAR boundary[65];
    wmemset(boundary, L'a', 64);
    boundary[63] = boundary[64] = 0;
    dns_name = boundary;
    assert(xid_windows_container_name(hostname) && strlen(hostname) == 63);
    boundary[63] = L'a';
    const WCHAR *fallback[] = {NULL, L"", L"a.b", L"a_b", L"a\u00b2b", L"\u4e2d", boundary};
    for (size_t i = 0; i < sizeof(fallback) / sizeof(*fallback); ++i) {
        dns_name = fallback[i];
        assert(!xid_windows_container_name(hostname));
    }
    puts("PASS Windows DNS name and Winsock fallback selection");
}
