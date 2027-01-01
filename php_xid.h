#ifndef PHP_XID_H
#define PHP_XID_H

#include "php.h"

#if PHP_VERSION_ID < 80200 || SIZEOF_ZEND_LONG < 8
# error "xid requires 64-bit PHP 8.2 or newer"
#endif

#define PHP_XID_VERSION "0.3.0"
extern zend_module_entry xid_module_entry;
#define phpext_xid_ptr &xid_module_entry

#endif
