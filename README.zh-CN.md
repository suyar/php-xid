# ext-xid

[English](README.md) · **简体中文**

[![XID CI](https://github.com/suyar/php_xid/actions/workflows/ci.yml/badge.svg)](https://github.com/suyar/php_xid/actions/workflows/ci.yml)

面向 Linux、macOS 和 Windows 上 64 位 PHP 8.2–8.6 的原生 C 扩展。生成和解析的 ID 兼容 [rs/xid v1.6.0](https://github.com/rs/xid/tree/v1.6.0) 的 12 字节二进制格式和 20 字符文本格式。同一进程的请求和线程共享一个原子计数器，运行时无需 APCu、Go 或 Swoole。

```php
<?php
declare(strict_types=1);

use Xid\Id;

$text = Id::generateString();           // 只需要文本时，直接生成字符串
$id = Id::fromString($text);
echo $id->toDateTime()->format(DATE_ATOM), PHP_EOL; // UTC
echo $id->timestamp(), PHP_EOL;         // Unix 秒
echo bin2hex($id->machine()), PHP_EOL;  // 3 字节机器标识
$copy = Id::fromBytes($id->bytes());
var_dump($copy->compare($id) === 0);    // true
```

## 安装

扩展必须匹配 PHP 模块 ABI、系统架构与线程模式（NTS 或 ZTS）。在 Linux 或 macOS 上从源码构建时，需要与目标 PHP 配套的开发头文件、`phpize`、`php-config`、支持 C11 原子操作的编译器、Autoconf 和 Make。

### Windows x64

1. 用 `php -i` 查看 **Thread Safety**，enabled 选择 TS，disabled 选择 NTS。
2. 在 [GitHub Actions](https://github.com/suyar/php_xid/actions/workflows/ci.yml) 的成功运行中下载匹配的 `php-8.x-windows-x64-ts` 或 `php-8.x-windows-x64-nts` 附件。仅使用来源可信且与 PHP 版本和 ABI 匹配的构建。
3. 将 `php_xid.dll` 复制到 `extension_dir`，在目标 `php.ini` 中写入 `extension=php_xid.dll`，重启服务，执行 `php --ri xid` 验证。

源码构建入口见 [config.w32](config.w32)。

### PIE（Linux）

安装 [PHP Installer for Extensions](https://github.com/php/pie) 后，在解压的源码根目录或仓库根目录执行[本地安装](https://github.com/php/pie/blob/1.6.4/docs/extension-maintainers.md#checking-the-extension-will-work)。

```bash
pie install
php --ri xid
php -r 'echo Xid\Id::generateString(), PHP_EOL;'
```

若使用 PHAR 文件，可将 `pie` 换为 `php /path/to/pie.phar`。扩展版本为 **0.2.1**，包名为 `suyar/php-xid`，尚未在 Packagist 公开发布。要在独立环境中验证按包名安装，可使用本地路径仓库，将路径指向包含 `composer.json` 的源码目录。

```bash
pie repository:add path /absolute/path/to/php_xid
pie install 'suyar/php-xid:*@dev'
```

### 手动构建（Linux、macOS）

```bash
phpize
./configure --enable-xid
make -j2
NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS="-q tests/cli"
make install
```

手动安装后在对应 PHP 配置中添加一次 `extension=xid.so`。若使用 PIE，先用 `php --ri xid` 检查自动启用结果。CLI、FPM 与 Swoole 可能使用不同的 PHP 配置，确认服务进程也能加载扩展，再重启 FPM 或 Swoole 主进程。应用可在 Composer 依赖中声明 `"ext-xid": "^0.2"`。

## API

`Xid\Id` 是不可变的 final 类，实现 `Stringable` 和 `JsonSerializable`。使用下列静态方法创建或恢复 ID。

| 静态方法 | 行为 |
| --- | --- |
| `Id::generate(?int $unixSeconds = null): Id` | 生成对象。默认使用当前 Unix 秒，指定值取低 32 位 |
| `Id::generateString(?int $unixSeconds = null): string` | 直接生成 20 字符文本，与对象路径共用计数器 |
| `Id::fromString(string $text): Id` | 接受 20 个小写 Base32hex 字符，字符集为 `0-9a-v`，末位必须是 `0` 或 `g` |
| `Id::fromJson(string $json): Id` | 接受 JSON 字符串或 `null`，无效 JSON 抛出 `JsonException`，值类型或 ID 非法抛出 `ValueError` |
| `Id::fromBytes(string $bytes): Id` | 接受恰好 12 字节，可包含任意二进制数据 |
| `Id::nil(): Id`、`Id::fromNullableString(?string $text): Id` | 创建零值，或将数据库中的 `null` 还原成零值 |

非法编码和错误长度抛出 `ValueError`。建议开启 `strict_types` 以避免标量类型的隐式转换。

| 实例方法 | 行为 |
| --- | --- |
| `(string) $id`、`$id->bytes()` | 分别得到 20 字符文本和 12 字节原始值。零值文本为 20 个 `0` |
| `$id->timestamp()`、`$id->machine()`、`$id->pid()`、`$id->counter()` | 依次对应大端 Unix 秒、3 字节机器标识、16 位有效 PID、24 位计数。除机器标识以外均返回非负整数 |
| `$id->toDateTime(): DateTimeImmutable` | 返回 UTC 时间对象，精度到秒 |
| `$id->isNil()`、`$id->isZero()` | 判断是否全为零 |
| `$id->toNullableString()`、`$id->jsonSerialize()` | 非零值返回文本，零值返回 `null`。可直接用于 SQL 可空文本和 `json_encode()` |
| `$id->compare(Id $other): int` | 按原始字节排序，返回 −1、0 或 1 |

两个 ID 对象支持 `==` 和 `<=>` 按值比较，`===` 检查对象身份。比较两个文本时用 `===` 或 `strcmp()`，避免 `0e…` 数字字符串的宽松比较。支持 `clone`，禁止动态属性和 PHP 原生序列化。持久化时保存二进制或文本。

## 生成器与唯一性

- **机器标识**在首次生成时初始化。Linux 依次尝试 `/etc/machine-id`、`/sys/class/dmi/id/product_uuid` 和主机名，保留文件尾部换行。Windows 使用 64 位注册表中的 MachineGuid，macOS 使用小写 IOPlatformUUID，与 Go 一致，取值失败则回退到主机名。扩展取 SHA-256 摘要的前 3 字节，所有来源都不可用时改用随机字节。
- **有效 PID** 的计算取决于 `/proc/self/cpuset`。文件可读且原始长度超过 1 字节时，将其 IEEE CRC32 与 OS PID 异或，再取低 16 位。否则直接取 PID 的低 16 位。
- **进程状态**在进程内共享。Linux 和 macOS 上每次生成都会检查完整 OS PID，Windows 则在初始化时读取。Linux 使用 `MADV_WIPEONFORK` 在子进程中清零 PID 缓存，缓存不可用时每次调用 `getpid()`。fork 后子进程在首次生成时重建状态。FPM 同一 worker 的请求共享计数，Swoole 同一进程的协程与 ZTS 线程也共享。进程退出后状态丢失。
- **计数器**随机起步，每次先加一再写入低 24 位，跨秒不清零。相同机器标识、有效 PID 和秒值最多有 **16,777,216** 个不同计数值。时钟回拨、进程重启和不同容器的标识相同都可能导致碰撞。需要强唯一约束的存储应使用唯一索引。ID 按秒大致有序，不保证全局严格递增，也不应用作访问令牌。

## GitHub Actions

[工作流](.github/workflows/ci.yml)在 push、pull request 和手动触发时执行。以下为配置范围，每次提交的实际结果及下载附件见 [Actions](https://github.com/suyar/php_xid/actions/workflows/ci.yml)。精确 PHP 补丁版本和构建类型随报告记录。

| 环境 | PHP | 检查项 |
| --- | --- | --- |
| Debian x86-64、ARM64 | 8.2–8.6 | CLI、PHPT、Go 互操作与基准、PHP 内存压力、FPM、PIE |
| Alpine x86-64 | 8.2–8.6 | CLI、FPM |
| Ubuntu 24.04 x86-64 | 8.2–8.6 | 原生 CLI、FPM |
| macOS ARM64 | 8.2–8.6 | 原生编译、PHPT、Go 互操作与基准 |
| Windows x64 NTS、TS | 8.2–8.6 | DLL 构建与加载、PHPT、Go 互操作与基准 |
| [Swoole 6.1.15](https://github.com/swoole/swoole-src/blob/v6.1.15/composer.json#L6-L8) | 8.2–8.4 | HTTP 协程、worker 重载、基准，8.4 增测线程 |
| [Swoole 6.2.8](https://github.com/swoole/swoole-src/blob/v6.2.8/composer.json#L6-L8) 和 [6.3.3](https://github.com/swoole/swoole-src/blob/v6.3.3/composer.json#L6-L8) | 8.2–8.5 | HTTP 协程、worker 重载、基准，8.5 增测线程 |

[Swoole 矩阵脚本](tests/swoole/matrix.py)读取上游各标签的 `composer.json`，取 `require.php` 与项目目标版本的交集，再为每个系列选择最高兼容版本测试 4 个并发线程。Linux FPM 通过 FastCGI 检查单 worker 跨 1,000 次请求的连续性、双 worker 并发与进程回收。PIE 分别验证源码目录和本地路径仓库安装，并用新 PHP 进程检查自动加载。

### 正确性与覆盖率

- PHPT 覆盖不可变对象、异常、比较、JSON、日期边界、PDO SQLite、签名与类型转换。每版对照 4,096 组 Go 样例和 5,120 个逐字节变异，反向将 4,096 个 ID 交给 Go 校验。
- 原生测试使用 ASan、UBSan、真实 fork 和 8 个线程，检查计数器回绕与初始化竞争。CI 对默认实现和标量实现各运行 100 万轮确定性随机输入与变异测试，另跑 1 亿次生成和编解码，记录峰值 RSS。Debian 上每组 PHP 测试额外生成 2,000 万个 ID，检查计数和存活内存增长。
- GCC gcov 分开统计原生核心与 PHP 8.4 扩展。核心要求行与分支均为 100%。扩展层包含 Zend 宏，要求行覆盖至少 95%、实际执行过的分支至少 80%、分支触达至少 90%。独立夹具模拟读错误、随机源失败、并发初始化和 PID 缓存不可用。
- [IDE 声明](stubs/xid.stub.php)仅供索引，应用运行时不要加载。CI 通过反射比对原生签名，并以 PHPStan level 9 检查调用方式。

### 性能

[CI 基准](bench/compare/main.php)将 **ext-xid 0.2.1** 与 **ext-xid 0.2.0**（提交 `4419415`）和 **Go rs/xid v1.6.0** 两个基线放在同一轮次中对照，测量生成 ID、直接生成文本、编码和解析的耗时。每种实现的每项操作预热 1 万次，随后轮换全部 6 种执行顺序，测量 12 轮，每轮每项操作 20 万次，取中位数。

Linux 和 Windows 绑定单核，macOS 使用单线程。通信和校验不计时。汇总、逐轮数据和 FPM / Swoole 往返延迟见 Actions 摘要及各任务的 JSON 附件。共享 runner 的耗时仅用于比较趋势。

### 本地基础检查

在 Linux 下进入源码根目录，用 Bash、GCC、Python 3、Composer 和 Docker 执行。完整矩阵、压力测试和正式基准由 CI 负责。

```bash
tests/native/run.sh reports/core
tests/coverage/run.sh reports/extension
composer install
tests/static/run.sh
```

## 许可

[MIT](LICENSE)，保留 rs/xid 的原始版权声明。
