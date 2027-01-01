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

For a PHAR installation, replace `pie` with `php /path/to/pie.phar`. The extension version is **0.2.3**. The package `suyar/php-xid` has yet to be published on Packagist. To test installation by package name in a separate environment, point a local path repository at the directory containing `composer.json`.

```bash
pie repository:add path /absolute/path/to/php_xid
pie install 'suyar/php-xid:*@dev'
```

### Manual builds on Linux and macOS

Run from the source root. The full PHPT suite also needs PDO SQLite.

```bash
phpize
./configure --enable-xid
make -j2
TEST_PHP_EXECUTABLE="$(command -v php)" REPORT_EXIT_STATUS=1 \
    php -n run-tests.php -n -q --offline --show-diff -d extension="$PWD/modules/xid.so" tests/cli
make install
```

After manual installation, add `extension=xid.so` once to the relevant PHP configuration. If you used PIE, check automatic loading first with `php --ri xid`. CLI, FPM and Swoole may read different configuration files. Check the service configuration and restart the FPM or Swoole master process. Applications can require `"ext-xid": "^0.2"` in Composer.

## API

`Xid\Id` is an immutable final class implementing `Stringable` and `JsonSerializable`. Use its static methods to generate IDs, restore stored values or convert between formats.

| Static method | Behavior |
| --- | --- |
| `Id::generate(?int $unixSeconds = null): Id` | Returns an object. Defaults to the current Unix second. An explicit timestamp uses its low 32 bits. |
| `Id::generateString(?int $unixSeconds = null): string` | Returns the 20-character text directly and shares the counter with `generate()`. |
| `Id::fromString(string $text): Id` | Accepts 20 lowercase base32hex characters from `0-9a-v`. The last character must be `0` or `g`. |
| `Id::fromJson(string $json): Id` | Decodes a JSON string or JSON `null`. Invalid JSON throws `JsonException`. Invalid IDs and other JSON values throw `ValueError`. |
| `Id::fromBytes(string $bytes): Id` | Accepts exactly 12 bytes of arbitrary binary data. |
| `Id::bytesToString(string $bytes): string` | Encodes exactly 12 raw bytes as 20 canonical lowercase base32hex characters. |
| `Id::stringToBytes(string $text): string` | Validates the same text as `fromString()` and returns a 12-byte binary string, preserving NUL bytes. |
| `Id::nil(): Id`, `Id::fromNullableString(?string $text): Id` | Create the all-zero ID, or parse a nullable database value with `null` mapped to the all-zero ID. |

Use `bytesToString()` and `stringToBytes()` when you only need the converted string. Both skip the intermediate `Id` object and use the same validation as the factories. Invalid encodings and lengths throw `ValueError`. Enable `strict_types` to avoid implicit scalar conversions.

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

Both generation methods read the system clock in whole Unix seconds by default. Near a second boundary, PHP's `time()` may already report the next second. When the timestamp must match your application, read `$seconds = time()` once and pass it to `Id::generate($seconds)` or `Id::generateString($seconds)`.

- **Machine identifier.** On first use, Linux tries `/etc/machine-id`, then `/sys/class/dmi/id/product_uuid`, then the hostname. It preserves trailing newlines in files. Windows uses MachineGuid from the 64-bit registry view and macOS uses the lowercase IOPlatformUUID, matching Go. Both fall back to the hostname. The extension takes the first three bytes of the SHA-256 digest, or uses random bytes if all sources fail.
- **Effective PID.** On Linux, if `/proc/self/cpuset` is readable and longer than one byte, the extension XORs its IEEE CRC32 with the OS PID and takes the low 16 bits. Otherwise it uses the low 16 bits of the PID.
- **Process lifetime.** On Linux and macOS, the generator checks the full OS PID on each call. Windows reads it during initialization. Linux uses `MADV_WIPEONFORK` to clear the cached PID in children and falls back to `getpid()` on each call if the cache is unavailable. Children rebuild state on first use after a fork. Requests on the same FPM worker share one counter, as do Swoole coroutines and ZTS threads in one process. State ends with the process.
- **Counter limit.** Each generation increments a randomly seeded counter and writes its low 24 bits. The counter continues across seconds. Each combination of machine identifier, effective PID and timestamp allows **16,777,216 distinct values**. Clock rollbacks, process restarts and containers with matching identifiers can cause collisions. Use a unique index when storage must enforce uniqueness. IDs sort roughly by second without a strict global order. Never use them as access tokens.

## GitHub Actions

The [workflow](.github/workflows/ci.yml) runs on pushes, pull requests and manual dispatch. The table describes the configured matrix. See [GitHub Actions](https://github.com/suyar/php_xid/actions/workflows/ci.yml) for the results and artifacts of each commit, including exact PHP patch versions and build types.

| Environment | PHP | Checks |
| --- | --- | --- |
| Debian x86-64 and ARM64 | 8.2–8.6 | CLI and FPM in Docker, PHPT, Go interoperability and benchmarks, PHP memory stress, PIE |
| [Alpine x86-64](tests/platform/alpine.sh) | 8.2–8.6 | CLI and FPM in one musl container, PHPT, Go interoperability and benchmarks, PHP memory stress |
| Ubuntu 24.04 x86-64 | 8.2–8.6 | Native [CLI](tests/platform/run.sh) and [FPM](tests/fpm/ubuntu.sh), PHPT, Go interoperability and benchmarks |
| macOS ARM64 | 8.2–8.6 | Native build, PHPT, Go interoperability and benchmarks |
| Windows x64 NTS and TS | 8.2–8.6 | DLL build and loading, PHPT, Go interoperability and benchmarks |
| [Swoole 6.1.15](https://github.com/swoole/swoole-src/blob/v6.1.15/composer.json#L6-L8) | 8.2–8.4 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.4 |
| [Swoole 6.2.8](https://github.com/swoole/swoole-src/blob/v6.2.8/composer.json#L6-L8) and [6.3.3](https://github.com/swoole/swoole-src/blob/v6.3.3/composer.json#L6-L8) | 8.2–8.5 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.5 |

The [Swoole matrix script](tests/swoole/matrix.py) intersects each upstream tag's `require.php` constraint with the target PHP versions. Each series also gets a four-thread test on its highest compatible PHP version.

All three Linux distributions use the same [FastCGI checks](tests/fpm/client.php) for FPM. They verify counter continuity over 1,000 requests to one worker, concurrent requests to two workers and recycling after eight requests per worker. On Debian, [PIE 1.6.4](tests/pie/run.sh) installs the extension from source and by package name from a local path repository in separate containers. A fresh PHP process checks automatic loading after each installation.

### Correctness and coverage

- PHPT covers immutability, exceptions, comparisons, JSON, date boundaries, PDO SQLite, signatures and type coercion.
- Each CLI build runs the [PHP interoperability checks](tests/cli/interop.php) against the [Go reference program](tests/reference/main.go). PHP checks 4,096 binary/text pairs and all 256 byte values at each of 20 text positions (5,120 cases). Go then verifies the bytes, canonical text and uniqueness of 4,096 PHP-generated IDs at a fixed timestamp.
- Native tests use ASan, UBSan, real forks and eight threads to check counter wraparound and concurrent initialization. CI runs one million deterministic fuzz cases with mutations for both the default and scalar implementations. It also runs 100 million generation and codec iterations and records peak RSS.
- Each Debian and Alpine PHP job [generates 20 million additional IDs](tests/cli/stress.php) under a 32 MiB PHP memory limit, checking counters and growth in live memory. [Nested fork tests](tests/cli/fork.php) run on every target PHP version on Alpine and on PHP 8.4 on Debian.
- GCC gcov reports the native core and PHP 8.4 extension separately. The core requires 100% line and branch coverage. The extension includes expanded Zend macros and requires 95% line coverage, 80% of branches taken at least once and 90% of branches reached. Separate fixtures simulate read errors, entropy failures, competing initializers and an unavailable PID cache.
- The [IDE stub](stubs/xid.stub.php) is for indexing only. Keep it out of the application autoloader. CI checks signatures against the native extension through reflection and analyzes call sites with PHPStan level 9.

### Performance

The [CI benchmark](bench/compare/main.php) compares **ext-xid 0.2.3**, **0.2.2** (`fe6ce79`), **0.2.0** (`4419415`) and [**Go rs/xid v1.6.0**](bench/compare/main.go) on the same machine. The `compare.json` artifact records seven operations. All four implementations use the same encoding and parsing inputs.

| Operation | PHP | Go |
| --- | --- | --- |
| `generate` | `Id::generate()` | `xid.New()` |
| `generateString` | `Id::generateString()` | `xid.New().String()` |
| `encode` | `(string) $id` on an existing ID | `id.String()` |
| `fromString` | `Id::fromString()` on a fixed text ID | `xid.FromString()` on the same ID |
| `fromStringVaried` | `Id::fromString()` cycling through 256 precomputed strings | `xid.FromString()` on the same sequence |
| `fromBytes` | `Id::fromBytes()` on a fixed 12-byte value | `xid.FromBytes()` on the same bytes |
| `fromBytesVaried` | `Id::fromBytes()` cycling through the 256 raw values behind `fromStringVaried` | `xid.FromBytes()` on the same sequence |

The parsing benchmarks include the cost of returning an ID. Go returns a `[12]byte` value that the compiler can copy directly. PHP creates a distinct, reference-counted `Xid\Id` object on each call and releases the previous result when the loop replaces it. The PHP/Go ratio includes this difference in object lifetime.

CI starts five independent groups of four fresh worker processes, one for each extension build and one for Go. Every worker warms up with 10,000 calls per operation. The benchmark rotates the starting position and runs each order forward and backward. That gives eight measured rounds per group and **40 rounds in total**, with 200,000 calls per worker per operation per round.

The reported ns/op is the median of the round averages. Timing includes loops and API calls, excluding startup, input preparation, communication and verification. Linux and Windows pin the comparison to one CPU. macOS runs single-threaded loops without CPU pinning.

The Actions summary shows the PHP/Go time ratio and the change in time per operation relative to 0.2.2 and 0.2.0. Negative percentages mean faster operations. The raw samples are in `compare.json`.

The separate [PHP CLI benchmark](bench/cli.php) in `cli.json` compares direct conversion with the equivalent two-step operation on the same fixed ID.

| Direct operation | Via an ID object |
| --- | --- |
| `bytesToString` | `bytesToStringViaId` runs `(string) Id::fromBytes($raw)` |
| `stringToBytes` | `stringToBytesViaId` runs `Id::fromString($text)->bytes()` |

It warms up each operation with 10,000 calls, then alternates the order over seven rounds of 100,000 calls. It checks each conversion's final result outside the timed loop and reports the median of the round averages.

The [FPM and Swoole HTTP benchmark](tests/bench.inc) reports server generation time separately from client p50/p95 round trips for requests generating one or 1,000 text IDs. Shared runner timings are useful for tracking trends.

## Local tests and benchmarks

Run [`tests/local.sh`](tests/local.sh) from the repository root with Bash, Go 1.22+ and Python 3. Each mode runs PHPT, Go interoperability checks and CLI benchmarks. With no arguments it selects Debian and PHP 8.4.

### Native PHP on Linux or macOS

Put matching versions of `php`, `phpize` and `php-config` first on `PATH`. Install the build tools listed above and PDO SQLite. The version argument checks the selected toolchain. To test another PHP version, change `PATH` first. Native mode builds and loads the extension in a temporary directory, leaves system extensions and configuration untouched, and tests CLI only.

```bash
tests/local.sh native 8.4
```

### Debian and Alpine in Docker

On a Linux host with Docker, list one or more PHP versions to test in sequence. Both modes also run the FPM FastCGI checks and benchmark.

```bash
tests/local.sh debian 8.2 8.3 8.4 8.5 8.6
XID_REPORT_DIR=reports/check tests/local.sh alpine 8.2 8.3 8.4 8.5 8.6
```

### Reports and comparison versions

Reports go to `reports/local/<mode>-<version>/` by default. `XID_REPORT_DIR` changes the parent directory. For example, the Alpine command above writes the PHP 8.4 comparison to `reports/check/alpine-8.4/compare.json`.

The script extracts the two earlier versions from local Git history into temporary directories. If a revision is missing, it skips that version and adjusts the round count. A source archive without Git history still compares the current build with Go. To supply your own source directories, set `XID_BASELINE_DIR` for 0.2.2 and `XID_REFERENCE_DIR` for 0.2.0.

### Coverage and static analysis

On Linux with GCC, Docker and Composer, run these additional checks from the repository root.

```bash
tests/native/run.sh reports/core
tests/coverage/run.sh reports/extension
composer install
tests/static/run.sh
```

## License

[MIT](LICENSE), retaining the original rs/xid copyright notice.
