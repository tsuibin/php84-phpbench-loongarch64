# PHP 8.4 + phpbench 在 LoongArch64 上的完整对比报告（汇总框架）

> **本文性质**：这是一份**汇总框架**，把分散在多个专题报告中的事实集中到一处呈现。
> 本文**不新增任何基准测量数字或 commit hash**；所有数字、结论、hash 均逐项来自本仓库 `docs/` 下已有报告。
> 细节以各专题报告为准；**JIT 当前状态以 `jit-crash-convergence.md` §19 为权威来源**。
> 数据缺失处一律标注"待补"，不做推算。

---

## 1. 概述与环境

### 1.1 平台与软件版本

| 项 | 值 | 来源 |
|---|---|---|
| 操作系统 | Loongnix Server 23.3 | `jit-comparison-report.md` 头部 |
| 架构 / ABI | loongarch64（LoongArch64，LP64D） | `jit-comparison-report.md`、`upstream-help-request.md` §1 |
| 内核 | 6.6.52 | `jit-comparison-report.md`、`upstream-help-request.md` §1 |
| CPU 描述 | `jit-comparison-report.md` 记为"3A6000 系列"；`jit-port-comparison-report.md` 记为"Loongson 3C6000" | 两份报告表述不同，原样保留 |
| PHP | 8.4.28，源码编译，CLI / NTS（非 ZTS） | `build-notes.md`、`jit-comparison-report.md`、`upstream-help-request.md` §1 |
| PHP 安装位置 | 常规版 `~/php84/install`；带 JIT 版 `~/php84/install-jit/bin/php` | `build-notes.md`、`jit-port-comparison-report.md` §6 |
| phpbench | 1.7.1 | `jit-comparison-report.md` 头部 |
| 测试工具链 | `objdump -D -b binary -m loongarch64`、`coredumpctl`、gdb | `jit-crash-convergence.md` §1、§5 |

### 1.2 两个阶段的事实背景

1. **阶段一（上游原版 PHP 8.4.28）**：上游 IR JIT 的架构白名单只有 x86/x64/aarch64
   （`ext/opcache/config.m4`，见 `jit-comparison-report.md` §1），**没有 `ir_loongarch64.dasc`**。
   configure 打印 `WARNING: JIT not supported by host architecture`，`opcache.jit` 等 INI 指令根本不存在。
   因此只能测 PCRE JIT（SLJIT 的 LoongArch64 后端），实测目标为 `LOONGARCH 64bit (little endian + unaligned)`。
2. **阶段二（移植后）**：新增 LoongArch64 IR JIT 后端（约 88 个 emit 函数、DynASM VREG/IMMV 补丁、
   显式溢出/比较标志寄存器），`opcache.jit=tracing/function` 可用，并做了 on/off 对比
   （`jit-port-comparison-report.md` §1）。但该对比**不是用 phpbench 框架跑的**，原因见 §3.2。

---

## 2. 构建路线

### 2.1 为什么源码编译（`build-notes.md`）

- Loongnix 23.3 的 dnf 源只有 PHP 8.3.31，没有 8.4。
- ALT Linux loongarch64 Sisyphus 有 `php8.4-8.4.28-alt1.loongarch64.rpm`，但解包后缺
  `libmm.so.14` / `libxml2.so.16` 等依赖，ALT loongarch64 仓库中也找不到。
- 因此从 php.net 下载 `php-8.4.28.tar.gz` 源码编译。

### 2.2 编译配置（`build-notes.md`；JIT 构建追加项见 `upstream-help-request.md` §1）

```sh
./configure \
  --prefix=~/php84/install \
  --disable-all --enable-cli \
  --with-libxml --enable-dom \
  --enable-phar --enable-tokenizer \
  --enable-filter --with-openssl --with-iconv
make -j$(nproc) && make install
```

phpbench / Composer 需要 phar、iconv、tokenizer、filter、openssl、dom 扩展，
`--disable-all` 会把它们全禁掉，必须逐个加回来。
`upstream-help-request.md` §1 记录的 JIT 构建参数额外包含 `--enable-opcache`。

### 2.3 openssl 处理（`build-notes.md` §2）

- configure 报 `Package requirements (openssl >= 1.1.1) were not met`；系统有 `libssl.so.3.0.12`
  运行时库但没有 `openssl-devel`。
- 从 dnf 下载 `openssl-devel` 解包到 `~/php84/usr`，修正 `*.pc` 的 `prefix`：
  `sed -i 's|^prefix=/usr$|prefix=/home/username/php84/usr|' ~/php84/usr/lib64/pkgconfig/*.pc`，
  设置 `PKG_CONFIG_PATH` 与 `CFLAGS="-I/home/username/php84/usr/include"`。
- 链接报 `cannot find -lssl`：在 `~/php84/usr/lib64` 建符号链接
  `libssl.so.3.0.12 -> /usr/lib64/libssl.so.3.0.12`、
  `libcrypto.so.3.0.12 -> /usr/lib64/libcrypto.so.3.0.12`。
- Makefile 的 `EXTRA_LIBS` 追加 `-L/home/username/php84/usr/lib64`。

### 2.4 其它编译/依赖踩坑（`build-notes.md` §3–§5）

- `php_cli_server.c:2517` 的 `php_cli_server_master` 声明在 `#ifdef HAVE_FORK` 内、
  使用处在 `#if defined(HAVE_PRCTL) || defined(HAVE_PROCCTL)` 内；loongarch64 有 PRCTL 无 FORK，
  导致 `undeclared`。修复是把引用也包进 `#ifdef HAVE_FORK`。
- 改过 `./configure` 参数后必须 `make clean`，否则旧 `.o` 会造成假错误。
- Composer 依赖用 `php composer.phar install --no-dev --ignore-platform-reqs` 绕过 phpunit 的 xml 依赖。

### 2.5 JIT 后端移植基建（`upstream-help-request.md` §1）

- DynASM LoongArch64 target 来自 OpenNJet/LuaJIT 的 loongarch64 移植，
  其编码与 GNU `as` 逐字节一致；为适配 IR 后端补了 VREG / IMMV 等 action。
- 后端本体 `ir_loongarch64.dasc` 译自上游 `ir_aarch64.dasc`，约 88 个 emit 函数。
  因 LoongArch 没有 ARM 的 NZCV 标志，改用显式寄存器：`R30 = OV_FLAG`、`R29 = CMP_FLAG`。

---

## 3. phpbench 基准测试结果

### 3.1 阶段一：上游原版（无 Zend JIT，仅 PCRE JIT）—— phpbench 实测

来源：`jit-comparison-report.md` §2–§4。**这是本仓库唯一的 phpbench 框架实测数字。**

测试矩阵：`jit_off`（无 OPcache，`pcre.jit=0`，基线）、`jit_on`（无 OPcache，`pcre.jit=1`）、
`opcache_jit_off`（OPcache 字节码缓存开、`pcre.jit=0`）、`opcache_jit_on`（两者都开）。
通过 `--php-config` 向 worker 传 INI，已用 bootstrap 验证 worker 实际读到的状态。
方法：每个 subject warmup 2 轮、10 次迭代取 mean 与 min（`min` 抗系统干扰更强），配置交错运行。
系统负载均值 5–8，纯计算类 `min` 噪声底约 5–20%。

#### 3.1.1 各配置耗时（μs，mean / min）

| Subject | jit_off | jit_on | opcache_jit_off | opcache_jit_on |
|---|---|---|---|---|
| benchStringConcat (200 次拼接) | 44.88 / 34.13 | 49.44 / 34.14 | 44.79 / 32.85 | 48.05 / 32.83 |
| benchArrayMap (100 元素) | 36.60 / 27.92 | 36.32 / 27.92 | 39.94 / 32.03 | 38.38 / 27.99 |
| benchJsonEncode | 16.60 / 9.35 | 19.25 / 10.66 | 23.96 / 19.70 | 18.60 / 9.40 |
| benchArithmeticLoop (500 次) | 81.89 / 63.35 | 77.69 / 63.28 | 69.73 / 56.85 | 63.26 / 47.26 |
| benchRegexMatch | 4.10 / 2.20 | 2.76 / 1.72 | 6.19 / 1.90 | 2.59 / 1.06 |
| **benchRegexReplace** | **39.10 / 31.15** | **11.57 / 8.89** | 42.08 / 26.01 | 14.74 / 10.71 |
| benchRegexEmail | 2.33 / 1.56 | 2.95 / 2.26 | 4.92 / 3.10 | 3.78 / 1.99 |

#### 3.1.2 PCRE JIT 加速比（jit_off / jit_on，按 min）

| Subject | 加速比 | 说明 |
|---|---|---|
| benchStringConcat | 1.00× | 纯字符串操作，与 PCRE 无关 |
| benchArrayMap | 1.00× | 纯数组操作，与 PCRE 无关 |
| benchJsonEncode | 0.88× | 噪声范围内 |
| benchArithmeticLoop | 1.00× | 纯算术，与 PCRE 无关 |
| benchRegexMatch | **1.28×** | 简单数字匹配，JIT 有效 |
| **benchRegexReplace** | **3.50×** | 重复替换，JIT 收益最大（31.15 → 8.89 μs） |
| benchRegexEmail | 0.69× | 短文本 + 复杂不区分大小写模式，JIT 编译开销抵消收益 |

#### 3.1.3 分析要点（原文结论）

- 四种配置下纯 PHP 计算类成绩基本一致，因为 `opcache.jit` 在此平台不存在——上游架构限制，非配置问题。
- PCRE JIT 在重复正则替换场景达到 **3.5×**（min 31.15 → 8.89 μs），简单数字匹配 1.28×。
- JIT 不总是赢：`benchRegexEmail` 开启 JIT 反而慢 31%（短文本 + 复杂模式的编译/分派开销超过解释执行）。
- CLI 微基准中 OPcache 影响不明显（脚本只加载一次）；`opcache_jit_on` 在算术循环的 1.35×
  更多是噪声，不应归因于 OPcache。
- 复现命令与原始 XML 位置见 `jit-comparison-report.md` §5（`results/jit-comparison/`）。

### 3.2 阶段二：移植 Zend JIT 后的 on/off 对比（内联 runner，非 phpbench 框架）

来源：`jit-port-comparison-report.md` §2–§4。

> **重要口径**：该报告明确说明——phpbench 框架自身在 JIT 下会触发当时已知的间歇性崩溃，
> 因此用**等价的内联 runner**（同文件内定义 6 个 workload 类）代替，workload 与 phpbench benchmark 相同。
> warmup 300 轮后按各 subject 固定 revs 计时，三种 JIT 模式各采集 5 次有效运行取中位数。
> **因此这组数字不能标注为"phpbench 框架实测"。**

#### 3.2.1 结果（μs/op，中位数）

| subject | JIT off | tracing | function | tracing 加速 | function 加速 |
|---|---|---|---|---|---|
| 字符串拼接 (200 次 .=) | 21.311 | **15.274** | 24.007 | **1.40×** | 0.89× |
| array_map (100 元素) | 13.549 | 14.647 | 15.378 | 0.93× | 0.88× |
| json_encode | 2.107 | **1.843** | 2.424 | **1.14×** | 0.87× |
| 算术循环 (500 次) | 23.324 | 23.322 | 23.350 | 1.00× | 1.00× |
| 正则匹配 | 0.589 | 0.587 | 0.502 | 1.00× | 1.17× |
| 密集 switch (12 case) | 0.125 | 0.136 | 0.135 | 0.92× | 0.93× |

#### 3.2.2 结论（原文）

- tracing 在字符串拼接达 **1.40×**、json_encode **1.14×**；这是阶段一（无 Zend JIT）完全做不到的。
- 算术循环主体是 VM 指令，tracing 收益不明显；function 模式整体偏慢（编译开销 + 调用频率）。
- 该报告 §5 还记录了当时的已知问题（间歇性 SIGSEGV、跨文件 JIT 崩溃、switch 跳转表功能正确但无性能优势），
  这些是 2026-12-02 的历史状态，**后续已被 §13–§16 的修复大幅推进，当前状态见 §6 与 `jit-crash-convergence.md` §19**。

### 3.3 数据状态说明（待补清单）

| 数据项 | 状态 |
|---|---|
| 阶段一 phpbench 四配置原始数据（mean/min、加速比） | 已有，见 §3.1，源 `jit-comparison-report.md` |
| 阶段二移植后 Zend JIT 的 phpbench 框架完整对比 | **待补 / 不可用**：`jit-port-comparison-report.md` §2 说明因框架崩溃改用内联 runner |
| 修复收敛后（§13–§19）重新跑 phpbench 框架的数据 | **待补**：现有 docs 未提供 |
| 阶段二内联 runner 的 6 个 subject 中位数 | 已有，见 §3.2，源 `jit-port-comparison-report.md` |

---

## 4. JIT 移植对比：x86/x64 / aarch64 / riscv64 / LoongArch64 后端差异

来源：`stack-frame-cross-arch-comparison.md`（2026-12-03 阶段分析）。

> 前提：PHP 8.4 上游**只有 x86/x64 与 aarch64 两个 IR JIT 后端**，没有 RISC-V 或 LoongArch 后端。
> RISC-V 只有 `Zend/asm/*_riscv64_*` 协程上下文切换汇编（非 JIT），表中 riscv64 一栏是 **ABI/约定参考**。

### 4.1 核心参数对照

| 项 | x64 (SysV) | aarch64 | riscv64 (ABI 参考) | LoongArch64 (本移植) |
|---|---|---|---|---|
| SP 寄存器 | rsp | x31(sp) | x2(sp) | r3 |
| FP 寄存器 | rbp | x29 | x8(s0) | r2（**后续 §14 改为 r22，见 §5**） |
| ZREG_FP (execute_data) | r14/rbx | x27 | (无 PHP 实现) | r23 |
| ZREG_IP | r15/r12 | x28 | — | r24 |
| callee-saved GPR | rbx,rbp,r12-15 (6) | x19-x28 (10) | x8-9,x18-27 (12) | r22-r31 (10) |
| callee-saved FPR | — | — (PRESERVED 只含 GPR) | fs0-11 | f24-f31（**当时未列入 PRESERVED**） |
| `fixed_stack_frame_size` | 9×8=72 | 16×8=128 | — | 32×8=256 |
| 帧注释 | 6 saved + 3 spill | 10 saved + 6 spill | — | "save r22-r31 + spills" |
| call 全寄存器保存区 | push 若需要 | 512 (16 GPR 对 + 16 FPR 对) | — | 512 (同 aarch64) |
| guard→exit 的栈假设 | 固定帧 72 | 固定帧 128 | — | 固定帧 256，但 trace 实际需 336 |

### 4.2 guard→exit 栈约定小结

| 后端 | guard 失败时 | exit stub 假设 |
|---|---|---|
| x64 | `jmp` 到固定 exit group（每个 4 字节 push+jmp） | 固定帧 72，从 rbp 相对取 snapshot |
| aarch64 | `b` 到 exit group，`adr` 取表基址 | 固定帧 128，从 x29 相对取 snapshot |
| LoongArch | `jr` 到 exit stub | 固定帧 256（实际需 336），从 sp 相对 → 越界（当时的判断） |

aarch64 用 frame pointer（x29）相对寻址，对帧大小变化不敏感；LoongArch exit stub 直接用 `sp+offset`，
帧大小算错就越界——这是它比 aarch64 更脆弱的根本原因。

### 4.3 该项目发现的结构性差异

- `fixed_stack_frame_size`：aarch64 的 128 恰好覆盖需求，LoongArch 的 256 是 aarch64 两倍但插桩实测 trace 需 336；
  且 `ir_loongarch64.dasc:6602` 把越界检查放松为 `if (0 && ...)`（aarch64 原版直接 abort）。
- **FPR 保存策略**：aarch64/x64 的 `IR_REGSET_PRESERVED` 只含 GPR，prologue/epilogue 完全不保存 FPR；
  LoongArch 移植却保存 `f24-f31`（fs0-fs7）并把它们计入帧需求，但 PRESERVED 集合只列了 r22-r31。
- **LoongArch 独有的符号扩展 bug**（跨架构文档 §7）：掩码 `(1<<22)|...|(1<<31)` 中 `1<<31` 是有符号 int
  且符号位为 1，OR 结果为负，赋给 64 位 `used_preserved_regs` 时符号扩展成 `0xffffffffffc00000`，
  把全部 FPR 误标为 preserved，帧需求从应为 80 膨胀到 336。aarch64 最高 `1<<28`、x64 最高 `1<<15` 均不触发。
  修复为 `(1ULL<<22)...(1ULL<<31)`，验证 `preserved=0xffc00000`、`frame 336→80`。
- 方案 A（对齐 aarch64，不保存 FPR）实施后：符号扩展 bug 被修掉，但 exit stub 仍用
  `sp+256/264`、`sp+272` 这些基于 256 字节固定帧的偏移，与实际 80 字节帧不符，崩溃签名从
  `pc=0x8a0` 变 `pc=0x5a0` 但仍存在；把 `fixed_stack_frame_size` 改 16×8 无效（偏移来自另一处独立 stub 编译）。

> **时效性说明**：§4 是 2026-12-03 阶段对"第 4 项（栈帧模型）"的分析。
> 后续 `jit-crash-convergence.md` §13–§17 找到了更根本的 codegen bug（`guard_jcc`/`guard_overflow`
> 无条件跳转、`$tp` 误作 FP、`int_ret_reg=R0` 等），并已修复。当前整体状态以该报告 §19 为准。

---

## 5. 已修复问题清单

> 以下逐项来自 `jit-crash-convergence.md` §2、§7、§11、§13–§17 与 `stack-frame-cross-arch-comparison.md` §7、
> `jit-crash-root-cause.md` §2c。**只列出 docs 中明确出现的 commit hash；docs 未记录的一律写"待补"**。
> "当前"指 `jit-crash-convergence.md` §19 描述的源码树状态（见 §5.2）。

### 5.1 修复清单

| # | 问题 | 修复 | commit hash | 来源 |
|---|---|---|---|---|
| 1 | prologue/epilogue 成对寄存器共用一个栈偏移，第二条漏 `+8` 覆盖前者 | 改为 `offset+8` | 待补（docs 未记录） | `jit-crash-root-cause.md` §2c |
| 2 | 根因 A：sysv `int_param_regs[0]=R0`（零寄存器）→ `execute_data` 被清零、r23=0 | sysv `int_param_regs` 改 `{R4..R11}` | 待补（docs 未记录） | `jit-crash-convergence.md` §2 |
| 3 | 根因 B：`addi.d reg,r0,&addr` 的 12 位立即数截断（45 处） | 改为 `ir_emit_load_imm_int(ctx, IR_ADDR, reg, (intptr_t)addr)` | 待补（docs 未记录） | `jit-crash-convergence.md` §2 |
| 4 | 根因 C：`ir_emit_exitgroup` 中 `&exit_addr` 截断（无 ctx 参数） | 内联 `lu12i.w/ori/lu32i.d/lu52i.d` 加载 64 位地址 | 待补（docs 未记录） | `jit-crash-convergence.md` §2 |
| 5 | `IR_REGSET_PRESERVED` 掩码符号扩展，帧需求 336 而非 80 | 掩码改 `1ULL<<22 ... 1ULL<<31` | 待补（docs 未记录） | `stack-frame-cross-arch-comparison.md` §7 |
| 6 | CMP_FLAG 4 处 `xor x,x,x; addi.d 1`（清零而非取反） | 改 `xori x,x,1` | `f827c316` | `jit-crash-convergence.md` §11 |
| 7 | exitcall 用 `load_imm_int(TMP,512)` 覆盖承载 exit_num 的 INT_TMP | 改成 `addi.d a0,a1,512` | `6b0f3f94` | `jit-crash-convergence.md` §11 |
| 8 | exitgroup 表基址填 0（`addi.d tmp,r0,0`）导致 exit_num 垃圾 | 表基址改绝对地址加载 | `620537c4` | `jit-crash-convergence.md` §11 |
| 9 | `IR_USE_FRAME_POINTER` bit 11 被框架清除（LoongArch 漏加豁免） | `zend_jit_ir.c` 加 LoongArch 豁免 | `56df8fb6` | `jit-crash-convergence.md` §11 |
| 10 | `ir_patch_code` 没有 LoongArch 实现（`U ir_patch_code`、链接器死锁） | 实现 LoongArch `ir_patch_code` | `1d87fd0b` | `jit-crash-convergence.md` §11 |
| 11 | **核心 bug**：`ir_emit_guard_jcc` 全部 case 为无条件跳转 → 每个 guard 都退出 → deopt 活锁 | 重写为按 `CMP_FLAG` 条件跳转，新增 `exit_on_false` 参数 | `da4e2881` | `jit-crash-convergence.md` §13 |
| 12 | 帧指针误用：`IR_REG_FP`/`FRAME_POINTER` 映射为 R2，但 R2 是 `$tp`（TLS 指针），真 FP 是 R22 | 映射到 R22，`IR_REGSET_FIXED` 加 R22，`zend_jit_ir.c` 的 `IR_REG_FP 2→22` | 待补（docs 未记录） | `jit-crash-convergence.md` §14 |
| 13 | 按官方 ELF ABI 修正寄存器集：scratch 与 preserved 集合照抄 aarch64 有误 | scratch=`R0-R21/F0-F23`，preserved=`R22-R31/F24-F31` | `270a5209` | `jit-crash-convergence.md` §15.1 |
| 14 | `$this` 双释放 / `zend_mm_heap corrupted`：`int_ret_reg=R0` 使 VM 状态码写进零寄存器被丢弃 | surgical fix：保留 R0 作分配器占位符，仅在 `ir_emit_return_int` 中 `ret_reg==R0` 时直接发射指令写 `$a0`(R4) | `d47aa428` | `jit-crash-convergence.md` §16 |
| 15 | `ir_emit_guard_overflow` 三分支无条件跳转（同 guard_jcc 类 bug） | 改为按 `OV_FLAG`(R30) 条件跳转 | `2f3c9814`（**已回退**，见 §5.2） | `jit-crash-convergence.md` §17、§19.1 |
| 16 | `ir_emit_cmp_int` 的 EQ/GE/LE/UGE 用 `xor x,x,x; addi 1` | 改 `xori x,x,1` | `f3f4fca4`（**已回退**，见 §5.2） | `jit-crash-convergence.md` §19.2 |

### 5.2 修复计数与回退情况（原文表述）

- §14 末尾："源码树保留 6 个已提交修复 + 本次 FP 映射修复（共 7 处）"。
- §15.2 末尾："源码树保留 8 处修复（6+FP 映射 2+ABI 寄存器集 1）"。
- §16 末尾："源码树 9 处修复"。
- §17/§18："源码树 10 处修复"。
- **§19（最新）**：第 15、16 项两处实验性修复因导致溢出 workload 输出错误，
  已随提交 `2d77df6e` 回退；源码树回到"已验证的正确版本"，报告明确点名保留 `d47aa428` 的 return_int 修复，
  GitHub 已同步（`2d77df6e`）。`jit-crash-convergence.md` 未逐项列出回退后剩余的每一项修复，此处不做推测。

### 5.3 验证结果摘要（原文）

- §14 修复后：iso.php 全部 10 个 workload 各 10 次 `ok=10 bad=0`，bit/switch 从必崩到 10/10 通过，tp 正确。
- §15.1 修复后：全部 10 个 iso workload 各 12 次 `ok=12/12`。
- §16 修复后：`br1.php` 20/20、`arithmeticLoop` 8/8、callmode func/method/static 各 10/10、10 个 iso workload 各 6/6。
- §17 修复后（当时）：溢出 workload 与 JIT off 一致 10/10、10 iso 各 10/10、br1 10/10（**注意 §19 已回退此项**）。
- §19 当前：10 个 iso workload 全过、br1（`$this` 双释放）全过、tp 正确。

---

## 6. 已知限制（未解决）

> 以 `jit-crash-convergence.md` §18–§19 为权威来源。以下两项**明确未解决**。

### 6.1 箭头函数闭包 op_array use-after-free（未解决）

- 最小复现 `af-am.php`：`$f = fn($x)=>$x*2;` + 循环 `array_map($f,[1,2,3])`；
  JIT on 必崩（8/8），JIT off 正常（5/5）；直接调用 `$f(5)`（`af-min.php`）则通过。
  即 bug 在**闭包作为回调传给内部函数**的路径。
- 所有 JIT 模式（function/1205/tracing）都崩；`O=0` 通过、`O=1` 为 Bus error。
- core 证据：崩溃在 `execute_ex+72` 的 `ldptr.d $t0,$t0,0`（取 opline handler），
  `execute_data->opline=0x0`、`func->op_array.opcodes=0x0`（闭包 op_array 已被 destroy）。
  `O=1` 时 Bus error 在 `ZEND_INIT_FCALL_OFFSET_SPEC_CONST_HANDLER` 的 `ldptr.d $s2,$t0,0`，`$t0` 来自 JIT。
- JIT IR：TRACE 1 `{closure}()` + TRACE 2 side trace，含 `MUL_OV + OVERFLOW + GUARD_NOT`、
  `RETURN(2)=ZEND_VM_LEAVE`、闭包 refcount 递减。
- 已排除：guard_overflow（§17 修复后仍崩）、xori（§19.2 修复后仍崩）、
  refcount 失衡（gdb watch 显示 refcount 在 2↔3 间正确波动，2→1→2 也正常）。
- 结论：JIT 在某条路径上让闭包对象被提前释放，或让 `execute_data->func` 指向已释放闭包的内存
  （可能在 deopt 重入时 func 指针失效）。需继续追踪闭包 trace 的 `execute_data->func` 生命周期。

### 6.2 跨函数 trace 正确性 bug（未解决，独立问题）

- `ovf.php`（函数定义后立即在循环调用）：JIT on 输出 `r=7.17e23 r2=63000000000`，
  JIT off 正确输出 `r=7.17e25 r2=5000000000000`。
- `ovf2.php`（先定义所有函数再调用）：JIT on/off 一致正确。
- 判断为**跨函数 trace 累积问题**；不是崩溃，而是结果错误，危险程度更高。

### 6.3 其它已知限制 / 历史结论

- **不存在可用的 JIT 稳定配置或子集**（`jit-stable-baseline-search.md`）：
  穷举 120 个 `opcache.jit` CRTO 组合，24 个 OK 全部是 T=1，但 `opcache.jit_debug=16384`
  验证这些配置编译了 0 个 trace（假稳定）；唯一真编译 trace 的 T=5（tracing）必崩。
  workload 子集的"稳定"也是短时假象（提高 revs / 双循环后全崩，连曾 20/20 的 `min.php` 也 SIGSEGV）。
  该报告结论为"不能用当前 JIT 做性能对比或生产用途"——注意这是 2026-12-03 阶段的结论，
  §13–§16 之后主路径已转为稳定，但 §6.1/§6.2 的正确性问题仍在。
- **上游未支持**：PHP 8.4 官方无 LoongArch64 Zend OPcache JIT 后端；若要获得官方级别支持需推动上游
  （`jit-comparison-report.md` §6 引用 PHP Foundation Discourse 讨论帖）。
- **阶段二历史问题**（`jit-port-comparison-report.md` §5，2026-12-02）：间歇性 SIGSEGV、
  跨文件 JIT 崩溃、switch 跳转表无性能优势——这些是历史状态，已被后续 §13–§17 的修复大幅推进，
  但不应视为已经全部终结（当前状态见 §6.1/§6.2）。

---

## 7. 结论与后续

1. **阶段一结论**：上游 PHP 8.4.28 在 LoongArch64 上没有 Zend OPcache JIT；
   真实可用的 JIT 是 PCRE JIT（SLJIT LoongArch64 后端），正则密集/重复场景最高 **3.5×**，
   短文本复杂正则反而变慢。建议保持 `pcre.jit=1`（默认开启）。
2. **阶段二结论**：移植后的 Zend JIT 已能让主路径正确执行（10 iso workload + br1 全过、tp 正确），
   字符串拼接 tracing 达 **1.40×**、json_encode **1.14×**；但**仍不能视为生产可用**。
3. **阻塞项**：箭头函数闭包 op_array use-after-free（§6.1）与跨函数 trace 正确性 bug（§6.2）均未解决；
   另有两处"看似 bug"的写法（`guard_overflow` 无条件跳转、`xor+addi` 取反）经实验证明是让主路径工作的权宜，
   按标准语义修改反而导致溢出 workload 输出错误，已回退，不要重复尝试。
4. **后续方向**（来自 §18–§19）：继续追踪 JIT 闭包 trace 中 `execute_data->func` 的生命周期
   （尤其 deopt 重入时 func 指针失效），以及跨函数 trace 的结果累积错误。
   细节以 `jit-crash-convergence.md` §19 为准。
5. **基准数据后续**：移植修复稳定后尚未重跑 phpbench 框架完整对比（见 §3.3"待补"）。

---

## 8. 来源与说明

本文使用的来源文件（均位于本仓库 `docs/`）：

| 文件 | 本文引用的内容 |
|---|---|
| `jit-comparison-report.md` | 阶段一环境、测试矩阵、全部 phpbench 数字与加速比、结论 |
| `build-notes.md` | 源码编译路线、configure 参数、openssl/php_cli_server/Composer 踩坑 |
| `jit-port-comparison-report.md` | 阶段二 Zend JIT on/off 中位数表、内联 runner 口径、历史已知问题 |
| `jit-crash-convergence.md` | §1–§2、§7、§11、§13–§19：修复清单、commit hash、验证结果、当前状态与未解问题 |
| `stack-frame-cross-arch-comparison.md` | 跨架构对照表、FPR 保存差异、符号扩展 bug、方案 A 结果 |
| `jit-stable-baseline-search.md` | 120 配置穷举、稳定子集假象、结论 |
| `jit-crash-root-cause.md` | prologue/epilogue 偏移 `+8` 修复 |
| `upstream-help-request.md` | 环境/ABI 细节、DynASM target 来源、A–D 根因的英文表述 |

**免责声明**：本文为**汇总框架**，不是新的测试报告；没有新增任何基准数字或 commit hash。
凡现有 docs 未给出的数字或 hash 均标注"待补"。细节、证据与最新状态以各专题报告原文为准，
尤其 JIT 当前状态以 `jit-crash-convergence.md` §19 为权威来源。

**Git 提交范围说明**：本文件为本地文档整理，未上传 GitHub；JIT 源码未改动、未 rebuild。
