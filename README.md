# ext-xid

**English** · [简体中文](README.zh-CN.md)

[![XID CI](https://github.com/suyar/php_xid/actions/workflows/ci.yml/badge.svg)](https://github.com/suyar/php_xid/actions/workflows/ci.yml)

A native C extension for 64-bit PHP 8.2–8.6 on Linux, macOS and Windows. Generate and parse IDs compatible with the 12-byte binary and 20-character text formats of [rs/xid v1.6.0](https://github.com/rs/xid/tree/v1.6.0). Each process shares one atomic counter across requests and threads. The extension runs without APCu, Go or Swoole.

```php
<?php
declare(strict_types=1);

use Xid\Id;

$text = Id::generateString();           // Generate text directly when that's all you need.
$id = Id::fromString($text);
echo $id->toDateTime()->format(DATE_ATOM), PHP_EOL; // UTC
echo $id->timestamp(), PHP_EOL;         // Unix seconds
echo bin2hex($id->machine()), PHP_EOL;  // Three-byte machine identifier
$copy = Id::fromBytes($id->bytes());
var_dump($copy->compare($id) === 0);    // true
```

## Installation

Match the extension to your PHP module ABI, architecture and thread mode (NTS or ZTS). Building from source on Linux or macOS requires matching PHP development headers, `phpize`, `php-config`, a compiler with C11 atomics, Autoconf and Make.

### Windows x64

1. Check **Thread Safety** in `php -i`. Select TS if enabled or NTS if disabled.
2. Download the matching `php-8.x-windows-x64-ts` or `php-8.x-windows-x64-nts` artifact from a successful [GitHub Actions run](https://github.com/suyar/php_xid/actions/workflows/ci.yml). Use a trusted build for your PHP version and ABI.
3. Copy `php_xid.dll` to `extension_dir`, add `extension=php_xid.dll` to the target `php.ini`, restart the service and verify with `php --ri xid`.

For source builds, see [config.w32](config.w32).

### PIE on Linux

Install the [PHP Installer for Extensions](https://github.com/php/pie), then run a [local installation](https://github.com/php/pie/blob/1.6.4/docs/extension-maintainers.md#checking-the-extension-will-work) from the repository root or an extracted source archive.

```bash
pie install
php --ri xid
php -r 'echo Xid\Id::generateString(), PHP_EOL;'
```

For a PHAR installation, replace `pie` with `php /path/to/pie.phar`. The extension version is **0.2.1**. The package `suyar/php-xid` has yet to be published on Packagist. To test installation by package name in a separate environment, point a local path repository at the directory containing `composer.json`.

```bash
pie repository:add path /absolute/path/to/php_xid
pie install 'suyar/php-xid:*@dev'
```

### Manual builds on Linux and macOS

```bash
phpize
./configure --enable-xid
make -j2
NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS="-q tests/cli"
make install
```

After manual installation, add `extension=xid.so` once to the relevant PHP configuration. If you used PIE, check automatic loading first with `php --ri xid`. CLI, FPM and Swoole may read different configuration files. Check the service configuration and restart the FPM or Swoole master process. Applications can require `"ext-xid": "^0.2"` in Composer.

## API

`Xid\Id` is an immutable final class implementing `Stringable` and `JsonSerializable`. Use its static factories to generate IDs or restore stored values.

| Static method | Behavior |
| --- | --- |
| `Id::generate(?int $unixSeconds = null): Id` | Returns an object. Defaults to the current Unix second. An explicit timestamp uses its low 32 bits. |
| `Id::generateString(?int $unixSeconds = null): string` | Returns the 20-character text directly and shares the counter with `generate()`. |
| `Id::fromString(string $text): Id` | Accepts 20 lowercase base32hex characters from `0-9a-v`. The last character must be `0` or `g`. |
| `Id::fromJson(string $json): Id` | Decodes a JSON string or JSON `null`. Invalid JSON throws `JsonException`. Invalid IDs and other JSON values throw `ValueError`. |
| `Id::fromBytes(string $bytes): Id` | Accepts exactly 12 bytes of arbitrary binary data. |
| `Id::nil(): Id`, `Id::fromNullableString(?string $text): Id` | Create the all-zero ID, or parse a nullable database value with `null` mapped to the all-zero ID. |

Invalid encodings and lengths throw `ValueError`. Enable `strict_types` to avoid implicit scalar conversions.

| Instance method | Behavior |
| --- | --- |
| `(string) $id`, `$id->bytes()` | Return 20 characters or 12 raw bytes respectively. The all-zero ID renders as 20 zeros. |
| `$id->timestamp()`, `$id->machine()`, `$id->pid()`, `$id->counter()` | Read the big-endian Unix seconds, three raw machine bytes, 16-bit effective PID and 24-bit counter. All numeric fields are nonnegative. |
| `$id->toDateTime(): DateTimeImmutable` | Returns the UTC timestamp with second precision. |
| `$id->isNil()`, `$id->isZero()` | Check whether all bytes are zero. |
| `$id->toNullableString()`, `$id->jsonSerialize()` | Return text for a nonzero ID or `null` for the all-zero ID. Use for nullable SQL text and `json_encode()`. |
| `$id->compare(Id $other): int` | Compares the raw bytes in order and returns −1, 0 or 1. |

For ID objects, `==` and `<=>` compare values and `===` checks object identity. For encoded strings, use `===` or `strcmp()` to avoid PHP's loose comparison of numeric strings such as `0e…`. IDs support `clone`. Dynamic properties and PHP's native serialization are disabled. Store the raw bytes or the encoded text.

## Generation and uniqueness

- **Machine identifier.** On first use, Linux tries `/etc/machine-id`, then `/sys/class/dmi/id/product_uuid`, then the hostname. It preserves trailing newlines in files. Windows uses MachineGuid from the 64-bit registry view and macOS uses the lowercase IOPlatformUUID, matching Go. Both fall back to the hostname. The extension takes the first three bytes of the SHA-256 digest, or uses random bytes if all sources fail.
- **Effective PID.** If `/proc/self/cpuset` is readable and longer than one byte, the extension XORs its IEEE CRC32 with the OS PID and takes the low 16 bits. Otherwise it uses the low 16 bits of the PID.
- **Process lifetime.** On Linux and macOS, the generator checks the full OS PID on each call. Windows reads it during initialization. Linux uses `MADV_WIPEONFORK` to clear the cached PID in children and falls back to `getpid()` on each call if the cache is unavailable. Children rebuild state on first use after a fork. Requests on the same FPM worker share one counter, as do Swoole coroutines and ZTS threads in one process. State ends with the process.
- **Counter limit.** Each generation increments a randomly seeded counter and writes its low 24 bits. The counter continues across seconds. Each combination of machine identifier, effective PID and timestamp allows **16,777,216 distinct values**. Clock rollbacks, process restarts and containers with matching identifiers can cause collisions. Use a unique index when storage must enforce uniqueness. IDs sort roughly by second without a strict global order. Never use them as access tokens.

## GitHub Actions

The [workflow](.github/workflows/ci.yml) runs on pushes, pull requests and manual dispatch. The table describes the configured matrix. See [GitHub Actions](https://github.com/suyar/php_xid/actions/workflows/ci.yml) for the results and artifacts of each commit, including exact PHP patch versions and build types.

| Environment | PHP | Checks |
| --- | --- | --- |
| Debian x86-64 and ARM64 | 8.2–8.6 | CLI, PHPT, Go interoperability and benchmarks, PHP memory stress, FPM, PIE |
| Alpine x86-64 | 8.2–8.6 | CLI and FPM |
| Ubuntu 24.04 x86-64 | 8.2–8.6 | Native CLI and FPM |
| macOS ARM64 | 8.2–8.6 | Native build, PHPT, Go interoperability and benchmarks |
| Windows x64 NTS and TS | 8.2–8.6 | DLL build and loading, PHPT, Go interoperability and benchmarks |
| [Swoole 6.1.15](https://github.com/swoole/swoole-src/blob/v6.1.15/composer.json#L6-L8) | 8.2–8.4 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.4 |
| [Swoole 6.2.8](https://github.com/swoole/swoole-src/blob/v6.2.8/composer.json#L6-L8) and [6.3.3](https://github.com/swoole/swoole-src/blob/v6.3.3/composer.json#L6-L8) | 8.2–8.5 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.5 |

The [Swoole matrix script](tests/swoole/matrix.py) intersects each upstream tag's `require.php` constraint with the target PHP versions and runs four concurrent threads on the highest compatible version per series. Linux FPM tests use FastCGI to check counter continuity over 1,000 requests to one worker, concurrent requests to two workers and worker recycling. PIE tests cover installation from source and from a local path repository, checking automatic loading in a fresh PHP process.

### Correctness and coverage

- PHPT covers immutability, exceptions, comparisons, JSON, date boundaries, PDO SQLite, signatures and type coercion. Each PHP version checks 4,096 Go vectors and 5,120 single-byte mutations. Go then verifies 4,096 PHP-generated IDs.
- Native tests use ASan, UBSan, real forks and eight threads to check counter wraparound and concurrent initialization. CI runs one million deterministic fuzz cases with mutations for both the default and scalar implementations. It also runs 100 million generation and codec iterations and records peak RSS. Each Debian PHP job generates 20 million additional IDs to check counters and growth in live memory.
- GCC gcov reports the native core and PHP 8.4 extension separately. The core requires 100% line and branch coverage. The extension includes expanded Zend macros and requires 95% line coverage, 80% of branches taken at least once and 90% of branches reached. Separate fixtures simulate read errors, entropy failures, competing initializers and an unavailable PID cache.
- The [IDE stub](stubs/xid.stub.php) is for indexing only. Keep it out of the application autoloader. CI checks signatures against the native extension through reflection and analyzes call sites with PHPStan level 9.

### Performance

The [CI benchmark](bench/compare/main.php) runs **ext-xid 0.2.1** alongside **ext-xid 0.2.0** (commit `4419415`) and **Go rs/xid v1.6.0** in each round. It measures ID generation, direct text generation, encoding and parsing. Each implementation warms up for 10,000 calls per operation. The benchmark rotates all six execution orders over 12 rounds of 200,000 calls per operation and reports medians.

Linux and Windows pin the benchmark to one CPU. macOS uses a single thread. Timing excludes communication and verification. See the Actions summaries and per-job JSON artifacts for samples and FPM or Swoole round-trip latencies. Shared runner timings are useful for tracking trends.

### Local checks

Run these commands from the repository root on Linux with Bash, GCC, Python 3, Composer and Docker. CI runs the full matrix, stress workloads and benchmarks.

```bash
tests/native/run.sh reports/core
tests/coverage/run.sh reports/extension
composer install
tests/static/run.sh
```

## License

[MIT](LICENSE), retaining the original rs/xid copyright notice.
