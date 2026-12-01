# PHP 8.4 + PHPBench on LoongArch

在 Loongnix Server 23.3 / loongarch64 平台上编译 PHP 8.4.28 并运行 PHPBench 的记录。
本机 dnf 源只有 PHP 8.3，ALT Linux 有 8.4 的 RPM 但缺 loongarch64 运行库，因此走源码编译路线。

## 环境

- 平台：Loongnix Server 23.3, loongarch64, kernel 6.6.52
- PHP：8.4.28 (cli, NTS)，源码编译安装到 `~/php84/install`
- PHPBench：1.7.1（源码 + composer 安装依赖）
- 编译器：gcc 12, make

## 结果

PHPBench 成功运行，3 个 subject 全部通过（Failures: 0, Errors: 0），
详细数据见 [results/benchmark-results.txt](results/benchmark-results.txt)。

| benchmark | 平均耗时 |
|---|---|
| benchStringConcat (100 次字符串拼接) | 17.6 μs |
| benchArrayMap (100 元素 array_map) | 30.7 μs |
| benchJsonEncode (50 元素 json_encode) | 4.81 μs |

注：以上为系统空闲时的数据；`results/benchmark-results.txt` 是另一次运行（后台有虚拟机负载），
耗时偏高且波动较大，以实际运行为准。

## JIT 对比测试（新）

PHP 8.4 上游**没有 LoongArch64 的 Zend OPcache JIT 后端**（只有 x86/x64/aarch64），
本平台 `opcache.jit` 不可用；但 **PCRE JIT（SLJIT LoongArch64 后端）可用且有效**。
详见 **[docs/jit-comparison-report.md](docs/jit-comparison-report.md)**：

- 正则替换场景 PCRE JIT 加速 **3.5×**（31.15 → 8.89 μs）
- 纯 PHP 计算不受影响（Zend JIT 在本平台不可用）
- 包含 4 配置对比矩阵、原始 XML、复现方法

## 目录

- `docs/build-notes.md` — 编译 PHP 8.4 遇到的坑及修复
- `docs/jit-comparison-report.md` — **JIT on/off 对比测试报告**
- `benchmarks/ExampleBench.php` — 基础 benchmark
- `benchmarks/JitCompareFinal.php` — JIT 对比 benchmark
- `results/benchmark-results.txt` — 基础完整输出
- `results/jit-comparison/*.xml` — JIT 对比原始 XML 数据

## 复现

见 `docs/build-notes.md`。
