#ifndef XID_WINDOWS_H
#define XID_WINDOWS_H

/* Windows container mode only. A short, unqualified ASCII DNS name can be
 * copied without a code-page conversion or initializing Winsock providers.
 * Ask for the full name so a configured DNS suffix forces the old lookup.
 * Cluster names and ambiguous or failed lookups also stay with Winsock. */
static bool xid_windows_container_name(char hostname[256])
{
    WCHAR name[64];
    DWORD length = sizeof(name) / sizeof(name[0]);
    if (GetEnvironmentVariableW(L"CLUSTER_NETWORK_NAME", NULL, 0) ||
            !GetComputerNameExW(ComputerNameDnsFullyQualified, name, &length) ||
            !length || length >= sizeof(name) / sizeof(name[0])) {
        return false;
    }
    for (DWORD i = 0; i < length; ++i) {
        WCHAR ch = name[i];
        if (!((ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z') ||
                (ch >= '0' && ch <= '9') || ch == '-')) {
            return false;
        }
    }
    for (DWORD i = 0; i < length; ++i) {
        hostname[i] = (char)name[i];
    }
    hostname[length] = 0;
    return true;
}

#endif
