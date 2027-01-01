# ext-xid

**English** · [简体中文](README.zh-CN.md)

[![XID CI](https://github.com/suyar/php-xid/actions/workflows/ci.yml/badge.svg)](https://github.com/suyar/php-xid/actions/workflows/ci.yml)

A native C extension for 64-bit PHP 8.2–8.6 on Linux, macOS and Windows. Generate and parse IDs compatible with the 12-byte binary and 20-character text formats of [rs/xid v1.6.0](https://github.com/rs/xid/tree/v1.6.0). Each process shares one atomic counter across requests and threads. The extension runs without APCu, Go or Swoole.

For completion in VS Code and PhpStorm or type checking with PHPStan, install the [IDE stubs](#ide-and-static-analysis). They work even when the extension is absent on your development machine.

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

### Install with PIE

Once [Packagist](https://packagist.org/packages/suyar/php-xid) indexes the v0.4.3 tag, use the [PHP Installer for Extensions](https://github.com/php/pie) to install this exact version. PIE builds from source on Linux and macOS. On Windows x64 it selects a prebuilt ZIP for your PHP version, thread mode and compiler.

```sh
pie install suyar/php-xid:0.4.3
php --ri xid
```

If you downloaded the PHAR, replace `pie` with `php /path/to/pie.phar`. Check that the output shows version `0.4.3`. If you run FPM or Swoole, verify its PHP configuration and restart the master process.

See the [release notes](docs/releases/v0.4.3.md) for deployment guidance. For manual installation, download the [v0.4.3 release assets](https://github.com/suyar/php-xid/releases/tag/v0.4.3) and compare the SHA-256 digest of each archive with its entry in `SHA256SUMS`.

### Manual installation on Windows x64

1. Check the PHP version and **Thread Safety** in `php -i`. Select TS if enabled or NTS if disabled.
2. Extract `php-xid-0.4.3-windows-x64.zip`. Choose the matching directory, such as `php-8.4-windows-x64-nts` for PHP 8.4 NTS.
3. Copy `php_xid.dll` to `extension_dir`, add `extension=php_xid.dll` to the target `php.ini`, restart the service and verify with `php --ri xid`.

For source builds, see [config.w32](config.w32).

### Local PIE installation on Linux

From the repository root or the extracted `php-xid-0.4.3.tar.gz`, run a [local installation](https://github.com/php/pie/blob/1.6.4/docs/extension-maintainers.md#checking-the-extension-will-work) without waiting for Packagist indexing.

```bash
pie install
php --ri xid
php -r 'echo Xid\Id::generateString(), PHP_EOL;'
```

To test installation by package name in a separate environment, point a local path repository at the directory containing `composer.json`.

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

After manual installation, add `extension=xid.so` once to the relevant PHP configuration. If you used PIE, check automatic loading first with `php --ri xid`. CLI, FPM and Swoole may read different configuration files. Check the service configuration and restart the FPM or Swoole master process. Applications can require `"ext-xid": "^0.4"` in Composer.

## IDE and static analysis

Install [`suyar/php-xid-stubs`](https://packagist.org/packages/suyar/php-xid-stubs) as a development dependency in your application directory.

```sh
composer require --dev suyar/php-xid-stubs
```

To pin the stubs to the installed extension, check `php --ri xid` on the application server and replace `X.Y.Z` in `composer require --dev suyar/php-xid-stubs:X.Y.Z` with that version.

| Tool | Setup |
| --- | --- |
| VS Code | Install [PHP Intelephense](https://marketplace.visualstudio.com/items?itemName=bmewburn.vscode-intelephense-client) and open the folder containing your application's `composer.json`. |
| PhpStorm | Open the Composer project and let it finish indexing. If `Xid\Id` is unresolved, check **Settings → PHP → Composer → Add packages as libraries**. |
| PHPStan | Enable `phpstan/extension-installer` or add `vendor/suyar/php-xid-stubs/extension.neon` to `includes` in `phpstan.neon`. |

Type `Xid\Id::` to discover the factories. When you iterate over the result of `bytesToIds()`, the editor infers each element as `Xid\Id` and suggests instance methods after `->`. See [signature help, navigation and single-file setup](stubs/README.md).

The stubs register no runtime autoloader. To run the application, [install the native extension](#installation). You can omit the stubs in production with `composer install --no-dev`.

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
| `Id::bytesToStrings(string $bytes): array` | Encodes consecutive 12-byte records as a list of canonical strings. The input length must be a multiple of 12. |
| `Id::bytesToIds(string $bytes): array` | Parses consecutive 12-byte records into a list of independent `Id` objects. The input length must be a multiple of 12. |
| `Id::stringsToBytes(array $texts): string` | Decodes a list of canonical strings into consecutive 12-byte records without separators. |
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

For two IDs, `==` and `<=>` compare values and `===` checks object identity. An `Id` and a string compare byte by byte using the canonical text in either order. For **two strings**, use `===` or `strcmp()` because PHP can treat different `0e…` strings as numeric zero. IDs support `clone`. Dynamic properties and native serialization are disabled. Store the raw bytes or encoded text.

On PHP 8.2 and 8.3, `toDateTime()` uses the date parser and clears earlier date diagnostics. Read `DateTimeImmutable::getLastErrors()` immediately after parsing user input. PHP 8.4+ preserves the diagnostics. `timestamp()` has no such side effect on any supported version.

### Batch conversion

All three methods preserve order and duplicates. Empty binary input produces an empty list. An empty list passed to `stringsToBytes()` produces an empty string. Choose a batch size that fits PHP's array and memory limits.

```php
use Xid\Id;

$texts = ['9m4e2mr0ui3e8a215n4g', '00000000000000000000'];
$packed = Id::stringsToBytes($texts);
var_dump(strlen($packed));                        // int(24)
var_dump(Id::bytesToStrings($packed) === $texts); // bool(true)
$ids = Id::bytesToIds($packed);                  // Available since 0.4.2
var_dump($ids[1]->isNil());                       // bool(true)
```

`stringsToBytes()` requires consecutive integer keys starting at zero. An invalid list or malformed text throws `ValueError`. A non-string element throws `TypeError` even in weak typing mode. Element errors identify the zero-based index. The call returns no partial output.

Use `fromBytes()` for one record. For many records, `bytesToIds()` creates the objects in one pass without PHP `substr()` calls for individual IDs. Equal records still have distinct object identities. Invalid lengths throw `ValueError`. If you only need text, `bytesToStrings()` avoids allocating the intermediate objects.

For a large packed buffer, convert 256 records at a time and consume each result before reading the next block. Keeping all the output arrays would defeat the memory saving. For the reverse conversion, slice the input list with `array_slice($texts, $offset, 256)`.

```php
for ($offset = 0, $size = strlen($packed); $offset < $size; $offset += 12 * 256) {
    foreach (Id::bytesToStrings(substr($packed, $offset, 12 * 256)) as $text) {
        echo $text, PHP_EOL;
    }
}
```

### Interoperability with Go

The binary and canonical text formats match [rs/xid v1.6.0](https://github.com/rs/xid/blob/v1.6.0/id.go). Exchange timestamps as Unix seconds because `toDateTime()` uses UTC and Go's `Time()` uses local time. For JSON, send the canonical quoted ID or `null`. PHP decodes JSON escapes before validating an ID, while [Go v1.6.0](https://github.com/rs/xid/blob/v1.6.0/id.go#L245-L257) reads the bytes inside the quotes literally. For SQL text use `toNullableString()` and `fromNullableString()`. For binary columns use `bytes()` and `fromBytes()`.

## Generation and uniqueness

Both generation methods read the system clock in whole Unix seconds by default. Near a second boundary, PHP's `time()` may already report the next second. When the timestamp must match your application, read `$seconds = time()` once and pass it to `Id::generate($seconds)` or `Id::generateString($seconds)`.

- **Automatic machine identifier.** Linux tries `/etc/machine-id`, then `/sys/class/dmi/id/product_uuid`, then the hostname. It preserves trailing newlines in files. Windows uses MachineGuid from the 64-bit registry view and macOS uses the lowercase IOPlatformUUID. Both fall back to the hostname. The extension takes the first three bytes of the SHA-256 digest, or uses random bytes if all sources fail.
- **Effective PID.** On Linux, if `/proc/self/cpuset` is readable and longer than one byte, the extension XORs its IEEE CRC32 with the OS PID and takes the low 16 bits. Otherwise it uses the low 16 bits of the PID.
- **Process lifetime.** On Linux and macOS, the generator checks the full OS PID on each call. Windows reads it during initialization. Linux uses `MADV_WIPEONFORK` to clear the cached PID in children and falls back to `getpid()` on each call if the cache is unavailable. Children rebuild state on first use after a fork. Requests on the same FPM worker share one counter, as do Swoole coroutines and ZTS threads in one process. State ends with the process.
- **Counter limit.** Each generation increments a randomly seeded counter and writes its low 24 bits. The counter continues across seconds. Each combination of machine identifier, effective PID and timestamp allows **16,777,216 distinct values**. Clock rollbacks, process restarts and containers with matching identifiers can cause collisions. Use a unique index when storage must enforce uniqueness. IDs sort roughly by second without a strict global order. Never use them as access tokens.

The counter wraps without waiting or throwing. With one fixed timestamp, the first and 16,777,217th consecutive IDs from one generator match. A change of second changes the timestamp field even if a counter repeats.

On macOS the extension uses IOKit directly. [Go v1.6.0](https://github.com/rs/xid/blob/v1.6.0/hostid_darwin.go) looks up `ioreg` on `PATH`. A restricted `PATH` can make Go fall back to the hostname while PHP still obtains the UUID. Check both machine fields when deploying under a service account.

### Setting the machine identifier

When containers share the same identity and PID range, assign each a distinct `XID_MACHINE_ID` in its process environment. The extension follows [the upstream override rules](https://github.com/rs/xid/blob/34d39051ca0d70f40a8cd8c5491ef835e624b71d/id.go#L148-L165). Go v1.6.0 itself uses automatic discovery.

```bash
XID_MACHINE_ID=66051 php -r 'echo bin2hex(Xid\Id::generate()->machine()), PHP_EOL;'
# 010203
```

- An unset or empty value enables automatic discovery. Decimal values from `0` to `16777215` set the three bytes directly in big-endian order. Leading zeroes, an optional `+` and negative zero are accepted. Spaces, hex prefixes and out-of-range numbers are invalid.
- The first generation attempt reads the setting. An invalid value throws `ValueError` and allows a retry after correction. Parsing stored IDs works independently. After successful initialization the setting stays fixed until process restart or a fork into a child.
- For PHP-FPM, put `env[XID_MACHINE_ID] = 66051` in the pool configuration and restart the workers. FastCGI parameters and HTTP headers cannot override it. Configure the environment before serving requests to avoid a request's `putenv()` affecting the worker's first generation.

### Docker and collision risks

**Leave both settings unset for Go rs/xid v1.6.0 machine discovery.** If replicas share a machine ID file or product UUID, use `XID_CONTAINER_MODE=1` with distinct system hostnames. When you control the assignment, give each replica its own `XID_MACHINE_ID` across all hosts writing to the same dataset. An explicit ID gives deterministic separation between those replicas.

| Process environment | Machine bytes |
| --- | --- |
| Nonempty `XID_MACHINE_ID` | The supplied 24-bit value takes precedence. The container flag is ignored. |
| Neither setting, or `XID_CONTAINER_MODE` empty or `0` | Default automatic discovery |
| `XID_CONTAINER_MODE=1` with no explicit ID | First three bytes of SHA-256 over `"xid:container:v1\0"`, the full 32-byte automatic source digest and the system hostname, in that order |

In container mode, one thread reads the system hostname per initialization attempt. Other threads share the successful result. The extension ignores the `HOSTNAME` environment variable and HTTP headers. When the hostname is also the fallback machine source, both positions use that hostname. If the system hostname is empty or unavailable, generation throws `Error`. A flag other than empty, `0` or `1` throws `ValueError`. Correct the environment and retry. The PID, counter, wire format and parsing are unchanged. Go can read these IDs, but its default generator does not apply this hostname mix.

On Windows, container mode with an available MachineGuid reads the [DNS name](https://learn.microsoft.com/en-us/windows/win32/api/sysinfoapi/nf-sysinfoapi-getcomputernameexw) directly for short, unqualified ASCII names containing letters, digits and hyphens. It preserves case. A domain suffix, `CLUSTER_NETWORK_NAME`, other characters or a failed lookup select the original [Winsock lookup](https://learn.microsoft.com/en-us/windows/win32/api/winsock2/nf-winsock2-gethostname). A custom Winsock provider can report a different name. Compare `$id->machine()` across versions before a rolling update in such environments, or set `XID_MACHINE_ID` explicitly. Default mode keeps its original discovery rules.

For example, with an image that already includes ext-xid, set the flag on a service in Docker Compose. Give each replica a distinct system hostname. Avoid a fixed `hostname` shared by every replica.

```yaml
services:
  php:
    image: my-php-with-xid
    environment:
      XID_CONTAINER_MODE: "1"
```

For FPM pools that clear the environment, set `env[XID_CONTAINER_MODE] = 1` in the pool or pass through a per-replica override with `env[XID_MACHINE_ID] = $XID_MACHINE_ID`. Restart FPM or the Swoole master after changing the environment. Check the effective fields in a real worker on each replica, including during a rolling deployment. A separate CLI process may see different settings or file permissions.

```php
$id = Xid\Id::generate();
printf("machine=%s pid=%04x\n", bin2hex($id->machine()), $id->pid());
```

Two IDs collide only when **Unix second, three machine bytes, effective PID and counter** all match. Equal machine and PID fields identify a shared counter space. Independent processes start at random offsets, so their counter ranges can overlap even at low rates.

| Risk | Mitigation |
| --- | --- |
| Shared or cloned `/etc/machine-id`, visible host UUID, or identical fallback hostname. Containers often reuse PID 1 and may expose the same cpuset. | Enable container mode with different hostnames, or assign distinct machine IDs. Inspect the effective fields above. |
| Equal source and hostname, reuse of one explicit ID, or different inputs hashing to the same 24-bit value | Allocate unique explicit IDs across the deployment, including overlapping old and new replicas. Never put a single override in a shared image. |
| PID reuse after a restart or two PIDs with the same low 16 bits and mask | Avoid reusing the same machine/PID pair within one second. Give overlapping workers separate identities. |
| Counter wrap, a clock rollback or repeatedly passing an old timestamp | Keep clocks synchronized. Avoid reusing a fixed second. Split load across independent identities before exhausting the 24-bit space. |

For strict uniqueness, enforce a unique constraint at the write boundary. On an ID conflict, generate a fresh ID and retry the write with a bounded retry policy. Investigate repeated conflicts. Container mode reduces risk and cannot guarantee uniqueness for arbitrary hostnames.

## GitHub Actions

The [workflow](.github/workflows/ci.yml) runs on pushes, pull requests and manual dispatch. The table describes the configured matrix. See [GitHub Actions](https://github.com/suyar/php-xid/actions/workflows/ci.yml) for the results and artifacts of each commit, including exact PHP patch versions and build types.

The `xid-results` artifact includes [verified](tests/report.py) English and Chinese summaries, `benchmarks.csv`, a CSV for each PHP minor version, a Windows x64 DLL archive and SHA-256 checksums. Run `sha256sum -c SHA256SUMS` in the extracted directory. Each job also retains its own measurements.

CI builds the source, Windows PIE archives and benchmark reports in the `xid-release` artifact and runs [installation checks](.github/workflows/pie.yml) on Linux and Windows. Pushing a stable tag such as `v0.4.3` starts the [release workflow](.github/workflows/release.yml). It requires a successful push build of the same commit on `main`, publishes the tested files, verifies their digests, syncs Packagist and installs the public package on PHP 8.2–8.6. To resume a release, rerun the failed jobs on that tag.

For each stable `vX.Y.Z` release, GitHub Actions syncs the tagged [`stubs/`](stubs/) directory to [`suyar/php-xid-stubs`](https://github.com/suyar/php-xid-stubs) and publishes the same version on [GitHub Releases](https://github.com/suyar/php-xid-stubs/releases) and [Packagist](https://packagist.org/packages/suyar/php-xid-stubs).

Edit the declarations in this repository's `stubs/` directory. The `STUBS_DEPLOY_KEY` secret holds the private half of a write-enabled deploy key for the stubs repository. Keep its main branch in sync through this workflow. The branch and tag are pushed atomically. A conflicting tag stops publication. Manually run the [stubs workflow](.github/workflows/stubs.yml) on `main` to preview the push and check an existing version without publishing. If the [stubs release job](https://github.com/suyar/php-xid-stubs/actions/workflows/release.yml) fails, rerun it first, then rerun the failed jobs in the extension repository.

Set repository secrets `PACKAGIST_USERNAME` and `PACKAGIST_TOKEN` for automatic publication. First registration requires the main API token. Replace it with the safe token for subsequent updates.

| Environment | PHP | Checks |
| --- | --- | --- |
| Debian x86-64 and ARM64 | 8.2–8.6 | CLI and FPM in Docker, PHPT, Go interoperability and benchmarks, PHP memory stress, PIE, [multi-container uniqueness](tests/containers/run.sh) |
| [Alpine x86-64](tests/platform/alpine.sh) | 8.2–8.6 | CLI and FPM in one musl container, PHPT, Go interoperability and benchmarks, PHP memory stress |
| Ubuntu 24.04 x86-64 | 8.2–8.6 | Native [CLI](tests/platform/run.sh) and [FPM](tests/fpm/ubuntu.sh), PHPT, Go interoperability and benchmarks |
| macOS ARM64 | 8.2–8.6 | Native build, PHPT, Go interoperability and benchmarks |
| Windows x64 NTS and TS | 8.2–8.6 | DLL build and loading, PHPT, Go interoperability and benchmarks |
| [Swoole 6.1.15](https://github.com/swoole/swoole-src/blob/v6.1.15/composer.json#L6-L8) | 8.2–8.4 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.4 |
| [Swoole 6.2.8](https://github.com/swoole/swoole-src/blob/v6.2.8/composer.json#L6-L8) and [6.3.3](https://github.com/swoole/swoole-src/blob/v6.3.3/composer.json#L6-L8) | 8.2–8.5 | HTTP coroutines, worker reloads, benchmarks and additional thread tests on 8.5 |

The [Swoole matrix script](tests/swoole/matrix.py) intersects each upstream tag's `require.php` constraint with the target PHP versions. Each series also gets a four-thread test on its highest compatible PHP version. Each combination runs with the container flag off and on. The artifacts include `swoole.json` and `swoole-container.json`.

All three Linux distributions use the same [FastCGI checks](tests/fpm/client.php) for FPM. They verify counter continuity over 1,000 requests to one worker, concurrent requests to two workers and recycling after eight requests per worker. The tests also check pool-level machine IDs and send a conflicting FastCGI parameter to verify isolation. On Debian, [PIE 1.6.4](tests/pie/run.sh) installs the extension from an extracted Git archive and by package name from a local path repository in separate containers. A fresh PHP process checks automatic loading after each installation. In `fpm.json`, `bench` and `container_bench` compare two single-worker pools with the container flag off and on.

PIE 1.6.4 does not expose Composer’s `php-64bit` platform package for the target interpreter. The development dependencies check it in Composer. The C header enforces 64-bit builds, and the PIE smoke test checks word size and the exact loaded extension version.

### Correctness and coverage

- Every Debian job starts three real containers with a shared synthetic `/etc/machine-id`, separate hostnames and PHP as PID 1. Each generates six million IDs per mode at a fixed Unix second. The test checks every ID and computes the exact union of counter ranges per machine and effective PID. It requires zero duplicates in container mode. With identical effective PIDs, the default comparison deliberately exceeds 2²⁴ and must reproduce overlap. This is a stress case, not a production collision rate. See `containers.json` for both counts, repeated-hostname and explicit-ID checks. `control_status` is `reproduced` when the default mode produces duplicates and `inconclusive` when different effective PIDs prevent the control from showing overlap.
- PHPT covers immutability, exceptions, comparisons, JSON, date boundaries, PDO SQLite, signatures and type coercion. A separate [PHP 8.4 debug build](tests/sanitizers/run.sh) instruments PHP and the extension with ASan and UBSan under `USE_ZEND_ALLOC=0`. It checks weak references, cycles, initialization retries and batch errors. SQLite runs only in the regular suite.
- A [ZTS test](tests/swoole/initialize.sh) delays hostname lookup in a test build while four threads race. It verifies a single successful lookup and a clean retry after a simulated failure. Benchmarks use the ordinary build.
- Each CLI build runs the [PHP interoperability checks](tests/cli/interop.php) against the [Go reference program](tests/reference/main.go). PHP checks 4,096 binary/text pairs in both directions, individually and in a batch, and tries all 256 byte values at each of 20 text positions (5,120 cases). Go then verifies the bytes, canonical text and uniqueness of 4,096 PHP-generated IDs at a fixed timestamp. Both generators also run through 2²⁴ + 2 calls to verify wraparound and continuity across seconds.
- CLI and FPM [launch the reference program](tests/cli/identity.inc) under the same user in the same environment as PHP. With automatic discovery enabled, the tests compare machine bytes and PID masks. Each process computes its mask by XORing the effective PID with the low 16 bits of its own OS PID.
- Native tests use ASan, UBSan, real forks and eight threads to check counter wraparound and concurrent initialization. CI runs one million deterministic fuzz cases with mutations for both the default and scalar implementations. It also runs 100 million generation and codec iterations and records peak RSS.
- Each Debian and Alpine PHP job [generates 20 million additional IDs](tests/cli/stress.php) under a 32 MiB PHP memory limit, checking counters and growth in live memory. [Nested fork tests](tests/cli/fork.php) run on every target PHP version on Alpine and on PHP 8.4 on Debian.
- GCC gcov reports the native core, the PHP 8.4 extension and the machine override parser separately. The core requires 100% line and branch coverage. Both extension files require 95% line coverage, 80% of branches taken at least once and 90% of branches reached, including expanded Zend macros. Separate fixtures simulate read errors, entropy failures, competing initializers and an unavailable PID cache.
- The [IDE stub](stubs/xid.stub.php) is for indexing only. Keep it out of the application autoloader. CI checks signatures against the native extension through reflection and analyzes call sites with PHPStan level 9. A [separate Composer project](tests/ide/run.sh) exercises Intelephense completion and navigation.

### Performance

The [CLI comparison](bench/compare/main.php) runs **ext-xid 0.4.3**, **0.4.2** (`2c6582f`), **0.4.1** (`827507b`) and [**Go rs/xid v1.6.0**](bench/compare/main.go) on the same machine. The `compare.json` artifact records 12 operations. The varied inputs and all five conversions share a sequence of 256 precomputed IDs.

| Operation | PHP | Go |
| --- | --- | --- |
| `generate` | `Id::generate()` | `xid.New()` |
| `generateString` | `Id::generateString()` | `xid.New().String()` |
| `encode` | `(string) $id` on an existing ID | `id.String()` |
| `fromString` | `Id::fromString()` on a fixed text ID | `xid.FromString()` on the same ID |
| `fromStringVaried` | `Id::fromString()` cycling through 256 precomputed strings | `xid.FromString()` on the same sequence |
| `fromBytes` | `Id::fromBytes()` on a fixed 12-byte value | `xid.FromBytes()` on the same bytes |
| `fromBytesVaried` | `Id::fromBytes()` cycling through the 256 raw values behind `fromStringVaried` | `xid.FromBytes()` on the same sequence |
| `bytesToString` | `Id::bytesToString()` | `xid.FromBytes()` followed by `String()` |
| `stringToBytes` | `Id::stringToBytes()` | `xid.FromString()` followed by `Bytes()` |
| `bytesToStrings` | `Id::bytesToStrings()` on 3,072 packed bytes | Loop over 256 records and return a `[]string` |
| `stringsToBytes` | `Id::stringsToBytes()` on 256 strings | Decode each ID and copy it into one 3,072-byte buffer |
| `bytesToIds` | `Id::bytesToIds()` on 3,072 packed bytes | Slice the same input and call `xid.FromBytes()` for each of 256 values in a new `[]xid.ID` |

The parsing benchmarks include the cost of returning an ID. Go returns a `[12]byte` value that the compiler can copy directly. PHP creates a distinct, reference-counted `Xid\Id` object on each call and releases the previous result when the loop replaces it. The PHP/Go ratio includes this difference in object lifetime.

All three extension versions use native methods for batch text conversions. Versions 0.4.3 and 0.4.2 also use native `bytesToIds()`. Version 0.4.1 uses a PHP loop with `substr()` and `fromBytes()` to build the same list of objects. Go stores its 12-byte values contiguously in a slice. Each implementation checks the entire final batch after timing.

CI starts five groups of five fresh processes. Generation runs in two separate 0.4.3 workers, one with default discovery and one with `XID_CONTAINER_MODE=1`. Other operations use the default worker only. The comparison rotates the order in both directions for ten rounds per group, **50 measured rounds in total**. Initialization and hostname lookup happen before timing. Each single-ID operation has 10,000 warmup calls per group and 200,000 calls per round. Batch operations use 40 warmup batches and 782 measured batches per round, or 200,192 IDs per round.

`first_call.generateString` measures lazy initialization separately, excluding interpreter startup and extension loading. CI uses 20 fresh processes per configuration. Both 0.4.3 and 0.4.2 run in default and container modes, alternating which version goes first. Version 0.4.1 runs in default mode. Each worker’s machine field is checked outside timing. Go v1.6.0 initializes at package load, so these PHP measurements have no direct Go counterpart.

The Actions summary reports the median of the round averages in **ns/ID**, throughput in IDs/s, the PHP/Go time ratio and changes relative to 0.4.2 and 0.4.1. Negative percentages mean less time per ID. Timing includes loops and API calls, excluding startup, input preparation, communication and verification. Linux and Windows pin the comparison to one CPU. macOS runs single-threaded loops without CPU pinning. The two generation rows also include `container_over_php` and `container_over_go` in `compare.json`.

For comparisons, `paired` records the median of the changes calculated within each round and their median absolute deviation (MAD) in percentage points. A small change relative to the MAD can reflect scheduling noise. The original ratios of independent medians remain available in the individual JSON reports.

The separate [PHP CLI benchmark](bench/cli.php) in `cli.json` compares direct conversion with the equivalent two-step operation on the same fixed ID.

| Direct operation | Via an ID object |
| --- | --- |
| `bytesToString` | `bytesToStringViaId` runs `(string) Id::fromBytes($raw)` |
| `stringToBytes` | `stringToBytesViaId` runs `Id::fromString($text)->bytes()` |

It warms up each operation with 10,000 calls, then alternates the order over seven rounds of 100,000 calls. It checks each conversion's final result outside the timed loop and reports the median of the round averages.

### Memory and parallel throughput

- The [memory check](bench/resources/memory.php) records `compare.json` → `memory`. Four fresh processes each retain 65,536 items, using a PHP array of `Id` objects or strings and a Go slice of `xid.ID` values or strings. The increase in `memory_get_usage(false)` or Go `HeapAlloc` after garbage collection includes the array or slice storage. The report gives retained heap bytes and bytes per item. Process RSS is measured separately in the native stress test.
- `memory.batch_peak` compares the extra PHP heap needed to convert 65,536 records in one call and in chunks of 256. Input and validation data are prepared first. Chunk measurements include slicing the input and releasing each output before the next call.
- The [ZTS benchmark](bench/resources/parallel.php) compares 1, 2 and 4 Swoole threads with as many Go goroutines and sets `GOMAXPROCS` accordingly. After warmup, six rounds cover all orders of the default, container and Go processes. Both PHP modes share each round’s Go measurement. Each worker generates 200,000 IDs. Throughput uses the median time from the earliest start to the latest finish.
- [FPM and Swoole HTTP](tests/bench.inc) alternate which mode receives the first request in a pair. They record server generation time separately from client p50/p95 round trips for requests generating one or 1,000 text IDs. The `paired_bench` field reports the change from default to container mode.

## Local tests and benchmarks

Run [`tests/local.sh`](tests/local.sh) from the repository root with Bash, Go 1.22+ and Python 3. Each mode runs PHPT, Go interoperability checks and CLI benchmarks. With no arguments it selects Debian and PHP 8.4.

### Native PHP on Linux or macOS

Put matching versions of `php`, `phpize` and `php-config` first on `PATH`. Install the build tools listed above and PDO SQLite. The version argument checks the selected toolchain. To test another PHP version, change `PATH` first. Native mode builds and loads the extension in a temporary directory, leaves system extensions and configuration untouched, and tests CLI only.

```bash
tests/local.sh native 8.4
```

### Debian and Alpine in Docker

On a Linux host with Docker, list one or more PHP versions to test in sequence. Both modes also run the FPM FastCGI checks and benchmark. Debian also runs the [multi-container check](tests/containers/run.sh) on each selected version. To run that check on its own, use `tests/containers/run.sh 8.4`.

```bash
tests/local.sh debian 8.2 8.3 8.4 8.5 8.6
XID_REPORT_DIR=reports/check tests/local.sh alpine 8.2 8.3 8.4 8.5 8.6
```

### Reports and comparison versions

Reports go to `reports/local/<mode>-<version>/` by default. `XID_REPORT_DIR` changes the parent directory. For example, the Alpine command above writes the PHP 8.4 comparison to `reports/check/alpine-8.4/compare.json`.

The script extracts the comparison builds from local Git history into temporary directories. If a revision is missing, it skips that version and adjusts the round count. A source archive without Git history still compares the current build with Go. To supply your own source directories, set `XID_BASELINE_DIR` for 0.4.2 and `XID_REFERENCE_DIR` for 0.4.1.

For a quick Docker check, run the CLI comparison with two measured rounds and 4,096 retained items per process. The second command runs the full parallel comparison separately.

```bash
bench/compare/run.sh 8.4 --smoke > compare.json
tests/swoole/run.sh 8.5 6.3.3 zts --paired > swoole-paired.json
python3 bench/resources/summary.py swoole-paired.json
```

### Coverage and static analysis

On Linux with GCC, Docker and Composer, run these additional checks from the repository root.

```bash
tests/native/run.sh reports/core
tests/coverage/run.sh reports/extension
tests/sanitizers/run.sh
tests/swoole/initialize.sh 8.5 6.3.3
composer install
tests/static/run.sh
```

## License

[MIT](LICENSE), retaining the original rs/xid copyright notice.
