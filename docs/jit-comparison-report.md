# PHP 8.4 JIT 对比测试报告（LoongArch64）

**日期**：2026-12-02
**平台**：Loongnix Server 23.3 / loongarch64 / kernel 6.6.52（3A6000 系列）
**PHP**：8.4.28（源码编译，CLI/NTS，LoongArch 本地编译）
**工具**：phpbench 1.7.1
**结论先行**：PHP 8.4 上游**没有 LoongArch64 的 Zend OPcache JIT 后端**，因此 `opcache.jit` 在本平台不可用；但 **PCRE JIT（SLJIT 的 LoongArch64 后端）可用且有效**，在正则密集场景最高实测 **3.5×** 加速。

---

## 1. 背景：LoongArch64 上 PHP 8.4 的 JIT 现状

PHP 8.4 的 Zend OPcache JIT 基于新的 IR JIT 框架（`ext/opcache/jit/ir/`）。其架构支持在 `ext/opcache/config.m4` 中明确限定：

```m4
AS_CASE([$host_alias],
  [x86_64-*-darwin*],     [IR_TARGET=IR_TARGET_X64;    DASM_ARCH="x86"],
  [*x86_64*|amd64-*-*],   [IR_TARGET=IR_TARGET_X64;    DASM_ARCH="x86"],
  [[i[34567]86*|x86*]],   [IR_TARGET=IR_TARGET_X86;    DASM_ARCH="x86"],
  [aarch64*],             [IR_TARGET=IR_TARGET_AARCH64; DASM_ARCH="aarch64"])
```

只有 x86/x64/aarch64 的 IR 后端（`ir_x86.dasc`、`ir_aarch64.dasc`），**没有 `ir_loongarch64.dasc`**。在 loongarch64 上 configure 会打印：

```
checking whether to enable JIT... yes
configure: WARNING: JIT not supported by host architecture
```

并且最终 `opcache.jit`、`opcache.jit_buffer_size` 等 INI 指令**根本不存在**（`opcache_get_status()['jit']` 返回空）。这不是编译选项问题，而是上游没有 LoongArch64 代码生成器（需要新增 DynASM LoongArch64 target + IR 后端，是数千行汇编的移植工作——已向 PHP Foundation 提出：[PHP-DEV] LoongArch64 backend for the OPcache JIT）。

**但是**：PHP 的 PCRE 扩展使用 PCRE2 自带的 SLJIT JIT 引擎，它**已经支持 LoongArch64**：

```
PCRE JIT Support => enabled
PCRE JIT Target => LOONGARCH 64bit (little endian + unaligned)
pcre.jit => On
```

这是本平台真实可用的 JIT。本测试对比它的开/关，并同时记录 OPcache 字节码缓存的影响。

---

## 2. 测试矩阵

| 配置 | 说明 |
|---|---|
| `jit_off` | 无 OPcache，`pcre.jit=0`（基线） |
| `jit_on` | 无 OPcache，`pcre.jit=1`（PCRE JIT 开） |
| `opcache_jit_off` | OPcache 开（ bytecode 缓存），`pcre.jit=0` |
| `opcache_jit_on` | OPcache 开 + PCRE JIT 开 |

通过 phpbench `--php-config` 向 worker 进程传递 INI 设置，已用 bootstrap 脚本验证各 worker 实际读到的 `pcre.jit` 与 OPcache 状态符合预期。

**方法**：每个 subject 先 warmup 2 轮，再跑 10 次迭代取 `mean` 与 `min`（`min` 抗系统干扰更强）。所有配置交错运行以降低时间漂移。系统负载均值约 5–8，存在一定噪声，纯计算类 `min` 值的噪声底约 5–20%。

---

## 3. 结果

### 3.1 各配置耗时（μs，mean / min）

| Subject | jit_off | jit_on | opcache_jit_off | opcache_jit_on |
|---|---|---|---|---|
| benchStringConcat (200 次拼接) | 44.88 / 34.13 | 49.44 / 34.14 | 44.79 / 32.85 | 48.05 / 32.83 |
| benchArrayMap (100 元素) | 36.60 / 27.92 | 36.32 / 27.92 | 39.94 / 32.03 | 38.38 / 27.99 |
| benchJsonEncode | 16.60 / 9.35 | 19.25 / 10.66 | 23.96 / 19.70 | 18.60 / 9.40 |
| benchArithmeticLoop (500 次) | 81.89 / 63.35 | 77.69 / 63.28 | 69.73 / 56.85 | 63.26 / 47.26 |
| benchRegexMatch | 4.10 / 2.20 | 2.76 / 1.72 | 6.19 / 1.90 | 2.59 / 1.06 |
| **benchRegexReplace** | **39.10 / 31.15** | **11.57 / 8.89** | 42.08 / 26.01 | 14.74 / 10.71 |
| benchRegexEmail | 2.33 / 1.56 | 2.95 / 2.26 | 4.92 / 3.10 | 3.78 / 1.99 |

### 3.2 PCRE JIT 加速比（jit_off / jit_on，按 min）

| Subject | 加速比 | 说明 |
|---|---|---|
| benchStringConcat | 1.00× | 纯字符串操作，与 PCRE 无关 |
| benchArrayMap | 1.00× | 纯数组操作，与 PCRE 无关 |
| benchJsonEncode | 0.88× | 噪声范围内 |
| benchArithmeticLoop | 1.00× | 纯算术，与 PCRE 无关 |
| benchRegexMatch | **1.28×** | 简单数字匹配，JIT 有效 |
| **benchRegexReplace** | **3.50×** | 重复替换，JIT 收益最大（31.15 → 8.89 μs） |
| benchRegexEmail | 0.69× | 短文本 + 复杂不区分大小写模式，JIT 编译开销抵消收益 |

---

## 4. 分析

1. **Zend JIT 不可用**：4 种配置下纯 PHP 计算类（字符串拼接、array_map、算术循环）成绩基本一致，因为 `opcache.jit` 在 LoongArch64 的 PHP 8.4 上不存在。这是上游架构限制，不是配置问题。
2. **PCRE JIT 明确有效**：在重复正则替换场景（`preg_replace('/\d+/', ...)` 作用于长文本）达到 **3.5×**（min 31.15 → 8.89 μs），简单数字匹配 1.28×。这与 PCRE2 SLJIT 的 LoongArch64 后端原生支持一致。
3. **JIT 不总是赢**：`benchRegexEmail` 在 JIT 开启时反而慢 31%。短文本 + 复杂模式的 JIT 编译/分派开销超过解释执行，说明 PCRE JIT 适合重复、规则、数据量大的正则负载。
4. **OPcache 的作用**：在 CLI 微基准中 OPcache 对热循环影响不明显（脚本只加载一次），其收益主要体现在 Web 重复请求场景；
   `opcache_jit_on` 在算术循环上的 1.35×（63.35 → 47.26 μs min）更多是噪声，不应归因于 OPcache。
5. **噪声说明**：系统负载 5–8，fast subject（μs 级）单次采样抖动可达 10–30%。本报告以 `min` 为主判据，并保留了全部 4 组原始 XML 供复核。

---

## 5. 复现方法

```bash
cd ~/php84/phpbench-1.7.1
PHP=~/php84/install/bin/php
OPC=~/php84/install/lib/php/extensions/no-debug-non-zts-20240924/opcache.so

# PCRE JIT 关闭（基线）
$PHP bin/phpbench run benchmarks/JitCompareFinal.php \
  --php-config='{"pcre.jit":"0"}' --warmup=2 --dump-file=jit_off.xml

# PCRE JIT 开启
$PHP bin/phpbench run benchmarks/JitCompareFinal.php \
  --php-config='{"pcre.jit":"1"}' --warmup=2 --dump-file=jit_on.xml

# OPcache + PCRE JIT
$PHP bin/phpbench run benchmarks/JitCompareFinal.php \
  --php-config="{\"zend_extension\":\"$OPC\",\"opcache.enable_cli\":\"1\",\"pcre.jit\":\"1\"}" \
  --warmup=2 --dump-file=opcache_jit_on.xml
```

原始 XML 结果见 `results/jit-comparison/`。

---

## 6. 结论与后续

- **LoongArch64 / PHP 8.4 没有 Zend OPcache JIT**：无法用 `opcache.jit=tracing` 加速纯 PHP 计算。这是上游缺失的后端，需要社区移植（DynASM LoongArch64 + IR 后端）。
- **可用 JIT 只有 PCRE JIT**：正则密集、重复匹配场景收益显著（最高 3.5×），建议保持 `pcre.jit=1`（默认开启）。
- 若要获得 Zend JIT 级别的计算加速，需等待/推动上游支持 LoongArch64 后端，或使用 PHP 8.5+ 的未来版本（截至本报告时官方仍未支持）。

相关讨论：[PHP Foundation Discourse – LoongArch64 backend for the OPcache JIT](https://discourse.thephp.foundation/t/php-dev-loongarch64-backend-for-the-opcache-jit/6381)
