# 早期选型与 APCu 对照实验

这些实验用于比较纯 PHP、APCu 和原生扩展。现已采用 C 扩展，实际接口见 [README](../README.md)，历史基线见[0.1.0 分版本基准](../bench/RESULTS.md)。下方的原型只在手动触发 GitHub Actions 时运行。

## 两种路线

| 评估项 | 纯 PHP Composer 包 | 原生 C 扩展 |
| --- | --- | --- |
| 部署 | Composer 安装，一份 PHP 8.2 语法的源码可覆盖五版 | 按 PHP 模块 API、架构和 NTS/ZTS 分别编译、加载和发布 |
| 编解码 | 用二进制字符串、`pack` / `unpack` 和移位，便于阅读调试 | 固定 12 字节缓冲，直接写入 20 字节 Zend 字符串，减少中间分配 |
| 常驻进程 | 进程内复用同一生成器，fork 后重建 | 进程级状态，ZTS 下多线程共用原子计数器 |
| FPM 跨请求 | 需另行保存能跨请求延续的状态，增加锁、故障处理和部署约束 | worker 内保存状态，请求结束后继续计数，无外部存储 |
| 测试与维护 | PHPUnit、静态分析和 PHP 覆盖率工具，贡献门槛低 | C 单测、PHPT、内存检查、并发测试和跨版本构建，维护成本更高 |
| 合适场景 | 无扩展安装权、常驻队列、主要解析已有 ID | 统一容器、FPM 高频发号、要求与 Go 的进程级计数语义一致 |

### 关键取舍在跨请求计数

[PHP 请求生命周期](https://www.phpinternalsbook.com/php7/extensions_design/php_lifecycle.html)决定了普通用户态静态变量不能跨 FPM 请求延续。假设同一 worker 在同一秒处理 1,000 个请求，每个请求只生成 1 个 ID，且每次都独立均匀地随机选择 24 位种子。机器和 PID 字段相同，至少发生一次碰撞的概率为
`1 − ∏(1 − i / 2²⁴), i = 0…999`，约 **2.93%**。这是特定场景的概率估算。

- **纯 PHP** 在常驻进程中共享计数状态。在 FPM 下可按进程身份在私有本机目录中保存状态，用 `flock` 保护读、递增和写回。状态包含机器标识和计数器，写回成功后才返回 ID。需处理 worker 回收、PID 复用、存储故障和清理，并实测每次加锁的成本。
- **C 扩展** 在 [FPM fork 后的 worker](https://github.com/php/php-src/blob/php-8.2.0/sapi/fpm/fpm/fpm_main.c#L1692-L1715) 首次生成时初始化。每次生成检查完整 OS PID，变化时重建状态，不能仅检查编码中的 16 位。状态只保留固定大小的值，跨请求存活，在请求初始化（RINIT）时保持计数。ZTS 下需同步首次初始化，同一进程的各线程共享一个原子计数器，[线程局部模块变量](https://github.com/php/php-src/blob/php-8.2.0/Zend/zend_API.h#L212-L236)无法单独满足要求。

首版只维护一套生产实现。若选择扩展，Composer 可提供 IDE 声明和 `ext-xid` 依赖检查。避免运行期间在两套计数器间自动切换。

### APCu 适合跨请求保留计数吗

**FPM 可以把 APCu 作为可选的共享内存计数器。Swoole 常规多进程模式建议保留 worker 内的 PHP 计数器。** 后者在 [WorkerStart](https://github.com/swoole/swoole-docs/blob/main/public/zh-cn/server/events.md#L98-L115) 后初始化，每个进程复用一个实例。默认协作式调度下，取号和递增之间避免 I/O、回调和协程切换。多线程模式另需线程间共享的原子计数器。

Linux 下，同一主进程 fork 出的 worker 可以共享 APCu。按应用命名空间、3 字节机器标识和 2 字节有效 PID 分键。首次使用时通过 [`apcu_entry()`](https://www.php.net/manual/en/function.apcu-entry.php) 初始化随机种子，之后每个 ID 调用一次 [`apcu_inc()`](https://www.php.net/manual/en/function.apcu-inc.php)，对返回值取低 24 位。独立容器、单独启动的 CLI 进程和重启后的服务没有共同的计数状态。

**缓存丢失会中断序列。** 即使 TTL 为 0，[内存压力仍可能清空缓存](https://www.php.net/manual/en/apcu.configuration.php)。实测删除键后直接调用 `apcu_inc()` 会成功返回 1。在同一秒、相同机器和有效 PID 下重复从 1 起步会生成重复 ID。[64 位实验代码](../tests/probe/counter.php)在初值中加上 `1 << 40`，发现递增值低于标记时拒绝发号。这能检测已初始化实例的意外归零。若缓存丢失发生在下一请求初始化之前，单靠 APCu 无法区分第一次启动和历史状态丢失。要求序列跨重启延续时，应另用持久存储。

## 已完成的对照实验

[Go 参考程序](../tests/reference/main.go)锁定 [rs/xid v1.6.0](https://github.com/rs/xid/tree/v1.6.0)，用全零、全一、上游样例、逐位置一和固定种子伪随机数据生成 4,096 对输入与期望文本。[纯 PHP](../tests/probe/encode.php)与 [C 扩展](../tests/probe/encode.c)从 PHP 调用，均采用三个大端 32 位字和展开的位运算。每个版本的两个原型都逐项匹配 Go，并拒绝 0、11、13、20 字节的二进制输入。

| 本机 Docker CLI | 构建 | 纯 PHP 中位数（ns/次） | C 扩展中位数（ns/次） |
| --- | --- | ---: | ---: |
| 8.2.36 | NTS | 325.43 | 17.61 |
| 8.3.37 | NTS | 339.63 | 17.36 |
| 8.4.28 | NTS | 349.24 | 19.03 |
| 8.5.13 | NTS | 319.04 | 19.22 |
| 8.6.1 | ZTS | 309.92 | 19.40 |

**每次编码节省约 0.3 微秒。** 测量仅覆盖从 PHP 调用函数，将已有的 12 字节编码为 20 字符，包含循环和调用成本。没有测量发号、解码、对象分配、FPM 请求或多线程吞吐。此结果适用于这两个原型，不能直接推算应用提速。

本机为 x86-64、i9-12900H、GCC 14.2 `-O2`，使用 `php -n`，CLI OPcache 和 JIT 关闭。[基准脚本](../tests/probe/bench.php)先预热各 5 万次，再交替执行 10 轮，每轮各 20 万次，用 `hrtime(true)` 计时。使用 Go 1.22+、Bash 和 Docker 可在仓库根目录复测。

```bash
for version in 8.2 8.3 8.4 8.5 8.6; do
    tests/probe/run.sh "$version" --bench || exit 1
done
```

去掉 `--bench` 只做正确性检查。脚本使用 `php:<版本>-cli`，补丁版本随镜像更新，实际版本和线程模式写入日志。

### 生成完整文本 ID 的计数器基准

[Docker 脚本](../tests/probe/run-apcu.sh)下载并校验 [APCu 5.2.0](https://pecl.php.net/package/APCu/5.2.0) 源码，在各 PHP 镜像中编译。执行 `tests/probe/run-apcu.sh 8.4 --bench` 即可复测，版本参数可换为 8.2 至 8.6。需要主机装有 Bash、curl 和 Docker。

两条路径共用 PHP 编码器，计入 PID 检查、读时钟、计数、组装和文本编码，排除初始化。CLI 使用 `php -n` 和 `apc.enable_cli=1`。每种实现预热 5 万次，交替执行 12 轮，每轮 20 万次。下表为本机各轮平均耗时的中位数。

| Docker CLI | 进程内计数（ns/ID） | APCu 计数（ns/ID） | 耗时增幅 |
| --- | ---: | ---: | ---: |
| 8.2.36 | 632.73 | 673.44 | 6.4% |
| 8.3.37 | 618.38 | 675.83 | 9.3% |
| 8.4.28 | 614.54 | 639.01 | 4.0% |
| 8.5.13 | 602.36 | 627.59 | 4.2% |
| 8.6.1 ZTS | 590.15 | 642.66 | 8.9% |

另外用临时服务验证了两个实际场景。以下数据使用 APCu 5.1.28、OPcache 开启、JIT 关闭，未纳入 CI。

- **Swoole 6.2.2 / PHP 8.4.23**。单 worker 中，进程内和 APCu 计数的中位耗时分别为 605 和 637 ns/ID。四个 worker 分键同时批量生成，每个 worker 每轮 20 万个，12 轮总吞吐中位数分别为 550 万和 511 万 ID/秒。双 worker 重载前后各验证 1,000 次请求，各进程内计数连续，按实现分别检查未发现重复。
- **FPM / PHP 8.4.29**。固定一个 worker，1,000 次独立 FastCGI 请求的计数连续。五次测试中每次采集 12,000 个请求，每次请求生成一个 ID。计入读取缓存前缀、检查初始化、递增和编码，排除 FastCGI 往返，每次测试的中位耗时在 3.79–6.68 微秒之间。清空缓存及重启服务均导致原键丢失。
