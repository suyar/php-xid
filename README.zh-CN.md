# ext-xid

[English](README.md) · **简体中文**

[![XID CI](https://github.com/suyar/php-xid/actions/workflows/ci.yml/badge.svg)](https://github.com/suyar/php-xid/actions/workflows/ci.yml)

面向 Linux、macOS 和 Windows 上 64 位 PHP 8.2–8.6 的原生 C 扩展。生成和解析的 ID 兼容 [rs/xid v1.6.0](https://github.com/rs/xid/tree/v1.6.0) 的 12 字节二进制格式和 20 字符文本格式。同一进程的请求和线程共享一个原子计数器，运行时无需 APCu、Go 或 Swoole。

使用 VS Code、PhpStorm 或 PHPStan 时，安装[配套的 IDE 声明包](#ide-和静态分析)，即可在开发机未加载扩展时获得补全或类型检查。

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

### 使用 PIE 安装

[Packagist](https://packagist.org/packages/suyar/php-xid) 同步 v0.4.3 标签后，可以用 [PHP Installer for Extensions](https://github.com/php/pie) 安装指定版本。PIE 在 Linux 和 macOS 上从源码编译，在 Windows x64 上按 PHP 版本、线程模式和编译器选择预编译的 ZIP 包。

```sh
pie install suyar/php-xid:0.4.3
php --ri xid
```

若使用 PHAR 文件，可将 `pie` 换为 `php /path/to/pie.phar`。确认输出的扩展版本为 `0.4.3`。如果使用 FPM 或 Swoole，还要检查服务的 PHP 配置并重启主进程。

部署注意事项见[发布说明](docs/releases/v0.4.3.zh-CN.md)。手动安装时，从 [v0.4.3 发布页](https://github.com/suyar/php-xid/releases/tag/v0.4.3) 下载所需文件，并将每个压缩包的 SHA-256 摘要与 `SHA256SUMS` 中的对应项核对。

### 手动安装（Windows x64）

1. 用 `php -i` 查看 PHP 版本和 **Thread Safety**，enabled 选择 TS，disabled 选择 NTS。
2. 解压 `php-xid-0.4.3-windows-x64.zip`，选择对应的目录。例如，PHP 8.4 NTS 对应 `php-8.4-windows-x64-nts`。
3. 将 `php_xid.dll` 复制到 `extension_dir`，在目标 `php.ini` 中写入 `extension=php_xid.dll`，重启服务，执行 `php --ri xid` 验证。

源码构建入口见 [config.w32](config.w32)。

### 使用 PIE 从本地源码安装（Linux）

在解压 `php-xid-0.4.3.tar.gz` 后的源码根目录或仓库根目录执行[本地安装](https://github.com/php/pie/blob/1.6.4/docs/extension-maintainers.md#checking-the-extension-will-work)，无需等待 Packagist 索引同步。

```bash
pie install
php --ri xid
php -r 'echo Xid\Id::generateString(), PHP_EOL;'
```

要在独立环境中验证按包名安装，可使用本地路径仓库，将路径指向包含 `composer.json` 的源码目录。

```bash
pie repository:add path /absolute/path/to/php_xid
pie install 'suyar/php-xid:*@dev'
```

### 手动构建（Linux、macOS）

在源码根目录执行。运行全部 PHPT 还需安装 PDO SQLite。

```bash
phpize
./configure --enable-xid
make -j2
TEST_PHP_EXECUTABLE="$(command -v php)" REPORT_EXIT_STATUS=1 \
    php -n run-tests.php -n -q --offline --show-diff -d extension="$PWD/modules/xid.so" tests/cli
make install
```

手动安装后在对应 PHP 配置中添加一次 `extension=xid.so`。若使用 PIE，先用 `php --ri xid` 检查自动启用结果。CLI、FPM 与 Swoole 可能使用不同的 PHP 配置，确认服务进程也能加载扩展，再重启 FPM 或 Swoole 主进程。应用可在 Composer 依赖中声明 `"ext-xid": "^0.4"`。

## IDE 和静态分析

在应用根目录安装 [`suyar/php-xid-stubs`](https://packagist.org/packages/suyar/php-xid-stubs) 作为开发依赖。

```sh
composer require --dev suyar/php-xid-stubs
```

需要指定版本时，在运行环境执行 `php --ri xid` 查看扩展版本，再将 `composer require --dev suyar/php-xid-stubs:X.Y.Z` 中的 `X.Y.Z` 替换为该版本。

| 工具 | 配置 |
| --- | --- |
| VS Code | 安装 [PHP Intelephense](https://marketplace.visualstudio.com/items?itemName=bmewburn.vscode-intelephense-client)，打开应用的 `composer.json` 所在目录。 |
| PhpStorm | 打开 Composer 项目并等待索引完成。若未识别 `Xid\Id`，请检查 **Settings → PHP → Composer → Add packages as libraries**。 |
| PHPStan | 启用 `phpstan/extension-installer`，或在 `phpstan.neon` 的 `includes` 中加入 `vendor/suyar/php-xid-stubs/extension.neon`。 |

输入 `Xid\Id::` 可查看工厂方法。遍历 `bytesToIds()` 的返回值时，编辑器会将每个元素识别为 `Xid\Id`，并在输入 `->` 后提示实例方法。详见[参数提示、定义跳转和单文件配置](stubs/README.zh-CN.md)。

声明包不注册运行时自动加载。运行应用仍需[安装原生扩展](#安装)，生产部署可用 `composer install --no-dev` 省略声明包。

## API

`Xid\Id` 是不可变的 final 类，实现 `Stringable` 和 `JsonSerializable`。使用下列静态方法生成、还原 ID 或转换格式。

| 静态方法 | 行为 |
| --- | --- |
| `Id::generate(?int $unixSeconds = null): Id` | 生成对象。默认使用当前 Unix 秒，指定值取低 32 位 |
| `Id::generateString(?int $unixSeconds = null): string` | 直接生成 20 字符文本，与对象路径共用计数器 |
| `Id::fromString(string $text): Id` | 接受 20 个小写 Base32hex 字符，字符集为 `0-9a-v`，末位必须是 `0` 或 `g` |
| `Id::fromJson(string $json): Id` | 接受 JSON 字符串或 `null`，无效 JSON 抛出 `JsonException`，值类型或 ID 非法抛出 `ValueError` |
| `Id::fromBytes(string $bytes): Id` | 接受恰好 12 字节，可包含任意二进制数据 |
| `Id::bytesToString(string $bytes): string` | 将恰好 12 个原始字节编码为 20 个小写 Base32hex 字符 |
| `Id::stringToBytes(string $text): string` | 按 `fromString()` 的规则校验文本，返回 12 字节二进制字符串，保留其中的 NUL 字节 |
| `Id::bytesToStrings(string $bytes): array` | 每 12 字节编码为一个规范文本 ID，返回列表。输入长度须为 12 的整数倍 |
| `Id::bytesToIds(string $bytes): array` | 将连续的 12 字节记录解析为独立的 `Id` 对象列表。输入长度须为 12 的整数倍 |
| `Id::stringsToBytes(array $texts): string` | 将规范文本 ID 列表解码为连续的 12 字节记录，中间不加分隔符 |
| `Id::nil(): Id`、`Id::fromNullableString(?string $text): Id` | 创建零值，或将数据库中的 `null` 还原成零值 |

若只需要转换格式，可直接调用 `bytesToString()` 和 `stringToBytes()`。两者沿用工厂方法的校验规则，省去中间的 `Id` 对象。非法编码和错误长度抛出 `ValueError`。建议开启 `strict_types` 以避免标量类型的隐式转换。

| 实例方法 | 行为 |
| --- | --- |
| `(string) $id`、`$id->bytes()` | 分别得到 20 字符文本和 12 字节原始值。零值文本为 20 个 `0` |
| `$id->timestamp()`、`$id->machine()`、`$id->pid()`、`$id->counter()` | 依次对应大端 Unix 秒、3 字节机器标识、16 位有效 PID、24 位计数。除机器标识以外均返回非负整数 |
| `$id->toDateTime(): DateTimeImmutable` | 返回 UTC 时间对象，精度到秒 |
| `$id->isNil()`、`$id->isZero()` | 判断是否全为零 |
| `$id->toNullableString()`、`$id->jsonSerialize()` | 非零值返回文本，零值返回 `null`。可直接用于 SQL 可空文本和 `json_encode()` |
| `$id->compare(Id $other): int` | 按原始字节排序，返回 −1、0 或 1 |

两个 ID 对象使用 `==` 和 `<=>` 按值比较，`===` 检查对象身份。对象与字符串比较时，扩展会将 ID 的规范文本和字符串逐字节比较，左右顺序均可。比较**两个字符串**时请使用 `===` 或 `strcmp()`，因为 PHP 可能将不同的 `0e…` 字符串都当作数字零。支持 `clone`，禁止动态属性和 PHP 原生序列化。持久化时保存二进制或文本。

PHP 8.2 和 8.3 的 `toDateTime()` 会调用日期解析器，清空之前的日期诊断信息。解析外部输入后，请立即读取 `DateTimeImmutable::getLastErrors()`。PHP 8.4 及以上会保留诊断信息。所有支持版本的 `timestamp()` 均无此副作用。

### 批量转换

三种方法都保留顺序和重复项。空二进制输入返回空列表，`stringsToBytes()` 接收空列表时返回空字符串。请根据 PHP 数组和内存限制选择每批记录数。

```php
use Xid\Id;

$texts = ['9m4e2mr0ui3e8a215n4g', '00000000000000000000'];
$packed = Id::stringsToBytes($texts);
var_dump(strlen($packed));                        // int(24)
var_dump(Id::bytesToStrings($packed) === $texts); // bool(true)
$ids = Id::bytesToIds($packed);                  // 从 0.4.2 起提供
var_dump($ids[1]->isNil());                       // bool(true)
```

`stringsToBytes()` 要求数组的键是从 0 开始的连续整数。非列表数组或非法文本会触发 `ValueError`。即使在弱类型模式下，非字符串元素也会触发 `TypeError`。元素错误会标出从 0 开始的索引，调用失败时不会返回部分结果。

单条记录使用 `fromBytes()`。多条记录可用 `bytesToIds()` 一次创建对象列表，省去在 PHP 中逐个调用 `substr()`。相同内容的记录也会生成各自独立的对象。长度非法时抛出 `ValueError`。如果只需要文本，`bytesToStrings()` 可以省去中间对象。

处理大块二进制输入时，可每次转换 256 条并立即消费，避免同时保留所有结果数组。反向转换可用 `array_slice($texts, $offset, 256)` 分段读取。

```php
for ($offset = 0, $size = strlen($packed); $offset < $size; $offset += 12 * 256) {
    foreach (Id::bytesToStrings(substr($packed, $offset, 12 * 256)) as $text) {
        echo $text, PHP_EOL;
    }
}
```

### 与 Go 互操作

二进制和规范文本格式与 [rs/xid v1.6.0](https://github.com/rs/xid/blob/v1.6.0/id.go) 一致。`toDateTime()` 使用 UTC，Go 的 `Time()` 使用本地时区，建议用 Unix 秒交换时间。JSON 交换时请使用双引号包裹的规范文本或 `null`。PHP 会先处理 JSON 转义再验证 ID，[Go v1.6.0](https://github.com/rs/xid/blob/v1.6.0/id.go#L245-L257) 直接读取引号之间的字节。SQL 可空文本列用 `toNullableString()` 和 `fromNullableString()` 读写，二进制列用 `bytes()` 和 `fromBytes()`。

## 生成器与唯一性

两种生成方法默认读取系统时钟的 Unix 整秒值。接近秒边界时，PHP 的 `time()` 可能已进入下一秒。若 ID 时间戳必须与应用记录的时间一致，可先读取一次 `$seconds = time()`，再显式传给 `Id::generate($seconds)` 或 `Id::generateString($seconds)`。

- **自动获取机器标识**时，Linux 依次尝试 `/etc/machine-id`、`/sys/class/dmi/id/product_uuid` 和主机名，保留文件尾部换行。Windows 使用 64 位注册表中的 MachineGuid，macOS 使用小写 IOPlatformUUID，取值失败则回退到主机名。扩展取 SHA-256 摘要的前 3 字节，所有来源都不可用时改用随机字节。
- **有效 PID** 在 Linux 上会参考 `/proc/self/cpuset`。仅当该文件可读且原始长度超过 1 字节时，将其 IEEE CRC32 与 OS PID 异或，再取低 16 位。否则直接取 PID 的低 16 位。
- **进程状态**在进程内共享。Linux 和 macOS 上每次生成都会检查完整 OS PID，Windows 则在初始化时读取。Linux 使用 `MADV_WIPEONFORK` 在子进程中清零 PID 缓存，缓存不可用时每次调用 `getpid()`。fork 后子进程在首次生成时重建状态。FPM 同一 worker 的请求共享计数，Swoole 同一进程的协程与 ZTS 线程也共享。进程退出后状态丢失。
- **计数器**随机起步，每次先加一再写入低 24 位，跨秒不清零。相同机器标识、有效 PID 和秒值最多有 **16,777,216** 个不同计数值。时钟回拨、进程重启和不同容器的标识相同都可能导致碰撞。需要强唯一约束的存储应使用唯一索引。ID 按秒大致有序，不保证全局严格递增，也不应用作访问令牌。

计数器回绕时不会等待或抛出异常。固定时间戳下，同一生成器连续生成的第 1 个和第 16,777,217 个 ID 相同。进入下一秒后，即使计数值相同，时间戳字段也不同。

macOS 上扩展直接使用 IOKit，[Go v1.6.0](https://github.com/rs/xid/blob/v1.6.0/hostid_darwin.go) 则通过 `PATH` 查找 `ioreg`。若服务账号的 `PATH` 受限，Go 可能回退到主机名，而 PHP 仍可读取 UUID。部署时请分别检查两端的机器标识。

### 指定机器标识

若多个容器的机器标识和 PID 范围相同，可在各容器的进程环境中配置不同的 `XID_MACHINE_ID`。扩展遵循[上游的环境变量规则](https://github.com/rs/xid/blob/34d39051ca0d70f40a8cd8c5491ef835e624b71d/id.go#L148-L165)。Go v1.6.0 本身使用自动检测。

```bash
XID_MACHINE_ID=66051 php -r 'echo bin2hex(Xid\Id::generate()->machine()), PHP_EOL;'
# 010203
```

- 未设置或设置为空字符串时使用自动检测。十进制整数 `0` 至 `16777215` 直接按大端写入 3 字节。允许前导零、正号和负零。空白字符、十六进制前缀及超出范围的数值均无效。
- 首次生成时读取配置。非法值会触发 `ValueError`，修正后可以重试。解析已有 ID 不受影响。初始化成功后配置在进程内固定，重启进程或 fork 出的子进程会重新读取。
- PHP-FPM 可在进程池配置中设置 `env[XID_MACHINE_ID] = 66051` 并重启 worker。FastCGI 参数和 HTTP 请求头无法覆盖该值。建议在处理请求前完成配置，避免首个生成 ID 的请求通过 `putenv()` 影响整个 worker。

### Docker 部署与碰撞风险

**两个环境变量都不设置时，机器标识的获取方式与 Go rs/xid v1.6.0 一致。** 多个副本共享机器标识文件或宿主机 UUID 时，建议设置 `XID_CONTAINER_MODE=1` 并确保各副本的系统主机名不同。如果可以统一分配编号，优先给写入同一数据集的所有副本分配不同的 `XID_MACHINE_ID`，跨宿主机也要统一分配。不同的显式编号可以确定地隔离这些副本。

| 进程环境 | 机器标识 |
| --- | --- |
| `XID_MACHINE_ID` 非空 | 优先使用指定的 24 位编号，忽略容器开关 |
| 两项均未设置，或 `XID_CONTAINER_MODE` 为空或 `0` | 使用默认自动检测 |
| 未指定编号且设置 `XID_CONTAINER_MODE=1` | 按顺序拼接 `"xid:container:v1\0"`、自动检测来源的 32 字节原始 SHA-256 摘要和系统主机名，再取 SHA-256 的前 3 字节 |

容器模式每次尝试初始化时只有一个线程读取系统主机名，成功后进程内所有线程共享结果。扩展不读取 `HOSTNAME` 环境变量或 HTTP 请求头。如果自动检测也回退到主机名，计算中的两处都使用该主机名。主机名为空或无法读取时，生成方法抛出 `Error`。开关只接受空字符串、`0` 或 `1`，其他值抛出 `ValueError`，修正后可重试。PID、计数器、二进制和文本格式、解析规则保持不变。Go 可以读取这些 ID，其默认生成器不做这一步主机名混合。

Windows 上，容器模式成功读取 MachineGuid 后，若系统[完整 DNS 名称](https://learn.microsoft.com/en-us/windows/win32/api/sysinfoapi/nf-sysinfoapi-getcomputernameexw)为仅含 ASCII 字母、数字和连字符的短名，扩展会直接使用该名称并保留大小写。带域后缀、设置了 `CLUSTER_NETWORK_NAME`、包含其他字符或读取失败时，仍走原有 [Winsock 查询](https://learn.microsoft.com/en-us/windows/win32/api/winsock2/nf-winsock2-gethostname)。自定义 Winsock 提供程序可能返回不同名称。这类环境滚动更新前应对照新旧版本的 `$id->machine()`，或显式设置 `XID_MACHINE_ID`。默认模式的检测规则保持不变。

使用已安装扩展的镜像时，可在 Docker Compose 中为服务启用容器模式。每个副本应有不同的系统主机名，避免给整个服务配置同一个固定的 `hostname`。

```yaml
services:
  php:
    image: my-php-with-xid
    environment:
      XID_CONTAINER_MODE: "1"
```

如果 FPM 清理了进程环境，可在进程池中设置 `env[XID_CONTAINER_MODE] = 1`，或用 `env[XID_MACHINE_ID] = $XID_MACHINE_ID` 传入每个副本独立的编号。修改后重启 FPM 或 Swoole 主进程。建议在每个副本的实际 worker 中检查以下字段，滚动部署时也要检查新旧副本。独立 CLI 进程的环境和文件读取权限可能不同。

```php
$id = Xid\Id::generate();
printf("machine=%s pid=%04x\n", bin2hex($id->machine()), $id->pid());
```

只有 **Unix 秒、3 字节机器标识、有效 PID、计数值** 四项全部相同，两个 ID 才会重复。机器标识与有效 PID 都相同的进程使用同一个计数范围，各进程的随机起点可能接近，因此低流量也可能发生碰撞。

| 风险场景 | 解决办法 |
| --- | --- |
| 共享或复制了 `/etc/machine-id`、读取到同一宿主机 UUID，或回退到相同的主机名。多个容器的 PID 可能都是 1，cpuset 也可能相同 | 使用不同的主机名并开启容器模式，或显式分配不同编号。检查上述实际字段 |
| 自动来源与主机名都相同、多个副本复用同一显式编号，或不同输入产生相同的 24 位哈希结果 | 统一分配独立的显式编号，覆盖滚动发布期间同时存活的新旧副本。不要在公共镜像中写死同一编号 |
| 重启后很快复用 PID，或不同 PID 的低 16 位与掩码都相同 | 避免在同一秒内复用相同的机器标识和有效 PID 组合。给重叠运行的进程分配独立标识 |
| 计数器回绕、时钟回拨，或反复传入过去的时间戳 | 保持时钟同步，避免重复使用固定秒值。在耗尽 24 位计数空间前，将流量分散到不同标识的实例 |

如果业务要求严格唯一，请在写入端设置唯一约束。遇到 ID 重复时，重新生成 ID 并有限次重试写入。连续冲突时应排查配置。容器模式能降低风险，无法保证任意主机名都映射到不同的 24 位值。

## GitHub Actions

[工作流](.github/workflows/ci.yml)在 push、pull request 和手动触发时执行。以下为配置范围，每次提交的实际结果及下载附件见 [Actions](https://github.com/suyar/php-xid/actions/workflows/ci.yml)。精确 PHP 补丁版本和构建类型随报告记录。

`xid-results` 附件提供[自动校验](tests/report.py)后的中英文报告、`benchmarks.csv`、各 PHP 小版本的 CSV、Windows x64 DLL 压缩包和 SHA-256 校验值。解压后可执行 `sha256sum -c SHA256SUMS` 验证。各任务还保留自己的原始测量数据。

CI 将源码、Windows PIE 安装包和基准报告打包为 `xid-release`，并在 Linux 和 Windows 上[验证安装](.github/workflows/pie.yml)。推送 `v0.4.3` 这样的正式版本标签后，[发布工作流](.github/workflows/release.yml)会检查同一提交在 `main` 分支的推送测试是否通过，发布已验证的文件，核对摘要，再同步 Packagist，逐个验证 PHP 8.2–8.6 的公网安装。若流程中断，可在该标签上重跑失败的任务。

每次发布正式版 `vX.Y.Z` 时，GitHub Actions 会将该标签下的 [`stubs/`](stubs/) 同步到 [`suyar/php-xid-stubs`](https://github.com/suyar/php-xid-stubs)，并在 [GitHub Releases](https://github.com/suyar/php-xid-stubs/releases) 和 [Packagist](https://packagist.org/packages/suyar/php-xid-stubs) 自动发布同版本的声明包。

在主仓库的 `stubs/` 中维护声明。主仓库的 `STUBS_DEPLOY_KEY` Secret 对应声明仓库的一把可写部署密钥。声明仓库的默认分支由该工作流同步。主仓库以原子操作推送声明分支和标签，若已有标签指向不同提交，发布会停止。在主仓库的 `main` 分支手动运行[声明同步工作流](.github/workflows/stubs.yml)只会演练推送并检查现有版本。若声明仓库的 [Release 任务](https://github.com/suyar/php-xid-stubs/actions/workflows/release.yml)失败，请先重跑该任务，再重跑主仓库的失败任务。

自动发布需要在仓库 Secrets 中配置 `PACKAGIST_USERNAME` 和 `PACKAGIST_TOKEN`。首次注册需要主 API 令牌，之后建议更换为仅用于更新的安全令牌。

| 环境 | PHP | 检查项 |
| --- | --- | --- |
| Debian x86-64、ARM64 | 8.2–8.6 | Docker 中的 CLI 和 FPM、PHPT、Go 互操作与基准、PHP 内存压力、PIE、[多容器唯一性](tests/containers/run.sh) |
| [Alpine x86-64](tests/platform/alpine.sh) | 8.2–8.6 | 同一 musl 容器中的 CLI 和 FPM、PHPT、Go 互操作与基准、PHP 内存压力 |
| Ubuntu 24.04 x86-64 | 8.2–8.6 | 原生 [CLI](tests/platform/run.sh) 和 [FPM](tests/fpm/ubuntu.sh)、PHPT、Go 互操作与基准 |
| macOS ARM64 | 8.2–8.6 | 原生编译、PHPT、Go 互操作与基准 |
| Windows x64 NTS、TS | 8.2–8.6 | DLL 构建与加载、PHPT、Go 互操作与基准 |
| [Swoole 6.1.15](https://github.com/swoole/swoole-src/blob/v6.1.15/composer.json#L6-L8) | 8.2–8.4 | HTTP 协程、worker 重载、基准，8.4 增测线程 |
| [Swoole 6.2.8](https://github.com/swoole/swoole-src/blob/v6.2.8/composer.json#L6-L8) 和 [6.3.3](https://github.com/swoole/swoole-src/blob/v6.3.3/composer.json#L6-L8) | 8.2–8.5 | HTTP 协程、worker 重载、基准，8.5 增测线程 |

[Swoole 矩阵脚本](tests/swoole/matrix.py)读取上游各标签的 `require.php`，取其与项目目标 PHP 版本的交集，再为每个系列选择最高兼容版本测试 4 个并发线程。 每个组合分别在关闭和开启容器模式时运行，结果见 `swoole.json` 和 `swoole-container.json`。

三个 Linux 发行版共用同一套 [FPM FastCGI 测试](tests/fpm/client.php)，检查单 worker 跨 1,000 次请求的计数连续性、双 worker 并发和每处理 8 次请求回收一个 worker。测试还会为进程池指定机器标识，发送同名的 FastCGI 参数，确认请求无法覆盖进程配置。Debian 使用 [PIE 1.6.4](tests/pie/run.sh) 在两个独立容器中分别测试解压 Git 归档后安装和本地路径仓库按包名安装，每次安装后用新 PHP 进程检查自动加载。`fpm.json` 中的 `bench` 和 `container_bench` 分别记录关闭和开启容器模式的两个单 worker 进程池的基准。

PIE 1.6.4 无法识别目标解释器的 `php-64bit` 平台包，因此该检查放在 Composer 开发依赖里。C 头文件限制为 64 位构建，PIE 测试会确认整数宽度与实际加载的扩展版本。

### 正确性与覆盖率

- Debian 的每组任务启动 3 个真实容器，共享测试用的 `/etc/machine-id`，主机名各不相同，PHP 进程的 PID 均为 1。每个容器在每种模式下使用同一个固定秒值生成 600 万个 ID。测试逐条检查 ID，再按机器标识与有效 PID 计算计数区间并集，要求容器模式零重复。有效 PID 相同时，默认模式的对照组故意超过 2²⁴ 的上限，必须复现碰撞。这是压力场景，不能用来估算生产环境的碰撞率。两种模式的统计、同名主机及显式编号的验证见 `containers.json`。 `control_status` 为 `reproduced` 表示默认模式复现了重复，为 `inconclusive` 表示有效 PID 不同且本次对照未观察到重叠。
- PHPT 覆盖不可变性、异常、比较、JSON、日期边界、PDO SQLite、签名和类型转换。另用 [PHP 8.4 调试版](tests/sanitizers/run.sh)在 `USE_ZEND_ALLOC=0` 下对 PHP 和扩展同时启用 ASan、UBSan，检查弱引用、循环引用、初始化重试及批量转换出错时的资源释放。SQLite 用例在常规测试中运行。
- [ZTS 测试](tests/swoole/initialize.sh)在独立的测试构建中延迟主机名查询，验证四线程并发首次生成只查询一次，并检查首次查询失败后可以正常重试。性能测试使用常规构建。
- 各平台的 CLI 构建均运行 [PHP 互操作测试](tests/cli/interop.php)，用 [Go 参考程序](tests/reference/main.go)生成的 4,096 组样例验证单条和批量的双向编解码，并在 20 个文本位置逐一尝试全部 256 种字节值，共 5,120 例。随后 Go 校验 PHP 在固定时间戳下生成的 4,096 个 ID 的原始字节、规范文本和唯一性。 两端还各执行 2²⁴ + 2 次真实生成，检查同秒回绕和跨秒计数连续性。
- CLI 与 FPM 使用相同用户在 PHP 所在环境中[启动 Go 参考程序](tests/cli/identity.inc)。启用自动检测时，两端对比机器标识的原始字节，并分别将有效 PID 与自身 OS PID 低 16 位异或，比较所得的掩码。
- 原生测试使用 ASan、UBSan、真实 fork 和 8 个线程，检查计数器回绕与初始化竞争。CI 对默认实现和标量实现各运行 100 万轮确定性随机输入与变异测试，另跑 1 亿次生成和编解码，记录峰值 RSS。
- Debian 和 Alpine 上每组 PHP 测试在 32 MiB 内存限制下[额外生成 2,000 万个 ID](tests/cli/stress.php)，检查计数和存活内存增长。Alpine 上的所有目标 PHP 版本及 Debian 上的 PHP 8.4 还运行[嵌套 fork 测试](tests/cli/fork.php)。
- GCC gcov 分开统计原生核心、PHP 8.4 扩展和机器标识环境变量解析器。核心要求行与分支均为 100%。扩展和环境变量解析器分别要求行覆盖至少 95%、实际执行过的分支至少 80%、分支触达至少 90%，计算时包含展开的 Zend 宏。独立夹具模拟读错误、随机源失败、并发初始化和 PID 缓存不可用。
- [IDE 声明](stubs/xid.stub.php)仅供索引，应用运行时不要加载。CI 通过反射比对原生签名，并以 PHPStan level 9 检查调用方式。CI 还会在独立的 [Composer 项目](tests/ide/run.sh)中验证 Intelephense 补全与定义跳转。

### 性能

[CLI 对照基准](bench/compare/main.php)在同一台机器上运行 **ext-xid 0.4.3**、**0.4.2**（`2c6582f`）、**0.4.1**（`827507b`）和 [**Go rs/xid v1.6.0**](bench/compare/main.go)。`compare.json` 记录以下 12 项操作。轮换输入的解析测试与五项格式转换测试共用 256 个预先生成的 ID。

| 操作 | PHP | Go |
| --- | --- | --- |
| `generate` | `Id::generate()` | `xid.New()` |
| `generateString` | `Id::generateString()` | `xid.New().String()` |
| `encode` | 对已有 ID 执行 `(string) $id` | `id.String()` |
| `fromString` | 用 `Id::fromString()` 反复解析同一个文本 ID | `xid.FromString()` 解析相同文本 |
| `fromStringVaried` | 用 `Id::fromString()` 循环解析预先生成的 256 个不同文本 ID | `xid.FromString()` 按相同顺序解析 |
| `fromBytes` | 用 `Id::fromBytes()` 解析固定的 12 字节二进制值 | `xid.FromBytes()` 解析相同字节 |
| `fromBytesVaried` | 用 `Id::fromBytes()` 循环解析 `fromStringVaried` 对应的 256 个原始二进制值 | `xid.FromBytes()` 按相同顺序解析 |
| `bytesToString` | `Id::bytesToString()` | 调用 `xid.FromBytes()` 后执行 `String()` |
| `stringToBytes` | `Id::stringToBytes()` | 调用 `xid.FromString()` 后执行 `Bytes()` |
| `bytesToStrings` | `Id::bytesToStrings()` 编码连续的 3,072 字节 | 循环编码 256 条记录，返回 `[]string` |
| `stringsToBytes` | `Id::stringsToBytes()` 解码 256 个字符串 | 循环解码并写入同一个 3,072 字节的缓冲区 |
| `bytesToIds` | `Id::bytesToIds()` 解析连续的 3,072 字节 | 在同一输入上逐条切片并调用 `xid.FromBytes()`，写入新建的 256 项 `[]xid.ID` |

解析基准包含返回 ID 的成本。Go 返回 `[12]byte` 数组值，编译器可以直接复制。PHP 每次调用都会创建一个独立的 `Xid\Id` 对象，由 Zend 管理引用计数。循环覆盖上一次结果时还会释放旧对象。PHP/Go 耗时比包含这部分生命周期差异。

三个扩展版本均使用原生方法进行批量文本转换。0.4.3 和 0.4.2 还使用原生的 `bytesToIds()`。0.4.1 则在 PHP 中循环调用 `substr()` 和 `fromBytes()`，生成等价的对象列表。Go 使用切片连续存储 12 字节的值。各实现都在计时结束后逐条校验最后一批结果。

CI 启动 5 组工作进程，每组新建 5 个进程。0.4.3 分别在默认模式和 `XID_CONTAINER_MODE=1` 的独立进程中测量两项生成操作，其他操作只测默认模式。正反轮换顺序，每组计时 10 轮，**合计 50 轮**。首次初始化与读取主机名在计时前完成。各项单条操作每组预热 1 万次，每轮测量 20 万次。批量操作每组预热 40 批，每轮测量 782 批，每批 256 个 ID，每轮共 200,192 个 ID。

`first_call.generateString` 独立测量延迟初始化，排除解释器启动和扩展加载时间。CI 每种配置使用 20 个新进程，0.4.3 与 0.4.2 均测默认和容器模式，逐轮交换版本顺序。0.4.1 只测默认模式。各进程生成的机器标识在计时后校验。Go v1.6.0 在包加载时初始化，因此这里不直接比较 Go 的首次调用。

Actions 摘要按 **ns/ID** 展示各轮平均耗时的中位数，并列出每秒处理的 ID 数量、PHP/Go 耗时比及当前版本相对 0.4.2 和 0.4.1 的耗时变化。负值表示每个 ID 耗时减少。计时包含循环和 API 调用，排除启动、输入准备、进程通信和校验。Linux 和 Windows 绑定单核，macOS 以单线程运行测试循环，不绑定 CPU。 两项生成操作还会在 `compare.json` 中记录容器模式相对默认模式和 Go 的耗时比 `container_over_php`、`container_over_go`。

`paired` 先逐轮计算耗时变化，再取变化的中位数及中位绝对偏差（MAD，单位为百分点）。变化幅度相对 MAD 较小时，可能来自调度波动。各任务的 JSON 仍保留分别取中位数后计算的耗时比。

`cli.json` 记录[独立 PHP CLI 基准](bench/cli.php)，使用同一个固定 ID 对照直接转换和经由对象转换的耗时。

| 直接转换 | 经由 ID 对象转换 |
| --- | --- |
| `bytesToString` | `bytesToStringViaId` 执行 `(string) Id::fromBytes($raw)` |
| `stringToBytes` | `stringToBytesViaId` 执行 `Id::fromString($text)->bytes()` |

每项操作预热 1 万次，再按正反顺序交替测量 7 轮，每轮 10 万次。每条转换路径都在计时结束后校验最后一次结果，报告各轮单次平均耗时的中位数。

### 内存与并行吞吐量

- [内存测试](bench/resources/memory.php)结果保存在 `compare.json` 的 `memory` 字段。四个独立进程各保留 65,536 项数据，分别使用 PHP 对象数组、PHP 字符串数组、Go `[]xid.ID` 和 Go `[]string`。以垃圾回收后 `memory_get_usage(false)` 或 Go `HeapAlloc` 的增量计算总堆内存和每项字节数，包含数组或切片的底层存储。原生压力测试另外记录进程 RSS。
- `memory.batch_peak` 对比一次转换 65,536 条和每批 256 条时额外占用的 PHP 堆内存峰值。输入与校验数据提前准备，分块测量包含输入切片，每次转换前释放上一批输出。
- [ZTS 并行基准](bench/resources/parallel.php)对照 1、2、4 个 Swoole 线程和相同数量的 Go goroutine，`GOMAXPROCS` 设为对应并发数。预热后测量 6 轮，覆盖默认模式、容器模式和 Go 的全部执行顺序。两种 PHP 模式共用同轮 Go 样本。每个线程或 goroutine 生成 20 万个 ID，以最早开始到最晚结束的耗时中位数计算总吞吐量。
- [FPM 和 Swoole HTTP](tests/bench.inc) 在每对请求间轮换先测的模式，分别记录每请求生成 1 个和 1,000 个文本 ID 的服务端耗时与客户端往返延迟 p50/p95。`paired_bench` 记录容器模式相对默认模式的配对变化。

## 本地测试与基准

在源码根目录运行 [`tests/local.sh`](tests/local.sh)，需要 Bash、Go 1.22+ 和 Python 3。所有模式都运行 PHPT、Go 互操作测试与 CLI 基准。省略全部参数时默认测试 Debian 上的 PHP 8.4。

### Linux 或 macOS 本机 PHP

将同一版本的 `php`、`phpize`、`php-config` 放在 `PATH` 最前面，并安装上文列出的构建工具和 PDO SQLite。版本参数用于核对当前工具链。若要测试其他 PHP 版本，先调整 `PATH`。本机模式只测试 CLI，在临时目录中编译并加载扩展，不覆盖系统扩展或修改 PHP 配置。

```bash
tests/local.sh native 8.4
```

### Docker 中的 Debian 和 Alpine

在已安装 Docker 的 Linux 主机上，列出一个或多个 PHP 版本即可逐个测试。这两种模式还会运行 FPM FastCGI 检查与基准。 Debian 还会逐个版本执行[多容器检查](tests/containers/run.sh)。可直接运行 `tests/containers/run.sh 8.4` 单独验证。

```bash
tests/local.sh debian 8.2 8.3 8.4 8.5 8.6
XID_REPORT_DIR=reports/check tests/local.sh alpine 8.2 8.3 8.4 8.5 8.6
```

### 报告与对照版本

报告默认保存在 `reports/local/<模式>-<版本>/`。可用 `XID_REPORT_DIR` 更改父目录。例如，上面的 Alpine 命令将 PHP 8.4 对照结果写入 `reports/check/alpine-8.4/compare.json`。

脚本会自动从本地 Git 历史提取两个对照版本的源码到临时目录。缺少某个提交时，脚本会跳过对应版本并调整轮数。没有 Git 历史的源码归档仍可将当前扩展与 Go 对照。也可用 `XID_BASELINE_DIR` 指定 0.4.2 源码目录，用 `XID_REFERENCE_DIR` 指定 0.4.1 源码目录。

第一条命令在 Docker 中快速验证 CLI 对照流程，测量两轮，内存测试每个进程保留 4,096 项数据。第二条命令单独运行完整的并行对照测试。

```bash
bench/compare/run.sh 8.4 --smoke > compare.json
tests/swoole/run.sh 8.5 6.3.3 zts --paired > swoole-paired.json
python3 bench/resources/summary.py swoole-paired.json
```

### 覆盖率与静态分析

在已安装 GCC、Docker 和 Composer 的 Linux 环境下，可从源码根目录运行以下附加检查。

```bash
tests/native/run.sh reports/core
tests/coverage/run.sh reports/extension
tests/sanitizers/run.sh
tests/swoole/initialize.sh 8.5 6.3.3
composer install
tests/static/run.sh
```

## 许可

[MIT](LICENSE)，保留 rs/xid 的原始版权声明。
