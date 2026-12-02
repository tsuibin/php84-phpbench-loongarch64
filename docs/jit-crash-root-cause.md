# LoongArch64 Zend JIT 间歇性 SIGSEGV — 根因定位报告

**日期**：2026-12-03
**方法**：本地安装 gdb 16.3（无 root，dnf download + rpm2cpio 解包到 `~/gdb-local`），
用 `coredumpctl dump` 从 systemd-coredump 提取 core，配合 `opcache.jit_debug=1073741824`
（after-register-allocation IR）逐条对照 DynASM 生成代码。

## 1. 可复现性

- `jit-bench-inline.php` 6 个 workload 中：`sc` 稳定通过，`am` 偶发，
  `je`/`al`/`rm` 100% 崩溃；`cmp`/`minmax`/`switch`/`call`/`loadstore` 100% 崩溃。
- 关闭 ASLR（`setarch -R`）崩溃率仅从 83% → 73%，**排除 ASLR 为主因**。
- 旧报告“地址重定位 + ASLR”的猜测不成立。

## 2. 确定的一处崩溃点（NULL 解引用）

core 反汇编（`~/gdb-local/core2.crash`）：

```
0x7fffd800158c: move  $a0, $zero      # $a0 = 0
0x7fffd8001590: or    $s0, $a0, $zero  # r23 = 0  (raw=0x00150097)
0x7fffd80015a4: st.d  $a0, $a1, 0
0x7fffd80015a8: ld.d  $t7, $s0, 96     # SIGSEGV: NULL+96
```

`$s0`(r23) = `ZREG_FP`，应持有 `execute_data`。gdb 寄存器：
`a0=1, s0=0`。`ra = execute_ex+80`，确认由 VM 直接进入 JIT 代码。

`execute_ex` 在 `zend_vm_execute.h:58741` 处 `move $a0,$s0; jirl $ra,$t0,0`，
即 `execute_data` 通过 `$a0`(r4) 传入，调用约定无误。

### 根因 2a：调用约定从 aarch64 直接复制（关键）

`ir_loongarch64.dasc:265-281` 的 `ir_call_conv_aarch64_sysv`（被 `#define ir_call_conv_default`
选中）仍是 aarch64 的值：

```c
IR_REG_R0,   /* int_ret_reg —— 在 LoongArch r0 是零寄存器 */
(const int8_t[8]){IR_REG_R0, IR_REG_R1, ..., IR_REG_R7},
/* int_param_regs[0] = R0 (零寄存器)，应为 R4 ($a0) */
```

`ir_emit_load_params` → `ir_emit_param_move` 用
`src_reg = cc->int_param_regs[0] = R0`，`dst_reg = R4`，
在 `ir_emit_mov(dst=4, src=0)` 处生成 `or r4, r0, r0`，**把入口的 execute_data 清零**；
随后 `RSTORE(ZREG_FP, PARAM)` 把 0 存入 r23 → 后续全部基于 NULL 解引用。

gdb 插桩（backtrace_symbols）确认调用链：
`ir_emit_mov ← ir_emit_param_move ← ir_emit_load_params ← ir_emit_code ← zend_jit_ir_compile`。

将 `int_param_regs` 改为 `{R4..R11}` 后，`execute_data` 正确保留（r23 指向有效 `zend_execute_data`），
但暴露出第二处问题（见 2b）。

### 根因 2b：`&addr` 在 `addi.d` 中只写低 12 位

DynASM LoongArch target 的 `&expr` → `waction("A")` → `DASM_IMMV`，
C 端 `case DASM_IMMV: *cp++ = n;` 是**写一个原始字节**。
原后端有 43 处：

```c
|  addi.d Rr(IR_REG_INT_TMP), r0, &addr
|  jirl   r0, Rr(IR_REG_INT_TMP), 0
```

`addi.d` 的立即数只有 12 位，`&addr`（64 位 JIT 地址）被截断。
core 证据：
- 修复调用约定后 PC = `0xfffffffffffffc18` / `0xfffffffffffffa88`（负跳转目标），
  `r20`(=INT_TMP) 恰为同一非法值；
- 用 `ir_emit_load_imm_int(ctx, IR_ADDR, reg, (intptr_t)addr)` 替换 43 处后，
  PC 变成 `0x7f8`（= 地址低 12 位），确认截断机制。

该问题主要命中 **guard / switch / tailcall / overflow-branch** 路径，
与 workload 相关性完全吻合（`cmp`/`switch`/`minmax`/`call` 必崩，
纯算术/浮点循环无 guard 则通过）。

### 根因 2c：prologue/epilogue 成对寄存器共用一个栈偏移

`imm7_addr_offset` 分支（1801-1802、1830-1831、1892-1893、1961-1962、1992-1993）：
aarch64 的 `stp Rx(prev), Rx(i), [fp,#off]` 被翻译成两条 `st.d ... offset(Rr(fp))`，
**第二条漏写 `+8`**，两条指令写同一槽位，后者覆盖前者。
core 中可见 `st.d $fp,$sp,256; st.d $s0,$sp,256`。
已修正为 `offset+8`（本轮唯一保留进产物的修复；单独修此 bug 不消除崩溃）。

## 3. 修复尝试与残留问题

| 改动 | 结果 |
|---|---|
| 仅 2c（偏移 +8） | 崩溃率不变 |
| 仅 2a（`int_param_regs`→R4-R11） | execute_data 正确，但 100% 非法跳转 |
| 仅 2b（43 处 `&addr`→`load_imm_int`） | 仍 100% 崩溃 |
| 2a+2b+2c 全改 | 仍 100% 崩溃，PC=-1400 |

进一步反汇编发现一处与上述无关的 switch 跳转表异常：

```
0x7fffda0014d0: li.d $t8, 0
0x7fffda0014d4: sub.d $t8, $ra, $t8
0x7fffda0014d8: srli.d $t8, $t8, 0x2
0x7fffda0014dc: li.d $s7, 2040
0x7fffda0014e0: jr $s7               # 跳到常量 2040，非法
```

说明跳转表基址/表项寻址（BL 技巧的 `alsl.d` 操作数顺序或 `&addr` 表项）仍有问题，
2a/2b 修好后这条路径才暴露。需要系统性地重做「地址常量加载 + 跳转表 + guard 出口」
的编码，而不是逐点补丁。

## 4. 结论

- 旧报告的“间歇性 / ASLR 相关”判断应更正为**确定性的代码生成错误**：
  - 调用约定寄存器号错误（aarch64 → LoongArch 未适配）；
  - `&addr` 只写 12 位；
  - prologue/epilogue 共用偏移。
- 这几处都是**可定位、可修复**的；但修完后仍有跳转表/出口路径缺陷，
  本轮未能在保持功能正确的前提下完全消除崩溃。为避免交付物退化，
  本地二进制恢复到修复前的状态，未把这些半成品改动提交源码仓库。
- 后续工作流建议：先统一修正调用约定（R4-R11/R0 返回值按 LP64D），
  再把所有绝对跳转改为 `ir_emit_load_imm_int + jirl`，
  最后用 gdb 单步校验 switch 表的 `alsl.d` 操作数顺序；每步用 `cmp`/`switch` workload 回归。

## 5. 环境注记

- gdb 非 root 安装：`dnf download gdb gdb-headless libbabeltrace` → `rpm2cpio | cpio -idm` →
  `LD_LIBRARY_PATH=~/gdb-local/usr/lib64 PYTHONPATH=~/gdb-local/usr/share/gdb/python`。
- core 取自 `/proc/sys/kernel/core_pattern = |systemd-coredump`，用
  `coredumpctl list` + `coredumpctl dump <PID> -o core` 提取。
