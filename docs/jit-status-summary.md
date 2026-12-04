# Zend OPcache JIT LoongArch64 移植 — 阶段总结

> 截至 2026-12-04。详细证据链见 `jit-crash-convergence.md`（§1–§34）。
> 本文件是阶段快照，结论以专题报告为准。

## 1. 环境

- Loongnix Server 23.3 / loongarch64 / kernel 6.6.52
- PHP 8.4.28 源码编译到 `~/php84/install-jit`
- 必需扩展：`--disable-all --enable-cli --with-libxml --enable-dom --enable-phar
  --enable-tokenizer --enable-filter --with-openssl --with-iconv --enable-opcache`
- 无官方 JIT 后端，从 aarch64 移植，DynASM LoongArch64

## 2. 已修复（源码树保留，已提交 GitHub）

| 修复 | 内容 | 报告 |
|---|---|---|
| prologue 偏移 | 栈帧偏移修正 | §1 |
| int_param_regs | R4–R11 | §2 |
| `&addr` 45 处 | 12 位截断修复 | §7 |
| 符号扩展 | IR_REGSET_PRESERVED `1<<31` | §11 |
| guard_jcc | 无条件跳转→条件分支（JIT 终于能正确执行） | §13 |
| FP=$tp | `IR_REG_FP` R2→R22；R2 是 TLS 指针，prologue 破坏它 | §14 |
| ABI 寄存器集 | preserved=R22–R31/F24–F31 | §15 |
| return_int | 常量返回值直写 `$a0`，修复 VM 状态码丢失/$this 双释放 | §16 |
| guard_overflow/xori | 尝试过但**已回退**（破坏溢出正确性） | §17/§19 |

**验证**：10 个 iso workload 各 10/10、br1（实例方法密集循环）全过、
`$tp` 正确（`0x7ffff7f8a040`）、JIT off 正常、源码无插桩可编译。

## 3. 未解决：internal-function callback 崩溃

**现象**：箭头函数/普通闭包/命名函数作为 `array_map`、`array_filter`、`usort`
的回调（密集循环）必崩；闭包直接调用正常。所有 internal callback 路径都受影响。

**已排除**：
- 闭包对象生命周期/引用计数（gdb watch 显示正常）
- op_array 被释放（opline=0 是 internal 帧初始状态，非内存破坏）
- FP=$tp（已修，tp 正确）
- `$this` 双释放（已修）
- guard_jcc/guard_overflow/xori（已修/已回退）
- "a0 残留/状态码丢失"（**已证伪**：leave 返回 a0=-1 正常）

**当前根因（H260，§33.3/§34.1）**：
- 每次 callback = `zend_call_function → execute_ex(Cn) → leave → 函数尾声返回`
- leave 返回 `a0=-1 (ZEND_VM_RETURN)`，execute_ex(Cn) 正确返回
- 异常点 H260：合法 `a0=1 (ZEND_VM_ENTER)` 与 `EG=internal call 帧(opline=0)` 同时出现
  → +88 从 EG 重载 internal 帧 → +64 取 opline=0 → +72 解引用 NULL 崩溃
- H260 仍属 callback 内层执行层（sp/fp/ra=zend_call_function:1026 确认）

**定性**：callback/外层执行层的帧接续不一致——ENTER 状态期望 EG 是可执行 user 帧，
实际是 internal 帧。属 VM 状态码家族（与 §16 同抽象），但**不同生成点**。

## 4. 修复草案（未应用）

- **2A（首选，假设性草案）**：callback 执行层的显式结束边界。条件同时满足
  "入口帧=Cn、leave 完成、返回值已交付、本层由 zend_call_function 建立、
  本层不再拥有 caller 执行权"→ 结束 execute_ex 返回调用者。
  **明确不是**"ENTER+internal EG 就退出"。落点待定，可能需要 callback 上下文标记。
- **2B（挂起）**：helper 返回路径未写 $a0 —— 已基本排除（leave 返回 -1、
  快路径 1 都是合法状态码）。
- **不做**：通用 execute_ex ret==2 加 internal 判断、改 zend_jit_leave_func、
  zend_call_function 后无条件返回、合并 ovf 线。

## 5. 独立未解：ovf 跨函数 trace 类型污染

`function m($n){...$s=$s*3...}` 在循环中调用时 JIT on 输出错误（off 正确）。
与 callback 问题**不合并修**。曾怀疑类型守卫失败，但 §26 证明守卫逻辑正确、
8 次 exit 是正常 trace 预热。真实机制未定。

## 6. 方法论教训

- 崩溃后条件断点的寄存器是残留，不能反推路径（§27–§33 多次误判源于此）
- 32/64 位截断：`0x7fff...` 作为 int32 是负数，但 `blez` 是 64 位判断（正数）
- reverse debugging（GDB record）在此环境不可用（syscall 261 不支持）
- 定点 trace dump + gdb watchpoint + finish 是有效的替代

## 7. 交付物

- 源码：`~/php84/php-8.4.28`（9 处修复，无插桩）
- GitHub：`tsuibin/php84-jit-loongarch64`（补丁分提交）、
  `tsuibin/php84-phpbench-loongarch64`（报告）
- 报告：`jit-crash-convergence.md`（§1–§34）、`phpbench-full-comparison-report.md`、本文件
- 基线快照：`~/jit-baseline-20261204/`
