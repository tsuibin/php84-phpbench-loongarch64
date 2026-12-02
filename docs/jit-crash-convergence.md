# LoongArch64 JIT 崩溃：问题收敛报告

**日期**：2026-12-03
**目标**：把"间歇性 SIGSEGV"收敛到确定的代码生成错误，逐处验证。

## 1. 收敛方法

用 `JIT_DUMP_CODE` hook 把每个 JIT trace 生成的机器码 dump 成二进制，
用 `objdump -D -b binary -m loongarch64` 反汇编（GNU binutils 支持 loongarch64），
再从 `coredumpctl` 提取的 core 中读取崩溃 PC/寄存器，**精确对应到具体指令**。
每修一处就重建并用 `sc`/`arith`/`cmp`/`switch` 各 8 次回归。

## 2. 已收敛并修复的 3 处根因

### 根因 A：`int_param_regs[0]=R0`（零寄存器）→ execute_data 被清零

- 证据：core 中 `r23(ZREG_FP)=0`，崩溃指令 `ld.bu $a0, $s0(r23), 136`。
- `ir_emit_load_params` 用 `cc->int_param_regs[0]=R0` 作为源，生成 `or r4, r0, r0`
  把入口 `$a0`(execute_data) 清零，随后 `RSTORE(ZREG_FP)` 把 0 存入 r23。
- 修复：仅把 sysv 的 `int_param_regs` 改为 `{R4..R11}`（darwin 不用）。
- 验证：修复后 core 中 `r23=0x7ffff1614020`（有效 execute_data），**此 bug 消除**。

### 根因 B：`addi.d reg, r0, &addr` 的 12 位立即数截断

- 机制：DynASM LoongArch target 的 `&expr` 走 IMMV（写一个原始字节），
  `addi.d` 的立即数只有 12 位，64 位地址被截断成小偏移。
- 证据：dump 代码中大量 `li.d $t8, 216; jr $t8`、`li.d $s7, -1032; jr $s7`
  （216=0xd8、-1032=-0x408 均为地址低 12 位）。
- 修复：45 处 `addi.d ..., &addr` / `&exit_addr` 改为
  `ir_emit_load_imm_int(ctx, IR_ADDR, reg, (intptr_t)addr)`。
- 验证：dump 代码中变为 `lu12i.w/ori/lu32i.d` 完整 64 位加载，
  例如 `lu12i.w $t8, -147456; ori 0xb0; lu32i.d 32767; jr $t8`（指向 0x7fff...b0）。

### 根因 C：`ir_emit_exitgroup` 中的 `&exit_addr` 截断（根因 B 的漏网之鱼）

- `ir_emit_exitgroup` 没有 `ctx` 参数，不能用 `ir_emit_load_imm_int`，
  改为内联 `lu12i.w/ori/lu32i.d/lu52i.d` 序列加载 64 位 `exit_addr`。
- 验证：生成的出口组跳转不再跳到小负常数。

## 3. 仍未收敛的第 4 个问题（已精确到本地化指令级）

修复 A/B/C 后，崩溃形态变化但**仍 100% 复现**。最新 core：

```
pc = 0x7fffdc0008a0   ra = 0x7fffdc000ba0
sp = 0x7ffffba5ff10   fp = 0
```

**更正之前的 "padding" 判断**：用 dump 反汇编确认 `0x8a0` 是一个**独立的 trace 块**
（c2-code-14.bin，176 字节），其内容是一段**纯 epilogue**
（`ld.d $fp,$sp,256 ... addi.d $sp,$sp,272; ret`），不是 padding。

崩溃指令就是它的第一条 `ld.d $fp, $sp, 256`：`$sp+256` 越过栈顶，读非法地址。

从 dump 反汇编精确定位跳转来源（c2-code-16.bin，base=0xa00）：
```
270: lu12i.w $t8, -147456       # 0x...dc000
274: ori     $t8, $t8, 0x8a0
278: lu32i.d $t8, 32767
27c: jr      $t8                # -> 0x7fffdc0008a0 (block14 的 epilogue)
```
即 trace 中一个 guard 失败后跳到 `0x8a0`。但 `0x8a0` 这段 epilogue 假设
`$sp` 已经被 prologue 减了 272 字节；而该 guard 所在路径的 `$sp` 并未处于该状态，
于是 `ld.d $fp,$sp,256` 越界。

guard 序列 `slt $s6,$a0,$s8; xor $s6,$s6,$s6; addi.d $s6,$s6,1`
（即 `ir_emit_cmp_int_common` 的 `IR_ULT` 常量 0 "always false" 分支）
后接**无条件** `jr`，说明该 guard 走的是 `ir_emit_guard_cmp_int` 中
`op==IR_ULT && op2==0` 的"总是跳转出口"路径（5807 行附近），
跳转目标由 `ir_jmp_addr(ctx, insn, &ctx->ir_base[insn->op3])` 给出。

**结论**：第 4 个问题已定位到**指令级**：guard 的 `jr $t8` (base+0xc7c)
跳到合法 epilogue 块 0x8a0，其首条 `ld.d $fp,$sp,256` 因 `$sp+256`
越过栈映射末端而 SIGSEGV。即 guard 到达该 exit stub 时 `$sp` 未处于该
stub 假设的栈帧状态（stub 假设已分配 272 字节帧）。

排查过 `zend_jit_ir.c:2768` 的 `fixed_stack_frame_size=32*8=256`（aarch64 是 16*8=128），
怀疑 prologue/epilogue 帧大小不一致；但 block16 中 32 次 `addi.d sp,-16`
更可能是 `ir_emit_call` 内部的"保存全部寄存器"临时区（非 trace prologue），
此假设**未验证**，不应作为结论。

由于 A/B 修复确实生效（r23、地址加载都从错误变正确）而第 4 项改动签名不变，
可以确认第 4 项是独立于 A/B/C 的另一处缺陷，位于 guard→exit-stub 的
栈帧前提上。本轮到此为止，下一步需单步跟踪该 guard 所在路径的 `$sp` 变化。

## 6. 深水区追加调查（第 3 轮）

- 用 `JIT_LOG_FRAME` 插桩确认：trace 实际需要 **336 字节**栈帧，但
  `zend_jit_ir.c:2768` 的 `fixed_stack_frame_size=32*8=256` 强制钳制为 256。
  336-256=80，与"exit stub 读 sp+256 越界"方向一致。
- 尝试把 `fixed_stack_frame_size` 提到 48*8=384：**崩溃签名完全不变**
  （pc=0x8a0, ra=0xba0），说明该值不决定 exit stub 的栈布局，已回退。
- 反汇编 `ir_emit_call` 的"保存全部寄存器"序列：aarch64 保存 16 对 GPR + 16 对 FPR
  （512 字节）后 `add sp,sp,#512` 恢复；LoongArch 逐寄存器 `addi.d r3,r3,-16` × 32
  后 `add.d sp,sp,512` 恢复，两者平衡。
- 崩溃 trace（d3-code-16）结构：开头 32×`addi.d sp,-16`（512B call 保存区），
  0x19c helper 调用，0x1a4 `+512` 平衡，0x1b0 `bne $s6,0x264` 跳到 guard，
  guard 无条件 `jr $t8` → 0x8a0 exit stub（读 sp+256 越界）。
  即 guard 在 call 保存区已释放（sp 回到 trace 帧基）后触发，而 exit stub
  假设的帧布局与实际不符。

**结论**：第 4 项仍未被单一补丁修掉，但已收敛到"`ir_emit_call` 的 512 字节
寄存器保存区与 guard→exit-stub 的栈帧假设不一致"这一具体机制。
这不是参数/立即数编码问题（A/B/C 那类），而是 **LoongArch 栈帧模型在
IR JIT 中的适配缺陷**，需要系统性核对 prologue/epilogue/call/guard 四者的
栈布局约定，无法靠改单个常量解决。

本轮所有临时插桩（JIT_DUMP_CODE、JIT_LOG_FRAME、frame 常量）均已清除，
源码树恢复到 A/B/C 三处确认修复的干净状态，可编译、JIT off 正常。

以下（原推测）已被证伪，保留作记录：

这与 `ir_emit_exitgroup` 的索引计算有关：

```c
| addi.d INT_TMP, r0, 0
| sub.d  INT_TMP, lr, INT_TMP      # lr - table_base
| srli.d INT_TMP, INT_TMP, 2       # /4 得索引
| addi.d INT_TMP, INT_TMP, #first_exit_point
| (跳到 exit_addr + index*spacing)
```

aarch64 原版用 `adr tmp, <1`（取标签 1 的 PC 相对地址）作为表基址，
LoongArch 移植用 `addi.d tmp, r0, 0`（**常量 0**）代替——表基址丢失，
`sub.d lr, 0` 得到的是绝对 ra 而非相对表基址的偏移，索引完全错误。
**这就是第 4 个根因：`ir_emit_exitgroup` 缺少 ADR 等价的表基址加载。**

## 4. 第 4 个问题：尝试修复但被证伪

对 "`ir_emit_exitgroup` 表基址 `addi.d tmp,r0,0` 应为 ADR" 的假设做了两次修复：
1. 用 BL 技巧获取表基址（保存原 ra，第二次 bl 得到 label2+4，减去表大小）；
2. 索引减 1 修正 off-by-one。

两次重建后，**崩溃签名完全不变**（pc=0x...8a0、ra=0x...ba0、r23 为字符串数据），
说明这两处改动**不在实际崩溃路径上**，假设 D 不成立。已撤销这两处推测性改动，
只保留 A/B/C 三项有证据的修复。

进一步反汇编显示崩溃是 `jr $t8` 跳到 `base+0x8a0`（一个 `.word 0` padding），
而真实代码在 `base+0x8a4`（差 4 字节）。这来自某处 exit 地址计算，
但由于改动 exitgroup 无效，根因尚未定位——需要继续用 dump+objdump 追踪
`0xc7c` 处 `jr $t8` 的 `$t8` 是从哪条 IR 指令加载的。

## 5. 结论与状态

- 已把大问题收敛为 **3 个确定并修复的根因**（A: 调用约定零寄存器；
  B: `&addr` 12 位截断；C: exitgroup 的 `&exit_addr` 截断），
  每项都有 core 证据 + dump 反汇编验证。
- 第 4 个问题（跳转到 padding、差 4 字节）**未收敛**：两次针对性修复无效，
  已撤销，避免用错误假设污染代码。
- 当前源码树可编译、`make install` 成功、`opcache.jit=off` 正常；JIT on 仍崩溃。
- 本轮修复未提交源码仓库，避免半成品污染。
- 下一步：从崩溃点 `jr $t8`（base+0xc7c）反向追踪 `$t8` 的加载来源，
  确定是哪个 emit 把 exit 目标算成了 base+0x8a0 而非 base+0x8a4。

## 5. 关键工具（可复现）

```sh
# dump JIT 代码（在 zend_jit_ir.c 的 ir_emit_code 后加 hook）
JIT_DUMP_CODE=1 php -d zend_extension=opcache.so -d opcache.jit=tracing ... probe.php
# 反汇编
objdump -D -b binary -m loongarch64 /tmp/jit-code-N.bin
# 取 core
coredumpctl dump <PID> -o core && gdb php core -ex 'info registers pc ra r20 r23'
```
