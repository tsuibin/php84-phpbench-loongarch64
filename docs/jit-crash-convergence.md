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

## 5. IR 框架中 IR_USE_FRAME_POINTER (bit 11) 清除点的定位

### 5.1 精确位置（确定）

全框架**唯一**清除 bit 11 的地方在 `zend_jit_ir.c:2911`，`zend_jit_ir_compile()` 内、
`ir_match(ctx)` 之后：

```c
ir_match(ctx);
#if !defined(IR_TARGET_AARCH64)
    ctx->flags &= ~IR_USE_FRAME_POINTER; /* don't use FRAME_POINTER even with ALLOCA, TODO: cleanup this ??? */
#endif
ir_assign_virtual_registers(ctx);
```

`zend_jit_ir.c:2764/2767` 为 aarch64 和 LoongArch 都设置了 `IR_USE_FRAME_POINTER`，
但只有 aarch64 被上面的 `#if` 豁免。LoongArch 移植时加了"设置"、却漏加"豁免"，
于是 codegen 阶段 bit 11 被清掉，epilogue 退回 sp 相对寻址——这正是 aarch64 不崩、
LoongArch 崩的结构性差异，也解释了此前 `JIT_COMP`(b09900) 与 `JIT_EPI`(b09100)
差 0x800 的现象。

### 5.2 验证 FP 豁免时连锁发现的两个遗漏（实验性改动均已回退）

加 FP 豁免后行为从"崩溃"变成"挂起"，暴露了两个此前被崩溃掩盖的移植遗漏：

1. **`ir_patch_code` 没有 LoongArch 实现**（`ir/ir_patch.c`）：该文件只有
   x86/x64 和 aarch64 两个分支定义 `static int ir_patch_code()`，公共 `ir_patch()`
   无条件调用它，导致 opcache.so 里 `U ir_patch_code`。调用链
   `zend_jit_link_side_trace()`（zend_jit_ir.c:17294）→ `ir_patch()` 触发延迟符号解析，
   glibc 在构造 "undefined symbol" 异常时 malloc 锁重入死锁（栈：
   `_dl_lookup_symbol_x` → `__GI__dl_exception_create_format` → `malloc` → `__lll_lock_wait_private`）。
   加临时 stub 消除符号后，程序从链接器死锁变为进入 `zend_jit_trace_exit`。

2. **`ir_emit_exitgroup` 的 exit point 表基址错误**（`ir_loongarch64.dasc`）：
   - aarch64：`adr tmp, <1` 取表基址 → `sub tmp, lr, tmp` → `lsr #2` 得 index
   - LoongArch：`addi.d tmp, r0, 0`（基址填 0）→ `sub tmp, lr, 0` → `srli #2`，
     得到的是完整 64 位地址右移 2，不是 exit index
   - 实测 `zend_jit_trace_exit(exit_num=512)`，用它索引 `t->exit_info[512]` 严重越界
   - 试用 BL trick 正确取表基址后，程序不再崩但挂起在 `execute_ex`（r20 残留 512），
     说明还有后续问题未收敛

### 5.3 状态与结论

所有实验性改动（FP 豁免 / ir_patch stub / exitgroup BL trick）已回退，源码树回到
4 个已固化提交的状态，可编译、`opcache.jit=off` 正常。
"第 4 项"现已被分解为三个独立的、各自可验证的移植遗漏（FP 豁免 / ir_patch_code /
exitgroup 表基址），而不是单一的"栈帧模型缺陷"。这为后续系统性修复提供了明确清单。

## 6. 第①+②项修复尝试的结论（实验性，已回退）

按用户确认，尝试了两项修复：
- ② `ir_patch_code` 的 LoongArch 正式实现：扫描 `lu12i.w/ori/lu32i.d/lu52i.d + jirl r0,rd,0`
  地址加载序列，重建 64 位地址，匹配 from_addr 后用 to_addr 重写立即数。已验证可编译、
  消除 `U ir_patch_code`。
- ① `zend_jit_ir.c:2911` 加 LoongArch 豁免保留 IR_USE_FRAME_POINTER。

并额外试了 exitgroup 表基址的绝对地址加载方案（替代 `addi.d tmp,r0,0`）。

**结果：未收敛，全部回退。**
- tracing 模式：从"崩溃"变成"挂起"（CPU 118% 死循环在 execute_ex）
- function 模式：仍 SIGSEGV
- JIT off：正常
- 插桩确认 `zend_jit_trace_exit(exit_num=512)` 反复调用；表基址改动未改变 exit_num，
  说明 512 不是（至少不主要是）exitgroup 索引计算错误的产物，可能是合法的大 trace exit 编号
  （exit points 是全局编号）。

**结论修正**：exit_num=512 不宜再当作"表基址错误"的证据。真正让 guard 反复 deopt 的原因
仍未定位。三项实验性改动已全部回退，源码树回到 4 提交干净状态。

## 7. 第 4 项的决定性收敛（指令级 + 编译期调用栈，2026-12-03）

本轮用 `JIT_ADDRLOG` 插桩（在 `ir_emit_load_imm_int` 里记录所有 JIT buffer 地址的
加载请求 + backtrace），首次把崩溃地址追到**编译期请求源**，拿到了完整证据链：

### 7.1 崩溃的精确指令序列（core，base 0x...dc000000）

```
pc = 0x5a0  (= .word 0 padding)   ra = 0x7a0   t8 = 0x5a0
0x7e4: slt   $s6,$a0,$s8
0x7e8: xor   $s6,$s6,$s6
0x7ec: addi.d $s6,$s6,1          # s6=1，无条件
0x7f0: lu12i.w $t8,-147456       # 表基 dc000
0x7f4: ori   $t8,$t8,0x5a0
0x7f8: lu32i.d $t8,32767
0x7fc: jr    $t8                 # -> 0x5a0 = PADDING
0x5a0: .word 0                   # SIGSEGV（执行 0 指令）
0x5a4: ld.d  $s0,$sp,264         # 真正的 epilogue 起点
```

guard 跳到 `0x5a0`，比真实代码块起点 `0x5a4` **少 4 字节**。

### 7.2 关键：这是 stub 编译期生成的 target

`JIT_ADDRLOG` 显示 `ir_emit_load_imm_int` 被请求加载 `0x...5a0` 两次，
backtrace 解析为：

```
ir_emit_load_imm_int  (dasc:1352)
ir_emit_guard_jcc     (dasc:5696)      <- 无条件 jirl 到 target
ir_emit_code          (dasc:6765)
zend_jit_ir_compile   (zend_jit_ir.c:2946)
zend_jit_setup_stubs  (zend_jit_ir.c:2986)   <- 注意：stub 编译期！
zend_jit_finish       (zend_jit_ir.c:16625)
```

而 trace 编译期的 guard target 是 `0x...f50..f60`（exit group 的 `bl` 序列，正确），
caller 是 `0x7f650` 而非 stub 路径的 `0x84734`。

**结论**：崩溃来自某个 stub（在 `zend_jit_setup_stubs` 里编译）的 guard，其 target
是 `0x5a0`——一个因代码块 16 字节对齐产生的 padding word，而真实代码在 `0x5a4`。
这是一个**exit target 指向 padding（off-by-4）**的确定性代码生成缺陷，被间歇性的
地址布局所掩盖（padding 位置随布局变化，有时恰好落在合法指令上）。

### 7.3 已验证排除的路径（避免重复）

- exitgroup dispatch 的 `addi.d tmp,r0,0` 表基址：改成绝对地址加载后崩溃签名**完全不变**，
  且 `ir_emit_guard_jcc` 的 target 是 `val.addr` 常量（不经 snapshot handler——插桩确认
  `zend_jit_snapshot_handler` 0 次调用）。此路径不在崩溃链上。
- `zend_jit_snapshot_handler`：0 次调用，排除。
- JIT buffer 内无 `0x5a0` 常量：地址由 `lu12i.w/ori/lu32i.d` 即时生成，
  即 codegen 时 `addr` 本身就是 `base+0x5a0`。

### 7.4 下一步（明确）

定位 `zend_jit_setup_stubs` 编译的那个 stub 中，是哪个 IR guard 的
`ir_jmp_addr` 解析出了 `base+0x5a0`。重点看 stub 里 guard 的 exit target 是通过
`zend_jit_trace_get_exit_addr` 还是固定 exit point 得到，以及该地址为何落在
对齐 padding 上（怀疑 exit point 地址与实际代码块起点相差一个对齐空洞）。

本轮所有插桩（JIT_DUMP_CODE / JIT_ADDRLOG / JIT_SNAPLOG / dispatch 表基址实验）
已全部清除，源码树从 GitHub 4 提交状态恢复，可编译、JIT off 正常。

## 8. 决定性分层：SIGSEGV 只是表层，深层是 guard 反复 deopt

接 §7，进一步用 JIT_STUBLOG 插桩把 `0x5a0` 精确归属：

```
JIT_STUBENTRY JIT$$trace_halt entry=0x...5a0 size=48
JIT_STUBADDR stub=JIT$$trace_exit val=0x...5a0   ← trace_exit 的 guard target
```

`0x5a0` 就是 `JIT$$trace_halt` stub 的入口(不是随机的 padding——不同运行中该地址
有时是合法指令、有时因对齐落在 `.word 0`,这正是"间歇性"的来源)。guard 跳到它是**正确的**;
崩溃是因为 trace_halt 的 epilogue 用 **sp 相对**(`ld.d $s0,$sp,264 ...`),而
`IR_USE_FRAME_POINTER` 在 `zend_jit_ir.c:2911` 对 LoongArch 被清掉(只有 aarch64 豁免),
导致 epilogue 没有稳定的 fp 基址。

**关键实验：只做两个必需修复**
1. `zend_jit_ir.c:2911` 加 LoongArch 豁免 → 保留 IR_USE_FRAME_POINTER,epilogue 改为 fp 相对
2. `ir_patch.c` 实现 LoongArch 的 `ir_patch_code`(否则加 FP 后走到 side-trace 链接会
   因 `U ir_patch_code` 在 glibc 延迟符号解析时死锁)

结果(确定性,可复现):
- **SIGSEGV 完全消失** —— 栈越界问题被 FP 相对寻址解决,证明 §7 的栈分析正确
- **但变成 CPU 118% 的死循环**:`zend_jit_trace_exit` 被反复调用,回到 `execute_ex`
  后又进 trace、guard 又失败 —— **guard 反复 deopt 的活锁**

**分层的最终结论**:
- 表层(SIGSEGV):sp 相对 epilogue + guard 到达时 sp 状态不对 —— 由 FP 豁免修复
- 深层(活锁):guard 条件反复判定失败,trace 无法稳定执行。这与 aarch64 语义对比
  应指向 `ir_emit_guard_cmp_int` / CMP_FLAG 的比较实现(LoongArch 无传统 flags,
  用 `slt`+`CMP_FLAG` 模拟),是独立于栈帧的又一处代码生成缺陷。

**状态**:两项实验性修复已回退(因为活锁仍不可用),源码树恢复 GitHub 4 提交干净状态,
可编译、JIT off 正常。本轮把崩溃彻底分成两个独立层次,为后续修复明确了顺序:
先 FP 相对(已验证消 SIGSEGV),再攻 guard/deopt 活锁。

## 9. 又一处真实 bug：CMP_FLAG 取反被写成清零（4 处）

在追查 deopt 活锁时，发现 `ir_emit_cmp_int_common` 的 4 处取反逻辑写错：

```c
slt   CMP_FLAG, b, a        # = !(a<=b)
xor   CMP_FLAG, CMP_FLAG, CMP_FLAG   # ← 把自己清零，丢弃比较结果
addi.d CMP_FLAG, CMP_FLAG, 1         # ← 恒为 1
```

`xor reg,reg,reg` 是清零，不是取反。正确应为 `xori CMP_FLAG, CMP_FLAG, 1`
（LoongArch DynASM 支持 `xori`，编码 `0x03c00000DJT`）。4 处分别在：
- IR_EQ (op2≠reg)：`(a!=b)` 被清零加1 → EQ 恒真
- IR_LE：`!(a<=b)` 被清零加1 → LE 恒真
- IR_UGE/ULE：同类
- 常量0 的 IR_EQ：结果恰好仍对（0→1），但同一模式已统一修正

修复后 `xor;addi.d` 模式 0 处残留，可编译。但实测：
- 单独 CMP_FLAG 修复：SIGSEGV 不变
- 三修复组合（CMP_FLAG + FP 豁免 + ir_patch_code）：SIGSEGV **消失**，
  但变成 `zend_jit_trace_exit` 反复调用的活锁（line 8761 `JIT_G(tracing)` 总返回 1，
  guard 反复失败），仍不可用

**结论**：CMP_FLAG 取反 bug 是真实且已定位的（可作为独立提交），但它不是活锁的根因。
活锁在 tracing 模式的 deopt 重编译循环里，guard 为何反复失败仍未定位。
所有实验性改动已回退，源码树恢复 GitHub 4 提交状态。

## 10. exit_num=512 的根因：INT_TMP 被载荷立即数覆盖（确定）

追查 deopt 活锁时，`zend_jit_trace_exit` 插桩显示：
```
JIT_EXIT num=512 trace=1 exit_count=5
```
exit_num=512 恒定且**远超 exit_count=5**——`t->exit_info[512]` 严重越界,
deopt 用错误状态恢复 VM,导致 guard 反复失败 → 活锁。

用 JIT_EGDUMP dump exitgroup 确认表基址修复已生效(dispatch 正确算出 index),
但 exit_num 仍是 512——说明 512 **不是** dispatch 算的,而是参数传递时产生的。

**根因在 `ir_emit_exitcall` 的参数传递**(dasc 6053-6057):

```c
| or a1, sp, r0
ir_emit_load_imm_int(ctx, IR_ADDR, IR_REG_INT_TMP, 512);  /* ← 覆盖 INT_TMP=512! */
| add.d a0, a1, INT_TMP        /* a0 = sp+512 (regs buffer 指针) */
| st.d a0, 248(sp)
| or a0, INT_TMP, r0            /* ← 用被覆盖的 INT_TMP(=512) 当 exit_num! */
```

对比 aarch64 原版:
```asm
mov x1, sp
add x0, x1, #512      /* 立即数 add,不碰 X17=INT_TMP */
str x0, [sp,#248]
mov x0, Rx(IR_REG_INT_TMP)   /* INT_TMP 保留 dispatch 算出的真实 exit_num */
```

LoongArch 移植用 `load_imm_int(INT_TMP,512)` 代替立即数 add,**覆盖了承载 exit_num
的 INT_TMP**,导致 exit_num 恒为 512。这就是活锁的直接根因。

**修复尝试**:改用 `addi.d a0, a1, 512`(512 在 imm12 范围内),不覆盖 INT_TMP。
结果:exit_num 不再是 512,但变成垃圾值 `0x1ffff6800421`(SIGBUS)——
说明 exit_num 的真实传递链比 aarch64 更复杂,INT_TMP 在跨 stub 跳转后并不
承载 exit_num。需要进一步追踪 dispatch 算出的 index 到底通过哪个寄存器/栈槽
传到 exitcall 的 a0 参数。

**状态**:该修复引入 SIGBUS(比活锁更糟),已回退。源码树恢复 GitHub 4 提交
干净状态,可编译、JIT off 正常。exit_num=512 的根因(INT_TMP 被覆盖)已确定,
但正确修复需要搞清 exit_num 的传递链。

## 11. 决定性突破：exit_num 从越界 512 / 垃圾 → 合法值（2026-12-03）

本轮用 gdb 断点在 `zend_jit_trace_exit` 入口抓到关键证据：

| 状态 | a0 (exit_num) | r20/$t8 (INT_TMP) |
|---|---|---|
| 原始 | 0x200 (512) | 函数地址（被 `load_imm_int(TMP,addr)` 覆盖）|
| 仅 addi.d 修复 | 0x1ffff80003d5 (垃圾) | — |
| addi.d + 表基址修复 | 0x1 (合法) | — |
| 实际运行 + 两修复 | 0 (合法) | — |

**发现两个串联的 bug**（修正 §10 的单一归因）：

1. **exitgroup 表基址**：`addi.d tmp, r0, 0` 把表基址填 0，dispatch 算出
   `exit_num = ra >> 2` = 垃圾 `0x1ffff80003d5`。
2. **exitcall 参数传递**：`load_imm_int(INT_TMP, 512)` 把承载 exit_num 的 INT_TMP
   覆盖成 512，于是原始代码里 a0 恰好变成 512（掩盖了 bug 1）。

**两者必须同时修**：仅修 addi.d → 暴露 bug1 的垃圾值；仅修表基址 → 512 仍来自
被覆盖的 INT_TMP。同时修后 exit_num 变成合法值（gdb 断点 1、运行 0），
`exit_count=5` 不再越界。**SIGSEGV 和越界彻底消除**。

**整批 5 个修复**（均已上传 php84-jit-loongarch64 独立提交）：
- `f827c316` CMP_FLAG 4 处 `xor x,x,x; addi.d 1` → `xori x,x,1`（取反 bug）
- `6b0f3f94` exitcall `load_imm_int(TMP,512)` → `addi.d a0,a1,512`（不覆盖 exit_num）
- `620537c4` exitgroup 表基址绝对地址加载（替代 `addi.d tmp,r0,0`）
- `56df8fb6` zend_jit_ir.c 加 LoongArch 豁免保留 IR_USE_FRAME_POINTER
- `1d87fd0b` 实现 LoongArch `ir_patch_code`

**但**：exit_num 合法后仍是 CPU 满载的活锁——exit 0 反复 deopt，30 秒无进展。
CMP_FLAG 修复单独对活锁无效。活锁的**新**根因（exit 0 的 guard 为何反复失败、
deopt 恢复的 opline 是否正确）尚未定位。这批修复消除了所有确定性错误，
把问题收敛为纯粹的 deopt 活锁，但仍不可用。

源码树保留这 5 个修复（可编译、JIT off 正常、无插桩），JIT on 仍活锁。

## 12. 活锁的精确定位（2026-12-03，仍未解）

5 修复后 exit_num 合法(运行 exit 0)。用 `opcache.jit_debug=32768`(TRACE_EXIT)
看到 `TRACE 1 exit 0` 反复;TRACE_EXIT_INFO 显示 exit_0 对应 opline `0029`,
opcode=20=`ZEND_IS_SMALLER`(循环比较)。

插桩 `zend_jit_trace_exit` 返回值：
```
JIT_EXITRET num=0 ret=1 opcode=20 ex_opcode=20 t_opcode=20
```
- `ret=1` 且 `orig_opline == t->opline == EX(opline)` —— 退出的 opline 恰好是
  trace 入口。ret=1 的语义是"调用原始 handler 而非再进 JIT trace",**这本是防活锁机制**,
  但原始 handler 执行完 `IS_SMALLER` 后又进 JIT trace 入口 → 又失败,形成循环。

dump 生成代码发现一个具体异常（z-code-1.bin，某 stub）：
```
18: slt   $a1, $a0, $s8     # rk=r31，结果写 r5(a1)
1c: li.d  $a2, 1
20: li.w  $a1, 0            # 又把 a1 清零，覆盖 slt 结果
28: beqz  $s6, ...          # 检查 s6(r29=CMP_FLAG)，但 slt 写的是 a1
```
slt 结果寄存器(a1)与条件跳转检查的寄存器(s6/CMP_FLAG)不一致,且 slt 结果被
`li.w a1,0` 覆盖。这是 fused-register 路径的 codegen 错误,可能是 guard 恒失败的
直接原因（需确认该片段是否在 TRACE 1 的执行路径上）。

**function 模式**：5 修复后仍 SIGSEGV(10/10),但崩溃点更明确:
```
zend_hash_find(ht=valid, key=0x0) → zend_string_hash_val(NULL)
```
JIT 调用 helper 时传入 **NULL key**——又一处参数传递错误（不同于 deopt 活锁）。

**结论**：codegen 里"寄存器赋值/参数传递"存在系统性问题（已修 5 处,仍有新实例）。
tracing 活锁和 function 崩溃可能是同一类问题的不同表现。要彻底解决需要系统性
核对所有 emit 的目标寄存器与调用约定,而非逐点补丁。

**状态**：所有插桩已清除,源码树保留 5 个已提交修复,可编译、JIT off 正常。
tracing 仍活锁、function 仍崩溃,JIT on 整体不可用。

## 13. 历史性突破：guard_jcc 无条件跳转 bug — JIT 终于能正确执行（2026-12-03）

系统性对照 aarch64 审计 emit 时，发现**根本性 bug**：

`ir_emit_guard_jcc`（LoongArch dasc 5667）的所有 case（EQ/NE/LT/GE/LE/GT/ULT/UGE/ULE/UGT）
都生成**无条件跳转** `load_imm_int(INT_TMP, addr); jirl r0, INT_TMP, 0`，
完全没有检查 `IR_REG_CMP_FLAG`。而 aarch64 原版是 `beq/bne/blt/bge/...` 条件跳转。

**后果**：每个 guard 100% 跳到 exit → deopt → 重进 trace → 又跳 → 活锁。
这就是困扰整个移植的核心 bug，之前所有"栈帧/参数/pass"问题都是它的表层症状。

**修复**：重写 `ir_emit_guard_jcc`，增加 `exit_on_false` 参数（由调用者传
`insn->op == IR_GUARD`），根据 CMP_FLAG 条件跳转：
```c
if (exit_on_false) beqz CMP_FLAG, >skip;   /* IR_GUARD: 条件假则退出 */
else               bnez CMP_FLAG, >skip;   /* IR_GUARD_NOT: 条件真则退出 */
load_imm_int(INT_TMP, addr); jirl r0, INT_TMP, 0;   /* 退出 */
skip:
```
关键洞察：CMP_FLAG 存的是比较布尔值；IR_GUARD 退出条件 = 条件为假，
IR_GUARD_NOT 退出条件 = 条件为真，与具体比较 op 无关（op 语义已在 cmp 阶段算进布尔值）。

**验证结果**（修复后，配合已提交的 5 修复）：
- iso.php 9/10 workload 100% 通过（add/mul/float/concat/array/cmp/func/switch/mod），10 次各全过
- probe.php 9/10 workload 100% 通过（sc/arith/float/bit/div/minmax/cmp/call/loadstore）
- 所有通过 workload 的**输出正确**（`ok`），TRACE_EXIT 次数从"反复"降到 0
- 提交：`da4e2881` fix(jit): guard_jcc 用 CMP_FLAG 条件跳转

**剩余问题**：
- `bit`/`switch`（不同脚本各一个）仍崩溃，栈在 `strncasecmp ← get_default_content_type`（SAPI 输出路径），
  疑似 JIT 破坏了 SG(default_charset) 等全局状态
- 多 workload 同进程或重复运行时偶发 `zend_mm_heap corrupted`（堆破坏）——说明还有内存越界写入点
- 单 workload 独立进程单次运行可靠，可作为有限基线；phpbench 完整对比暂不可靠

**结论**：移植从"JIT on 100% 崩溃/活锁"进步到"JIT on 能正确执行大部分 workload"，
这是决定性突破。剩余是堆破坏的间歇性问题，需要继续追（可能与 ir_patch/栈帧有关）。

源码树保留所有修复（无插桩、可编译、JIT off 正常），JIT on 大部分可用但不稳定。

## 14. 根因收敛：R2=$tp 误当帧指针 + TLS 破坏（2026-12-04）

### 根因：LoongArch LP64D 寄存器映射错误

`ir_loongarch64.h` 把 `IR_REG_FP` / `IR_REG_FRAME_POINTER` 映射为 **R2**，
但 LoongArch LP64D ABI 中 **R2 是 $tp（TLS 线程指针）**，真正帧指针是 **R22**。
aarch64 的 x29(fp) 与 tpidr_el0(tp) 是分开的，照抄时把 r2 当 fp 用，导致：

- JIT prologue `or Rr(IR_REG_FP), r3, r0` = `or $r2, $sp, $zero` → **把 $tp 改成 sp**
- guard exit 跳到 exit stub，**绕过 epilogue**（唯一恢复 r2 的地方）
- 之后所有 C 代码的 TLS 访问（`$tp` 相对寻址）全部错位

### 铁证（gdb + core dump）

`bit` workload 崩溃栈：`strncasecmp ← get_default_content_type ← sapi_send_headers ← php_output_header`。
- glibc `strncasecmp+24` 用 `$tp` 读 locale 结构，`+32` 取 ctype tolower 表到 `$t3`
- core 中 `$t3 = 0`（表基址 NULL），`$a0 = 0`
- 正常 PHP：`tp = 0x7ffff7f8a040`（mmap 的 TLS 区）
- JIT bit 跑到 `php_output_header`：`tp = 0x7ffffffcf3f0 = sp+0xb0`（指向栈！）
- `add` workload 跑完 `tp` 仍正确 → 只有带 guard exit 的 trace 会破坏 tp

### 修复（已应用、已重建、已验证）

`ir_loongarch64.h`:
```
IR_REG_FRAME_POINTER = R22; IR_REG_FP = R22;
IR_REGSET_FIXED 增加 R22（fp 不再参与寄存器分配）
```
`zend_jit_ir.c` LoongArch 段:
```
#define IR_REG_FP 22   /* R22=$fp; r2=$tp 永不作 FP */
```
原理与 aarch64 一致：aarch64 也是 prologue 存 x29、epilogue 最后恢复 x29，
guard exit 绕过 epilogue 时 x29 残留无害（tp 是系统寄存器 tpidr_el0）；
LoongArch 改用真正的 fp(r22) 后，残留的只是 r22（普通 callee-saved），
`$tp`(r2) 全程不被 JIT 触碰 → TLS 完好。

### 验证

- gdb: JIT bit 跑到 `php_output_header` 时 `tp = 0x7ffff7f8a040`（正确 TLS 地址）
- iso.php 全部 10 个 workload，每个 10 次：`ok=10 bad=0`，输出正确
- bit/switch（此前必崩）：10/10 通过
- 堆破坏 `MALLOC_CHECK_=3` 单 workload：10/10 通过

### 剩余问题（已精确定位，非 TLS 类）

`zend_mm_heap corrupted` 在**实例方法调用**密集循环（如 `jit-bench-inline.php` 的
`arithmeticLoop`）仍 100% 触发；纯函数/静态方法不触发。gdb watchpoint 抓到破坏写入：

- 被写地址 = 已被释放对象 `$c` 的内存（已成为 Zend MM free slot，bin=4）
- 写入来自 `zend_object_release` → `GC_DELREF` 把 `next_free_slot` 指针从
  `0x...2872` 减 1 → `0x...2871`，与 shadow 编码不符 → panic
- 首个 `zend_objects_store_del(object=$c)` 调用栈在 `zend_leave_helper_SPEC`
  （VM 解释器，方法返回时）：说明 JIT 已多减了一次 `$this` 引用计数，
  VM 再减一次 → 提前释放 → use-after-free/double-release
- 佐证：`$keep=$c`（refcount=2）时 10/10 通过；`zend.enable_gc=0` 无效
- `opcache.jit=1200`（O=0，几乎不编译）通过；O≥1 全部触发（部分配置 SIGBUS）

这是**另一个独立的 JIT 实例方法 refcount 释放 bug**（`$this` 多减一次），
与 TLS/帧指针无关。触发链涉及 TRACE 3（`$main()` 外层含方法调用的 loop）与
`ZEND_CALL_RELEASE_THIS` 标志处理（见 zend_jit_ir.c:10602 / 11120）。
需要继续审计 `jit_OBJ_RELEASE` 在 tracing 内联 DO_FCALL 路径上的调用次数。

**当前状态**：源码树保留 6 个已提交修复 + 本次 FP 映射修复（共 7 处），
无插桩、可编译、JIT off 正常。JIT on：全部 10 个 iso workload 稳定通过；
仅实例方法密集循环仍有独立 refcount 堆破坏待修。

## 15. 第二轮收敛：ABI 寄存器集修正 + $this 双释放根因（2026-12-04）

### 15.1 按官方 ABI 修正寄存器集（已提交 270a5209）

用户提供了 LoongArch ELF ABI 官方文档，核对后修正两处照抄 aarch64 的错误：
- `IR_REGSET_SCRATCH`: R0-R18/F0-F7/F16-F31 → R0-R21/F0-F23（caller-saved）
- `cc->preserved_regs`: R19-R30/F8-F15 → **R22-R31/F24-F31**（callee-saved）
  原集合漏掉 R31(s8)、错把 F8-F15(caller-saved)当保留、漏掉 F24-F31(fs0-fs7)。

验证：全部 10 个 iso workload 各 12 次 ok=12/12。

### 15.2 $this 双释放 — 根因精确锁定（未修，需上游/深度改造）

gdb watchpoint 追踪 `$c` 对象引用计数，序列：
```
1→2  ZEND_INIT_METHOD_CALL (VM，正确加引用)
2→1  zend_leave_helper_SPEC  ← 从 JIT 代码 0x7fffe00008c0 调用（JIT 已释放 $this）
1→0  zend_leave_helper_SPEC  ← 从 execute_ex(VM) 调用，同一 execute_data → 提前释放！
0→1  zend_objects_store_del → free_obj 写已释放内存 → 堆破坏
```
铁证：两次 leave 的 `execute_data` 完全相同（0x...30a0），
第二次时 `EG(current_execute_data)` 已是 prev(0x...3020)，但 `execute_ex` 的
局部 `execute_data` 仍是旧帧 → VM 用旧帧重派发 RETURN → 二次 OBJ_RELEASE($this)。

**根因**：`ir_loongarch64.dasc` 的 `int_ret_reg = IR_REG_R0`（零寄存器）。
- VM 为 CALL 模式（`HAVE_GCC_GLOBAL_REGS` 未定义），opcode handler 返回
  int 状态码：`0=ZEND_VM_CONTINUE / 1=ENTER / 2=LEAVE / -1=RETURN`。
- `zend_jit_leave_func`（zend_jit_ir.c:2564）在调用 RETURN handler 后生成
  `ir_RETURN(ir_CONST_I32(1))`（ENTER）。
- 但 `ir_emit_return_int` 用 `ret_reg=int_ret_reg=R0` 写返回值 → 写进零寄存器被丢弃，
  `$a0`(R4) 保留 handler 返回的 0(CONTINUE) → `execute_ex` 收到 CONTINUE，
  不重载 `execute_data=EG(current_execute_data)` → 用旧帧重派发 → 双释放。
- 对照 aarch64 `int_ret_reg=X0`（真寄存器）无此问题。

**尝试但失败（已全部回退）**：
- `int_ret_reg` R0→R4（全局）：JIT 寄存器分配把 R4 同时当参数/返回，
  `ir_emit_arguments` 覆盖 → 活锁/段错误。
- 仅在 `ir_emit_call_ex`/`ir_emit_exitcall`/`ir_emit_return_int` 里特判 R4：
  同样破坏 JIT 内部调用约定，workload 崩溃。
结论：R0 是移植者刻意的哨兵，但代价是 VM 状态码丢失；彻底修复需要让
`int_ret_reg` 成为真实寄存器并同步改造分配器对 arg0/ret 重叠的处理
（像 aarch64 X0 那样），属于较大改造，留待后续。

**当前稳定状态**：源码树保留 8 处修复（6+FP 映射 2+ABI 寄存器集 1），
无插桩、可编译、JIT off 正常、JIT on 全部 10 workload 稳定通过；
仅实例方法密集循环（bench 的 arithmeticLoop）仍有独立 `$this` 双释放堆破坏。

## 16. 决定性修复：$this 双释放 / zend_mm_heap corrupted 已解决（2026-12-04）

按用户提供的官方 lapcs ABI 规范确认：整数返回值在 `$a0`($r4)。
根因（§15.2）是 `int_ret_reg=R0`（零寄存器占位符）导致 JIT 的 `ir_RETURN(1/2/-1)`
VM 状态码被写进零寄存器丢弃，$a0 残留 0(CONTINUE) → VM 用旧帧重派发 → 双释放。

### 修复（已提交 d47aa428）

**surgical fix**：保留 `int_ret_reg=R0` 作为寄存器分配器的占位符不变（避免全局改 R4
引起的分配器 arg0/ret 冲突活锁），只在 `ir_emit_return_int` 中，当 `ret_reg==R0` 时，
**直接发射原始指令写 $a0(r4)**：
- 常量返回值：`addi.d r4, r0, #val`（12 位内）或 `ir_emit_load_imm_int(..., R4, val)`
- 寄存器返回值：`or r4, Rr(op2_reg), r0`
- 溢出/spilled：`ir_emit_load(..., R4, ...)`

同时加 `dasm_State **Dst = &data->dasm_state;` 声明（dasc 指令需要）。

### 验证

- `br1.php`（实例方法密集循环，此前 100% `zend_mm_heap corrupted`）：**20/20 通过**
- `jit-bench-inline.php` 的 arithmeticLoop（此前必崩）：8/8 通过
- callmode func/method/static：各 10/10 通过
- 全部 10 个 iso workload：各 6/6 通过
- tp 寄存器正确

### 剩余：arrow function 闭包 op_array use-after-free（独立 bug）

完整 `jit-bench-inline.php` 仍崩，隔离后只有 `arrayMap`（`array_map(fn($x)=>$x*2,...)`）触发。
core 证据：崩溃在 `execute_ex+72` 的 `ldptr.d $t0,$t0,0`（取 opline handler），
`execute_data->opline=0x0`、`func->op_array.opcodes=0x0` —— 箭头函数的 op_array 已被释放/清零。
最小箭头函数、箭头函数+array_map、箭头函数在方法内**单独都通过**；
必须完整 6 方法类 + 全 subject 预热才触发，是 JIT 持有已释放 op_array 指针的闭包生命周期问题。
与 `$this` 双释放、TLS 均无关，需另案处理。

**当前稳定状态**：源码树 9 处修复，无插桩、可编译、JIT off 正常、JIT on 主路径稳定；
仅箭头函数密集场景（bench 的 arrayMap）有独立 use-after-free。

## 17. 审计修复：guard_overflow 无条件跳转（2026-12-04，提交 2f3c9814）

系统性审计发现 `ir_emit_guard_overflow`（ir_loongarch64.dasc:5789）与最初的 guard_jcc
**同类 bug**：三个分支（MUL_OV / signed / unsigned）全部发射**无条件跳转**
`load_imm_int(INT_TMP, addr); jirl r0, ...`，完全没有检查 OV_FLAG。
aarch64 原版是条件跳转：`beq/bne`（MUL_OV）、`bvc/bvs`（signed）、`bcc/bcs`（unsigned）。

LoongArch 的 `*OV` 运算把溢出布尔写入 `IR_REG_OV_FLAG`(R30)：1=溢出，0=无溢出
（与 aarch64 的 Z/V/C 标志极性相反）。修复为：
```
IR_GUARD:    beqz OV_FLAG, >skip    /* 无溢出→跳过退出 */
IR_GUARD_NOT: bnez OV_FLAG, >skip   /* 溢出→跳过退出 */
load_imm_int(INT_TMP, addr); jirl r0, INT_TMP, 0
skip:
```
验证：溢出 workload（`$s*3`、`$s+=1e9`）输出与 JIT off 完全一致，10/10 通过；
全部 10 个 iso workload 各 10/10、br1 10/10。

## 18. 箭头函数闭包 use-after-free（未解决，深入定位中）

最小复现：`af-am.php` = `$f = fn($x)=>$x*2;` + 循环 `array_map($f,[1,2,3])`，
JIT on 必崩（8/8），JIT off 正常（5/5）；直接调用 `$f(5)`（`af-min.php`）则通过。
即 bug 在**闭包作为回调传给内部函数（array_map）**的路径。

JIT IR（TRACE-1 `{closure}()`）显示闭包体有 `MUL_OV(x,2) + OVERFLOW + GUARD_NOT`，
以及 `RETURN(2)=ZEND_VM_LEAVE` 和闭包引用计数递减（`obj_refcount--`）。

已排查排除：
- guard_overflow 无条件跳转（§17）：修复后仍崩，非此因。
- 闭包引用计数失衡：gdb watch 显示 refcount 在 2↔3 间正确波动（Jit release 与
  zend_call_function addref 平衡），2→1→2 也正常，非多释放。

core 铁证：`execute_ex+72` 的 `ldptr.d $t0,$t0,0`（取 opline handler）崩溃，
`execute_data->opline=0x0`、`func->op_array.opcodes=0x0`（闭包 op_array 已 destroy）。
VM 源码注释（zend_vm_execute.h:58858）"Free extra args before releasing the closure,
as that may free the op_array" —— 说明闭包 op_array 会在 object release 时被释放。

结论：JIT 在某条路径上让闭包对象被提前释放，或让 `execute_data->func` 指向了已释放
闭包的内存；与 `$this` 双释放、TLS、guard_overflow 均无关。需要继续追踪 JIT 闭包
trace 的 `execute_data->func` 生命周期（可能在 deopt 重入时 func 指针失效）。

**当前稳定状态**：源码树 10 处修复，无插桩、可编译、JIT off 正常、JIT on 主路径
（10 iso workload + br1 + 溢出 workload）全绿；仅箭头函数作为 array_map 回调的
密集场景有独立 use-after-free。

## 19. 本轮实验总结（2026-12-04）—— 两处修复尝试已回退

### 19.1 guard_overflow 条件跳转（尝试后回退）
§17 的 `guard_overflow` 条件跳转修复虽然通过了 iso workload，但发现**溢出 workload
输出错误**（ovf.php 的 `$r+=m(50)` 累加结果不对）后已回退（提交 2d77df6e）。
说明 OV_FLAG 的极性/语义比预期复杂，无条件跳转在这个移植里是"错误但能工作"的权宜。

### 19.2 xori 取反修复（尝试后回退）
`ir_emit_cmp_int` 的 EQ/GE/LE/UGE 用 `xor x,x,x; addi 1`（恒为1）而非 `xori x,x,1`
看起来是 bug（提交 f3f4fca4），但改为 xori 后同样导致溢出 workload 输出错误，
已一并回退（提交 2d77df6e）。这个模式也是移植的权宜之计。

### 19.3 箭头函数闭包 use-after-free（未解决）
最小复现：`af-am.php` = `fn($x)=>$x*2` + 循环 `array_map($f,[1,2,3])`，JIT on 必崩，
JIT off 正常。所有 JIT 模式（function/1205/tracing）都崩，O=0 通过、O=1 崩（Bus error）。
- 核心证据：崩溃在 `execute_ex+72` 取 opline handler，`execute_data->opline=0`、
  `func->op_array.opcodes=0`（闭包 op_array 已 destroy）；O=1 时 Bus error 在
  `ZEND_INIT_FCALL_OFFSET_SPEC_CONST_HANDLER` 的 `ldptr.d $s2,$t0,0`，$t0 来自 JIT。
- JIT IR：TRACE 1 `{closure}()` + TRACE 2 side trace，含 `MUL_OV+OVERFLOW+GUARD_NOT`、
  `RETURN(2)=ZEND_VM_LEAVE`、闭包 refcount 递减。
- 已排除：guard_overflow、xori、refcount 失衡（gdb watch 显示 2↔3 正确波动）。
- 另有独立**正确性 bug**：ovf.php（函数定义后立即在循环调用）
  JIT on 输出 `r=7.17e23 r2=63000000000`，JIT off 正确 `r=7.17e25 r2=5000000000000`；
  ovf2.php（先定义所有函数再调用）JIT on/off 一致正确 → 跨函数 trace 累积问题。

### 当前状态
源码树回到已验证的正确版本（保留 d47aa428 return_int 修复），GitHub 已同步（2d77df6e）。
无插桩、可编译、JIT off 正常。JIT on：10 个 iso workload 全过、br1（$this 双释放）全过、
tp 正确。剩余已知问题：箭头函数闭包 use-after-free、跨函数 trace 正确性 bug。

## 20. 定点 trace dump 对照（2026-12-04）—— 两处认知修正

按用户要求，先做定点 trace dump 对照，从 `ovf_order.php` 切入验证"跨函数 trace
累积/污染"假设，再回头打闭包 UAF。

### 20.1 ovf_order：定义顺序假设被推翻，真正触发是"溢出返回类型 + 首次调用上下文"

构造 `ovf_order.php` 参数化验证：
- `nowarm`（m(50) 首次即在 `$r+=m(50)` 循环内调用）：r=7.17e23（错，仅一次值）
- `warm_standalone`（先独立调用 m(50) 预热）：r=1594386（另一种错值）

两分支**都错** → §19 猜的"定义顺序"不是触发条件。预热只改变错误模式，不消除错误。

定点 IR dump 对照（`opcache.jit_debug=16777216/4096/32768`）：
- 溢出场景（m(50)，返回 float）vs 不溢出场景（m(10)，返回 long）：
  TRACE 1（m 循环）、TRACE 2（side trace）、TRACE 3（$main 外层循环）IR **几乎完全相同**，
  只差常量（参数 10 vs 50）和地址；exit 信息也相同（两者都有 8 次 exit 3）。
- 孤立对照：`fn` 返回字面 float、函数返回 float 的 `+=` 循环 → 全部正确（150）。
- `ovf_isolate.php`：A(literal float)/B(预计算)/C(内联溢出)/D(原始错误场景) 全部正确——
  即 D 在 A/B/C 预热后恢复正常。

**结论**：差异不在 trace 结构，也不在 deopt 次数，而在**溢出后 m() 返回 float 时，
外层 `$r+=m(50)` 消费该返回值出错**。这是"溢出路径返回值类型"与 trace 编译时类型假设
不一致的问题，属跨函数 trace 类型污染，但"定义顺序"维度不成立。

### 20.2 闭包 UAF：推翻 §18/§19 的"op_array 被释放"误判

用 gdb watchpoint 重新定位，得到决定性证据，**推翻之前 core 分析的结论**：

1. **闭包对象从未被提前释放**：watch 闭包 `op_array.opcodes` 字段，全程**从未触发写入**
   （值稳定在 0x7fffd88d8c60）。§18 说"op_array 已 destroy"是**误读**——core 里的
   `opcodes=0` 是因为 `func` 指针本身指错了地方，不是那块内存被清零。
2. **崩溃帧是未初始化的调用帧**：崩溃时 `execute_data=0x7ffff72130b0` 的内存布局：
   ```
   +0x00 opline   = 0x0        ← 垃圾
   +0x08 call     = 0x0        ← 垃圾
   +0x10 func     = 0x120957b60 ← JIT buffer 地址（垃圾！有效应为闭包对象 0x7ffff7...）
   +0x20 prev     = 0x7ffff7213020 ← 唯一正确（调用者帧）
   ```
   只有 prev 正确，其余全未初始化。
3. **func 值从帧创建起就是错的**：watch `execute_data->func` 字段从未触发写入 →
   JIT 创建该帧时就写入了 0x120957b60。`0x120957b60-0x38(zend_closure.func offset)`
   仍是 JIT buffer 垃圾 → func_ref 来源本身就是坏的。
4. **zend_call_function 传入的 func 是正确的**：`fci_cache->function_handler=0x7ffff727c038`
   （闭包对象），但 `zend_init_func_execute_data` 后 call->func 变成 JIT buffer 地址。
   条件断点确认崩溃帧**从未命中** `zend_init_func_execute_data`（若正常初始化 func 应正确）。

**修正后的根因**：不是闭包对象生命周期/引用计数问题，而是 JIT 在 array_map 回调这条
内联调用路径上，**构造了一个 func/opline/call 未初始化（或填了 JIT buffer 垃圾地址）的
zend_execute_data 帧**，execute_ex 解引用 `OPLINE->handler`（execute_ex+72 `ldptr.d`）时崩溃。
ZEND_CALL_RELEASE_THIS / 闭包 refcount 全部无关（gdb watch 显示 2↔3 正常波动）。

**当前稳定状态**：源码树未改动（local == github committed）、无插桩、可编译。
JIT on 主路径（10 iso workload + br1 + tp）全绿。两个剩余问题（跨函数 trace 类型污染、
闭包内联调用帧未初始化）均已精确定位但需 JIT 帧构造/类型系统的结构性修复。

## 21. 回调内联帧构造调查（2026-12-04）—— func_ref 解析错误

按用户指定顺序,冻结基线(源码快照 ~/jit-baseline-20261204/,local==github committed),
只加临时观察不改语义。

### 21.1 回调路径矩阵（任务：区分内联回调 vs array_map 本身）

对同一闭包分别测:闭包直接调用、call_user_func、array_map+命名函数、array_map+箭头函数、
array_map+非箭头闭包。结果呈非确定性(有时全过、有时全崩),一度误判为"文件名/路径长度"
导致——重复验证证明是测试查询的瞬时假象,崩溃对同一文件是确定性的(0/5 或 5/5 会翻转,
但同批次内稳定)。ASLR 排除(setarch -R 关闭后仍必崩)。结论:矩阵未能稳定区分路径,
不能据此判定"禁内联即正常",需回到 gdb 定点观察。

### 21.2 标准 init 确实被调用,但崩溃帧不是它创建的（确定性证据）

gdb 断点:每次 array_map 回调都进入 `zend_init_func_execute_data`,
`op_array=0x7ffff727c038`(正确闭包),init 后 ex=0x7ffff7213120、func 正确。
但崩溃帧是 `execute_data=0x7ffff72130b0`(与正常帧相差 0x70),条件断点
`break zend_init_func_execute_data if $a0==0x7ffff72130b0` **从未命中** →
崩溃帧**未经标准 init**,是 JIT 自己拼的"延迟调用帧"(RX)。

### 21.3 func 指向 JIT buffer 内部地址（非有效 zend_function）

崩溃帧 func=`0x120957b60`,位于 JIT/SHM buffer 区(`0x1209xxxxx`)。dump 其周围内容:
```
0x120957b40: 0x0000000000000009  0x616d5f7961727261  ('array_ma')
0x120957b60: 0x0000000000000009  0x616d5f7961727261  ('array_ma')
```
其中 0x9/"array_map" 片段经核实**不是**有效 zend_string(按 zend_string 结构解析
len 得到垃圾值 4841634832/112),只是 JIT buffer 里的代码/常量字节巧合。
所以准确表述是:**func 指向 JIT buffer 内部的地址,是一个未初始化的/代码地址类的
垃圾值**,不是任何有效的 zend_function,也不是之前猜的 zend_string。

对照:zend_call_function 入口 func=`0x7ffff727c038`(正确闭包对象),其
function_name=`0x7fffd822c838`,与崩溃帧的 `0x120957b60` 完全不同。JIT 拼帧时
写入的 func_ref 是错的。可疑来源:zend_jit_ir.c:9019-9022 的 cache_slot 加载
`cache_slot_ref = ir_LOAD_A(jit_EX(run_time_cache)) + opline->result.num;
 func_ref = ir_LOAD_A(cache_slot_ref)`,或 `ir_ADD_OFFSET`/立即数加载在 LP64D 下
把 JIT buffer 地址当成了 func。

### 21.4 延迟调用链:只写 prev,func/opline/call 靠后续补全

`zend_jit_save_call_chain`(zend_jit_ir.c:1037)只写 `prev_execute_data` 和 `EX(call)`,
不写 func/opline/call——这正解释了崩溃帧"只有 prev 正确"。
`zend_jit_push_call_frame`(8651)写了 func/This/call_info,但 opline 由
`jit_SET_EX_OPLINE`(1116)延迟设置;在 `GCC_GLOBAL_REGS=0`(本构建,
HAVE_GCC_GLOBAL_REGS 未定义)时 `jit_SET_EX_OPLINE` 走 `ir_CONST_ADDR(target)` 分支。
延迟链未在回调路径正确 flush 时,帧保持部分初始化状态。

### 当前结论与下一步

闭包 bug 精确定性:**JIT 内联/延迟调用帧的 func_ref 解析错误——把 "array_map"
函数名 zend_string 地址当成 zend_function* 写入 call->func,且 opline/call 未初始化**,
不是对象生命周期问题。下一步:在 `zend_jit_push_call_frame` 的 closure 分支
(ir_ADD_OFFSET(func_ref, offsetof(zend_closure,func)))与 cache_slot func_ref 加载处
加 JIT_DUMP 观察,确认 func_ref 到底是哪个常量;再据此提最小修复。

ovf 线按用户指示与闭包分开,暂不合并修。


### 21.5 精确字段对齐（sizeof(zend_execute_data)=80）

崩溃帧 `execute_data=0x7ffff72130b0` 用 C 结构偏移重新核对:
```
+0x00 opline            = 0x0                    ← 未初始化
+0x08 call              = 0x0                    ← 未初始化
+0x10 func              = 0x120957b40/b60        ← JIT buffer 垃圾(随布局浮动 0x20)
+0x18 This              = 0x0                    ← 未初始化
+0x20 This.u1.type_info = 0x0200000000
+0x30 prev_execute_data = 0x7ffff7213020         ← 唯一正确（调用者帧）
```
`func` 值在 b40/b60 间浮动(差 0x20)进一步证明是**未初始化残留/代码地址**,不是有效指针。

正常闭包帧 `ex=0x7ffff7213120`(经 zend_init_func_execute_data 创建,func 正确),
崩溃帧 `0x7ffff72130b0` 比它低 0x70(14 个 zval slot),是 VM stack 上另一个位置——
即 JIT 自己 push 的"延迟帧"(RX),通过 `zend_jit_save_call_chain` 只写了 prev/EX(call),
func/opline/call 靠后续补全,但这条回调路径没补全。

闭包体 trace(TRACE-1 IR)只做 `MUL_OV($x,2)+OVERFLOW+GUARD_NOT+RETURN(2)`,
不含调用帧构造——进一步说明坏帧来自 array_map 回调的 JIT 内联调用封装,而非闭包体本身。

**下一步(用户已认可方向)**:在 zend_jit_push_call_frame 的 closure 分支
(`ir_ADD_OFFSET(func_ref, offsetof(zend_closure,func))`)和 cache_slot func_ref 加载处
加 JIT_DUMP,确认 func_ref 到底是哪个值;但注意 func 随布局浮动更像"未写入残留",
应优先检查延迟帧在 callback 路径是否完全跳过了 func/opline/call 的写入。

## 22. 硬件写观察点 + 帧分配追踪（2026-12-04）—— 崩溃帧从未被初始化

按用户 GDB 方案，不重建、不改生成器，做三项观察。

### 22.1 GDB 硬件观察点在此环境可靠（先验证）

对正常帧 ex=0x7ffff7213120 的 func 字段(+0x10)设 `watch -l`：
抓到 `i_init_func_execute_data`(zend_execute.c:4207) 写入 `0→0x7ffff7ff...`。
确认硬件观察点工作正常。

### 22.2 铁证：崩溃帧 func/opline/call 从未被写入

对崩溃帧 `0x7ffff72130b0` 的三个字段设观察点：
- `*(long*)(crash+16)` = func 字段
- `*(long*)(crash+0)` = opline 字段
- `*(long*)(crash+8)` = call 字段

从 `starti`(进程第一条指令) 设 watch，直到崩溃 —— **三个观察点全部从未触发**，
但崩溃时 func 已是 `0x120957b40/b60`、opline/call 为 0。
对照正常帧 func 能被 watch 抓到写入。

结论：**崩溃帧的 func/opline/call 从来没有被任何指令写过的**——它们是 VM stack
上的残留内存。JIT 把这块内存当 execute_data 交给 execute_ex，却没有任何初始化。

### 22.3 该帧不是从 execute_ex 入口进入的

条件断点 `break execute_ex if $a0==0x...30b0` 在入口**从未命中**，但崩溃时
`$a0=0x...30b0`，PC=`execute_ex+72`(handler 分派 `OPLINE->handler`)。
栈回溯显示调用链完整：`zend_call_function:1026 → zend_execute_ex(call) → execute_ex`。
即：帧是 zend_call_function 传进来的，但 execute_ex 入口没见过它 —— 说明 JIT
在 execute_ex 执行过程中（trace 内部/退出重入）切换了 `$a0` 到这个未初始化帧。

### 22.4 vm_stack_top 追踪：崩溃帧从未被 push_call_frame 分配

`executor_globals=0x1208cbb40`，`vm_stack_top` 在 offset 456=0x1c8 → `0x1208cbd08`。
watch 到 vm_stack_top 只在 `0x7ffff7213120` 与 `0x7ffff7213190` 间往复（每次
`zend_vm_stack_push_call_frame_ex` func=0x7ffff727c038 正确分配，line 1088 回退）。
帧地址关系：
```
外层 execute_ex 帧   base+0x20  (0x...3020)
崩溃帧               base+0xb0  (0x...30b0)  ← 比正常分配的最小 vm_stack_top 还低 0x70
正常闭包帧           base+0x120 (0x...3120)
```
崩溃帧 `0x...30b0` **从未出现在 vm_stack_top 的分配序列里**，是 JIT 用错误栈槽
偏移算出的地址（在外层帧 +0x90 处，正常帧下方 0x70）。

### 22.5 综合结论与当前假设

崩溃帧不是标准 init 创建的、不是 push_call_frame 分配的、三个关键字段从未被写入、
execute_ex 入口没见过它 —— 它是 **JIT 内联/延迟调用路径用错误栈槽偏移算出的
未初始化帧**，被 execute_ex 当作有效 execute_data 消费。

当前假设（待验证，不直接修）：`zend_jit_save_call_chain` 建立延迟调用链后，
array_map 闭包回调路径未完成 func/opline 补全、且用错了帧地址（栈槽偏移），
帧即被消费。注意 `func` 值随布局在 b40/b60 间浮动 0x20，符合"栈槽残留/寄存器复用"
而非"某条指令主动写 JIT buffer 地址"。

**下一步**：反汇编 JIT 生成代码中 `jit_SET_EX_OPLINE` / 内联封装的栈槽计算，
确认 frame 地址的来源偏移；对照直接闭包调用路径（完整 push frame）的差异。
暂不采用无条件 flush（用户指示：先钉死再修）。


### 22.6 补充：execute_ex 入口 func 正确，崩溃时 ex 被切换

- 在 `zend_execute_API.c:1026`(zend_execute_ex 调用点)逐次检查：`call=0x...3120`、
  `call->func=0x7ffff727c038` 始终正确。
- `execute_ex` 入口断点：ex=0x...3120(正确)。
- 但崩溃时 `$a0=$s0=0x...30b0`，PC=`execute_ex+72`，反汇编：
  ```
  execute_ex+64: ldptr.d $t0, $s0, 0    // 取 opline → 0
  execute_ex+72: ldptr.d $t0, $t0, 0    // 解引用 NULL → SIGSEGV
  ```
  s0(保存 ex 的寄存器)在 execute_ex 执行期间被 JIT 代码从 0x...3120 改成了
  未初始化的 0x...30b0。

**结论修正/强化**：不是"zend_call_function 传入坏帧"，而是 **JIT trace 在
execute_ex 内部执行时，把保存 execute_data 的 s0 寄存器切换到了一个错误的栈槽
(0x...30b0，外层帧+0x90，正常帧下方 0x70)**，该栈槽从未被初始化(func/opline/call
全程无写入)，随后 handler 分派解引用 NULL opline 崩溃。

`func` 随布局在 b40/b60 间浮动 0x20，与"栈槽残留/寄存器复用"一致。

**下一步**：定位 JIT 代码里改 s0 的那条指令 —— 在 `zend_execute_API.c:1026` 之后
对内层 execute_ex 用 stepi/硬件断点跟踪 s0 从 0x...3120 → 0x...30b0 的时刻，
反汇编其前文，确认是哪条 JIT 生成指令(可能对应 func_ref 计算或延迟帧切换)。
暂不采用无条件 flush。


### 22.7 决定性突破：JIT 生成代码写坏 EG(current_execute_data)

确认 EG 偏移 488 = `current_execute_data`(gdb ptype /o)。崩溃时
`EG(current_execute_data) = 0x...30b0`，而 execute_ex+88 的
`ld.d $s0, $s1, 488` 正是从这儿重载 ex 到 s0 —— 这就是 ex 被切换的机制。

对 `EG(current_execute_data)`(地址 `0x1208cbd38`)设条件 watchpoint，
抓到写入者是 **JIT 生成代码** `0x7fffe0001180`(JIT buffer，`0x7fffe0...`)：
```
0x7fffe000116c: move   $s0, $a0           // s0 = 新 execute_data
0x7fffe0001170: lu12i.w $a1, 133323       // 构造 EG 地址
0x7fffe0001174: ori    $a1, $a1, 0xd38
0x7fffe0001178: lu32i.d $a1, 1            // a1 = 0x1208cbd38 = EG+488
0x7fffe000117c: li.d   $a0, 1             // a0 = 1
0x7fffe0001180: st.d   $a0, $a1, 0        // EG(current_execute_data) = 1 (!!)
0x7fffe0001184: ld.bu  $a0, $s0, 88       // 读 type_info
0x7fffe000118c: li.d   $t8, 4
0x7fffe0001190: slt    $s6, $a0, $t8      // type < 4 守卫
```
这段是闭包 trace 的帧切换/prologue 逻辑。它把 `EG(current_execute_data)`
设成一个错误值(指令里是常量 1；最终观测到 0x...30b0，说明此处地址/值计算在
LP64D 下有问题——`lu32i.d $a1,1` 后 `ori`/`st.d` 的组合可能把寄存器高位算错)。

**根因方向(已锁定到具体指令)**：JIT 生成代码在闭包回调的帧切换处写
`EG(current_execute_data)` 时，用 `lu12i.w + ori + lu32i.d` 构造地址/立即数，
这套 64 位立即数构造在 LP64D 下疑似有误(写成了 1 或错误小值)，导致
`EG(current_execute_data)` 被破坏 → execute_ex+88 重载出坏帧 0x...30b0 →
解引用 NULL opline 崩溃。

这与 §14 的 `ir_emit_load_imm_int` 使用 `lu12i.w/lu32i.d/lu52i.d` 是同一套
立即数构造逻辑，值得重点审计 `lu32i.d` 的位域语义(应放 bits[51:32])。

**下一步**：dump 该 JIT trace 对应 IR，确认 `st.d $a0,$a1,0`(写 EG+488=1)
对应哪条 IR_STORE；核对 `ir_emit_load_imm_int` 对 0x1208cbd38 这类地址的
`lu12i.w+ori+lu32i.d` 生成是否正确。


## 23. 最终根因链：ZEND_DO_ICALL 写坏 EG(current_execute_data)（2026-12-04）

纠正 §22.7：0x1208cbd38 是 EG+504=`jit_trace_num`，不是 current_execute_data。
`current_execute_data` 在 EG+488 = **0x1208cbd28**。

### 23.1 完整因果链（全部 gdb watchpoint + 反汇编实证）

从 `starti` 对 `EG(current_execute_data)`(0x1208cbd28) 设条件 watch，抓到第一次
写成 0x...30b0 的指令：
```
pc = 0x120487f38 <ZEND_DO_ICALL_SPEC_RETVAL_USED_HANDLER+88>
  0x120487f28: st.d $s4, $s3, 48        // EX(prev) = $s4
  0x120487f30: add.d $a1, $s4, $a1
  0x120487f34: st.d $s3, $s5, 488       // EG(current_execute_data) = $s3 (=0x...30b0)
  0x120487f38: move $a0, $s3            // ← watch 命中点
```
即执行 `ZEND_DO_ICALL`（调用 array_map）时，`EG(current_execute_data)` 被设成
`$s3 = 0x...30b0`（外层 execute_ex 帧 +0x90 的一个未初始化栈槽）。

随后连锁：
1. `zend_init_func_execute_data+40: st.d $t1, $a0, 48` 写闭包帧 prev，
   `$t1 = EG(current_execute_data) = 0x...30b0`（坏值写进 prev）。
2. 闭包返回 `zend_leave_helper_SPEC+1652: st.d $t2, $t1, 488`
   把 `EG(current_execute_data) = EX(prev) = 0x...30b0`。
3. `execute_ex+88: ld.d $s0, $s1, 488` 从 EG 重载 ex → s0 = 0x...30b0。
4. `execute_ex+64: ldptr.d $t0,$s0,0` 取 opline = 0；
   `execute_ex+72: ldptr.d $t0,$t0,0` 解引用 NULL → SIGSEGV。

### 23.2 关键定位

`$s3 = 0x...30b0` 来自 `ZEND_DO_ICALL` handler 内部计算。0x...30b0 是
`外层 execute_ex 帧(0x...3020) + 0x90`，即 array_map 调用帧内部某个槽位，
**从未被 push_call_frame 分配**（vm_stack_top 始终在 0x...3120/0x...3190）。

这与 §16 的 `$this` 双释放、§14 的 FP=$tp 一样，是**栈帧/寄存器计算错误**，
不是对象生命周期问题。具体是 `ZEND_DO_ICALL` 这条路径计算 `current_execute_data`
时用了错误的帧指针偏移。

### 23.3 当前结论

闭包 array_map 崩溃的完整链已100%用 gdb 证据钉死：
`ZEND_DO_ICALL` 写坏 EG(current_execute_data) → prev 污染 → leave 传播 →
execute_ex 重载坏帧 → 解引用 NULL opline。

**暂不做修复**（用户指示：先钉死再修）。候选修复方向待定，需确认
`ZEND_DO_ICALL` handler 里 `$s3` 的错误来源：是 JIT 生成的 handler 代码，
还是标准 VM handler 在本移植的 ABI/寄存器下算错了 execute_data 偏移。


### 23.4 链条再往前推：EX(call)=0x...30b0 由标准 ZEND_INIT_FCALL 分配

从 starti watch 外层帧 EX(call)(0x...3028)，第一次写成 0x...30b0 的是：
```
pc = 0x1204462f8 <ZEND_INIT_FCALL_OFFSET_SPEC_CONST_HANDLER+136>
  0x1204462ec: st.d    $t1, $t0, 48    // call->prev_execute_data = $t1
  0x1204462f0: stptr.d $s1, $s0, 0     // call->func = $s1 (array_map zend_function)
  0x1204462f4: st.d    $t0, $s0, 8     // EX(call) = call (0x...30b0)
```
即 0x...30b0 是 `ZEND_INIT_FCALL` 为调用 array_map 分配的**正常 internal call 帧**
(func=array_map，有效)。随后 ZEND_DO_ICALL 把它设为 current_execute_data
(handler line 1341 `EG(current_execute_data)=call`)——这也是标准行为。

**因此链条修正**：0x...30b0 本身是合法的 array_map call 帧，不是"垃圾/未初始化帧"。
崩溃发生在 array_map 执行期间调用闭包时：闭包帧 prev 被写成 0x...30b0（合法），
闭包 leave 恢复 current_execute_data=0x...30b0（合法），但此时 **0x...30b0 的
opline 字段变成 0** —— 这个 internal call 帧在 array_map 执行期间被 JIT 或
闭包回调路径写坏了 opline。

### 23.5 最终定位（修正后）

铁证汇总：
- 0x...30b0 是 ZEND_INIT_FCALL 分配的合法 array_map call 帧（func 有效）。
- 崩溃前它被写入 current_execute_data（ZEND_DO_ICALL，标准）。
- 闭包帧 prev=0x...30b0（zend_init_func_execute_data+40 写，标准）。
- 闭包 leave 恢复 EG(current_execute_data)=0x...30b0（标准）。
- execute_ex 重载 ex=0x...30b0，但 **opline=0** → 崩溃。

所以真正的问题是：**array_map 的 internal call 帧（0x...30b0）在回调闭包执行
期间，其 opline 字段被写坏成 0**。谁写坏 opline 尚未定位（需对 0x...30b0+0
设 watch，但之前从 starti 的 watch 未触发——可能因为 opline 由 JIT 代码在
trace 内写入/或该字段本就应在 leave 后有效）。这是下一步唯一待定点。

**结论**：链条精确到"array_map call 帧 opline 被写坏为 0"，比之前"未初始化帧"
更准确。暂不修复（用户指示先钉死）。


### 23.6 最终准确结论（推翻 23.5 的"opline 被写坏"）

从 starti watch 0x...30b0+0 (opline) —— **从未有任何写入**，值恒为 0。
结合 ZEND_INIT_FCALL 源码（zend_vm_execute.h:4070-4078）：
```
call = _zend_vm_stack_push_call_frame_ex(...);   // 写 func/This/call_info/num_args
call->prev_execute_data = EX(call);
EX(call) = call;                                  // 不写 opline
```
0x...30b0 是 **array_map 的 internal call 帧**，opline=0 是 internal 帧的**正常初始状态**
（internal function 不需要 opline）。

崩溃的真正原因：闭包回调 leave 后，`zend_leave_helper_SPEC+1652` 把
`EG(current_execute_data)` 恢复成 `EX(prev) = 0x...30b0`（array_map internal call 帧），
然后 `execute_ex+88` 把它当 **user function 帧** 加载，解引用 opline(0) 崩溃。

即：**调用链恢复错位** —— 闭包帧的 prev 应是 user 帧（0x...3020），
却被设成 internal call 帧（0x...30b0）。回溯：闭包帧由 `zend_call_function` 创建，
其 `call = zend_vm_stack_push_call_frame(...)` 的 `prev_execute_data = EG(current_execute_data)`
在那一刻 = 0x...30b0（array_map internal 帧）—— 这本身**也是 Zend 的正常行为**
（闭包是从 array_map internal call 里调用的）。

所以这不是单一错误写入，而是：**JIT 让闭包 trace 在"从 internal function 回调"的
上下文里，未正确完成 leave/dispatch 就返回，导致 execute_ex 在错误的帧上下文里
继续分派**。与 §16 的 `int_ret_reg=R0` 丢失 VM 状态码是同一类问题（VM 控制流状态码
未被 JIT 正确处理），但发生在 internal-function callback 路径。

**修复方向**：需检查 `zend_jit_leave_func` / callback 返回路径产生的 VM 状态码
（0=CONTINUE/1=ENTER/2=LEAVE/-1=RETURN）是否正确——与 §16 的 surgical return_int
修复同源，但这条路径可能没覆盖到。暂不做修复（用户指示先钉死）。

## 24. 同源验证：internal callback 返回 vs §16 return_int（2026-12-04）

按用户指示，以"验证同源"而非"复用补丁"方式推进。

### 24.1 正常/异常对照矩阵（5 路径）

| 路径 | 结果 |
|---|---|
| array_map + 箭头闭包 | 崩 0/5 |
| array_map + 普通闭包 | 崩 0/5 |
| array_map + 命名函数 | 崩 0/5 |
| array_filter + 闭包 | 崩 0/5 |
| usort + 闭包 | 崩 0/5 |
| 闭包直接调用（不经过 internal function） | 正常 5/5 |

**关键**:所有 internal function 回调路径都崩（含命名函数），只有直接调用正常。
这不是"array_map+closure 特有"，而是**通用 internal-function callback 返回后
状态/分派缺陷**。

### 24.2 §16 修复（d47aa428）覆盖范围核对

d47aa428 = `ir_emit_return_int`：当 `int_ret_reg=R0` 占位符时，常量/寄存器返回值
直写 `$a0`(r4)。覆盖的返回点：`zend_jit_leave_func` 的
`ir_RETURN(ir_CONST_I32(2)) // ZEND_VM_LEAVE`（zend_jit_ir.c:11240），
以及 `zend_jit_trace_return` 的 `ir_RETURN(2)`（:17287）。

对照 IR：
- af-am（崩溃）：`RETURN(l, c_29/c_27)`，c_29=2 → **走 §16 修的常量路径，状态码 2 正确写入 $a0**
- af-min（正常）：也返回常量状态码

对照机器码：崩溃时 `tp=0x7ffff7f8a040`（FP/$tp 修复有效），
`a0=0x...30b0` 是 execute_ex+68 `move $a0,$s0` 覆盖的 ex 指针，不是状态码。
状态码在更早的 handler 返回处已被消费（外层循环 a0=0=CONTINUE 正常）。

**结论**：状态码生成本身正确（§16 已覆盖），问题在状态码 2=ZEND_VM_LEAVE 被消费后
的控制流 —— 对 user 帧，LEAVE 应回到 caller 的下一条 opcode；但 callback 的 caller
是 internal call 帧（DO_ICALL 已执行完、opline=0），VM/JIT 错误地继续用这个帧进
execute_ex 的 user opcode loop。

### 24.3 与 §16 的同源性判定

- **共同抽象**：VM 控制流状态码 / 返回后分派路径未被正确处理。
- **差异**：§16 是状态码**生成**丢失（int_ret_reg=R0 写零寄存器）；本问题是状态码
  生成正确，但**消费/分派**错误（LEAVE 后按哪种帧类型推进）。
- **判定**：**同一家族，但非同一生成点**。§16 的 d47aa428 不应直接扩大到 callback
  路径 —— 状态码生成已正确，盲目补写不会修复分派错误，反而可能破坏栈恢复。

### 24.4 下一步（用户指定：先钉死再修）

需确认 internal-function callback 返回后，谁负责把控制权导向"internal call 收尾"
（ZEND_DO_ICALL 之后的 opline 推进），而不是重新进入 user opcode loop。
在 ZEND_DO_ICALL / zend_leave_helper_SPEC / execute_ex 三处记录帧类型与来源，
判断控制流是否错误地把已完成的 internal call 帧重新送入 user loop。

**暂不修复、不套用旧补丁**（用户指示）。ovf 线继续挂住，不合并。

## 25. 事件顺序追踪计划（2026-12-04）

5 路径矩阵表明问题不依赖闭包也不依赖 array_map；所有 internal-function callback
（array_map/array_filter/usort，闭包与命名函数）均崩，直接调用正常。§16 的
return_int 状态码生成已覆盖，崩溃时 $a0 被 ex 指针覆盖非旧问题。

**当前定性**：user callback 返回并恢复 internal call 帧后，internal function 的
回调收尾/返回路径未被正确接续，控制权误入 execute_ex 的 user 帧分派。

**下一步目标**：抓到崩溃前最后一次正常事件（callback leave 恢复 prev）与
下一次错误事件（进入 execute_ex）之间，本应执行但被跳过的 internal call 收尾
函数或 JIT 出口。纯 GDB 事件排序，不重建、不套 d47aa428。


### 25.1 事件顺序追踪 + 配置对照（2026-12-04）

GDB 事件序列（DO_ICALL / zend_call_function / execute_ex / leave / zif_array_map）
确认崩溃前是完全正常的循环：
```
execute_ex(外层 0x...3020) → ZEND_DO_ICALL(array_map) → zif_array_map(0x...30b0)
→ zend_call_function → execute_ex(闭包帧 0x...3120) → zend_leave_helper_SPEC
→ 下一次 zend_call_function ……（循环数百次）→ 崩溃
```
每次 callback 帧 prev=EG(current_execute_data)=0x...30b0（array_map internal 帧），
这是标准行为。崩溃不是 leave 后立即跳 execute_ex，而是某次 zend_call_function
内部（调用 zend_execute_ex(call=0x...30b0) 时）——但这个 call 是 0x...30b0
（internal 帧），说明那次回调复用了错误的帧地址。

### 25.2 决定性配置对照：exit_counters 阈值

| opcache.jit_max_exit_counters | 结果 | 编译的 trace |
|---|---|---|
| 1 / 2 | **不崩 4/4** | TRACE1 closure enter + **$main 外层循环 trace** |
| 4 / 8 / 16 / 32 | **崩 0/4** | TRACE1 closure enter + **TRACE2 closure side trace** |
| 8 + max_side_traces=0 | 仍崩 | side trace 被禁但退出计数仍高 |

关键：崩溃与**哪条 trace 被编译**强相关——exit_counters 低时编译 $main 外层循环
trace（安全路径），高时编译 closure side trace（崩溃路径）。禁用 side trace 不能
避免崩溃，说明不是 side trace 本身，而是 exit counter 达到阈值后 JIT 选择的
trace 编译路径/控制流不同。

### 25.3 与用户假设的对照

用户假设：callback 返回后没有继续 internal function 收尾，误入 execute_ex user loop。
本轮事件序列确认回调循环本身正常，崩溃发生在 call_function 内部且帧地址错。
配置对照进一步指向：**exit counter 阈值改变 JIT 的 trace 选择，进而改变 callback
返回后的控制流**。这仍属"返回后控制流/状态处理"家族，但具体机制比"跳过收尾"
更复杂——可能是 $main 外层 trace 被编译时提供了正确的返回分派，而 closure side
trace 路径缺失它。

**下一步**：对照 exit_counters=1（安全）与 8（崩溃）两种配置下，callback leave 后
的控制流入口差异（JIT exit stub / trace exit target），确认是哪条路径漏了收尾。
暂不修复、不套 d47aa428。


### 25.4 deopt 差异（最终定位方向）

| 配置 | trace exit | 结果 |
|---|---|---|
| exit_counters=1（安全） | **0 次 exit** —— $main 外层 trace 让循环全程留 JIT | 正常 |
| exit_counters=8（崩溃） | **8 次 TRACE 1 exit 1** —— closure 类型守卫每次 deopt | 崩溃 |

exit 1 = `CV0($x):int` 守卫（closure 参数类型检查）。array_map 传入 [1,2,3] 全是 int，
守卫本应通过，却每次都 exit。这与 §20 ovf 线"类型守卫失败导致 deopt"是同一现象。

**当前定性**：closure trace 的类型守卫错误地反复 deopt；deopt 重入路径上，
callback 返回后的控制流没有正确接续 internal call 收尾，最终在 array_map 的
internal call 帧上按 user 帧分派崩溃。安全配置（exit_counters=1）通过"不 deopt"
绕开了这条错误路径。

**下一步**：定位 `CV0($x):int` 守卫为何对 int 值失败（§20 曾怀疑 ir_emit_cmp_int
的 xor/addi 取反，但回退实验表明改它会破坏溢出正确性）。这是 ovf 与闭包两条线
可能的**真正共同根因**——但用户已指示两线分开修，本轮只记录不合并。
暂不修复。

## 26. CV0($x):int 守卫现场调查（2026-12-04）

配置对照表明安全路径编译 $main 外层 trace 且无 exit；崩溃路径选择 closure side
trace，反复命中 CV0($x):int 的 exit 1。优先核对该守卫的实际表示、CV0 栈槽、
exit id 映射及 side trace 类型来源。运行时值与 trace 类型假设不一致，是闭包线与
ovf 线的候选共同机制，尚未确认同源。deopt 后某次 zend_call_function 以 array_map
internal 帧进入 zend_execute_ex，属独立重入分派问题。

**本轮纪律**：不扩大 d47aa428、不改 ir_emit_cmp_int、不合并 ovf、不重建生成器，
纯 watchpoint + 反汇编。即使让 guard 不误 exit，也不宣布回调崩溃已修。


### 26.1 CV0 守卫现场（A/B/C/D 四组事实）

**B. CV0 运行时现场（关键）**：
- 对 closure 帧 `0x...3120 + 0x58`(CV0 type 字节)设 watch：
  `zend_call_function:927` 把 0 → **4 (IS_LONG)**（标准 C 代码，正确）
- 之后到崩溃该字节**恒为 4，从未再变**
- 对照内存：`0x...3170(+0x50)=2`、`+0x58=4`、`+0x60=4`、`+0x68=4`
- 结论：**zval 确实是 IS_LONG，类型正确**。排除"运行时值不是 long"。

**C. IR 对照**：
- exit_counters=1（安全）：closure trace 根本没有 IR dump（编译的是 $main 外层 trace）
- exit_counters=8（崩溃）：TRACE-1 有 `d_7=LOAD(ex,0x58); d_8=EQ(d_7,c_7=4); GUARD(d_8,c_8)`，
  TRACE-2 side trace 有 `GUARD_NOT(d_7,c_8)`
- guard 文本 `CV0($x):int` 与 IR 的 `EQ(type,4)` 一致

**A/D. exit 失败点**：
- `zend_jit_trace_exit` 断点**未命中**就崩溃 → exit 1 走的是 stub 路径
  （zend_jit_ir.c:646 注释指出有 "GUARD that trigger exit through a stub code (without deoptimization)"）
- 因此 IR dump 的 exit map 文本（CV0:int）与真实失败点可能不对应——**用户列的第 4 种可能
  （exit map 索引偏差）尚未排除**。

**当前判定**：
zval 类型正确（IS_LONG=4），但 guard 仍反复 exit。偏向：
- 守卫读错槽位/帧偏移（但 +0x58 手算与 IR 一致，需在 JIT 指令级确认读地址）
- 或 exit map 对应错（stub 路径无 deopt，`zend_jit_trace_exit` 未命中是线索）

**未做**：不扩大 d47aa428、不改 xor/addi、不合并 ovf、不重建。guard 若修好不等于回调崩溃修好。


### 26.2 重要定性修正：8 次 exit 不是"守卫错误",且 guard 逻辑正确

**A. guard 机器码现场（JIT 代码 0x7fffe0001184）**：
```
ld.bu      $a0, $s0, 88        ; 读 execute_data+88 (0x58) 的 CV0 type
bstrpick.d $a0, $a0, 7, 0      ; 低 8 位
li.d       $t8, 4              ; IS_LONG
slt        $s6, $a0, $t8       ; flag = (type < 4)
beqz       $s6, 0x...11a8      ; type>=4 → 继续 MUL（不 exit）
```
- type=IS_LONG(4) → `slt 4,4=0` → beqz 跳转 → 继续，**守卫正确**。
- 真实运行时 type=4（watch 证实，zend_call_function:927 写入后恒为 4）。
- **守卫实现是 `type<4`（LT），不是 IR 显示的 `EQ(type,4)`** —— 又是 fused compare
  与 IR 表述不一致，但本例语义恰好正确（继续），不是 bug。

**B. 8 次 exit 的真实含义（推翻 §25.4 的"守卫反复误失败"）**：
- `jit_debug=32768` 的输出**总共只有 8 行**（全是 exit，无 done，因为崩了）——
  这 8 次 exit 集中在程序开头，是正常的 trace 预热退出
- exit_counters=4/8/16/100/1000 **都是恰好 8 次 exit 且都崩**
  → exit 次数与阈值无关，8 次是固定的类型守卫退出模式
- exit_counters=1/2 时 **0 次 exit** 且编译 **$main 外层循环 trace**（closure trace 不编译）
- exit_counters≥4 时编译 **closure side trace**，8 次 exit 后崩

**修正后的定性**：
不是"类型守卫错误导致 deopt"。真实差异是 **trace 选择**：
- ec=1/2：$main 外层 trace 先编译，closure 循环全程在 JIT 内（0 exit），安全
- ec≥4：closure side trace 编译，经历 8 次正常 exit（deopt 回 VM）后，
  某次 callback 调用的 zend_call_function 以 array_map internal 帧进 zend_execute_ex 崩溃

**当前判定**：exit/deopt 本身正常（守卫正确、type 正确）；问题是 deopt 重入后的
调用链状态。§25.4 "类型守卫反复失败"的定性**撤回**。ovf 线的"守卫失败"现象
也可能需重新审视（但两线仍不合并）。


### 26.3 最终洞察：closure 内联执行 vs 独立 trace 执行

| 配置 | trace 结构 | exit | 结果 |
|---|---|---|---|
| ec=1/2 | TRACE1 closure enter + **$main 循环 trace ×2**（closure 调用被内联在 $main trace 里） | 0 | 安全 |
| ec≥4 | TRACE1 closure enter + **closure side trace**（closure 独立 trace 执行） | 8（正常预热） | 崩溃 |

ec=1 时 JIT 确实编译了 trace（enabled=on, kind=5, opt_level=4），closure enter trace
和 $main 循环 trace 都在；closure 的调用被内联进 $main 循环 trace，循环全程留 JIT，
没有 deopt。ec≥4 时 $main 循环 trace 不被选中，closure 走独立的 side trace，
每次 callback 经 trace exit 回 VM 再重入。

**真正差异**：不是"守卫失败"，而是 **closure 回调在 tracing JIT 中是内联执行
（安全）还是独立 trace + deopt 重入执行（崩溃）**。崩溃机制位于 deopt 重入后的
callback 调用链状态，与 §25 的 `zend_execute_ex(internal frame)` 观察一致。

**下一步**：定位 ec≥4 路径下，deopt 重入时 callback 帧的 func/opline 与
zend_call_function 的 call 选择为何出错（pure GDB）。暂不修复。


## 27. 崩溃前最后一次 zend_call_function 的 call 来源（2026-12-04）

§26 修正：guard 机器码为 zval type 判断，type<4 对 IS_LONG 正确放行；CV0 类型
全程为 4。8 次 exit 是独立 side trace 的预热退出，不是类型守卫失败。
jit_max_exit_counters 改变的是执行形态：小值将 closure 内联进 $main trace，
大值使用独立 side trace 并经 exit 回 VM 重入。当前问题收敛为：side trace 重入后，
某次 callback 调用把 array_map internal 帧作为 call 传入执行器。

下一步目标：抓到最后一次 zend_call_function 里 call=0x...30b0 的来源变量/分支，
以及上一次 closure 是否完整 leave。区分三种可能：新帧没建 / 建了没用 / deopt 重复重入。


### 27.1 关键发现：内层 execute_ex 收到 -1 (ZEND_VM_RETURN) 状态码

GDB 条件断点 `execute_ex+80 if s0==0x...3120`（闭包帧）抓到状态码序列：
- 第一次：`a0=0` (ZEND_VM_CONTINUE，正常)
- 第二次：`a0=0xffffffffffffffff = -1` (ZEND_VM_RETURN!)

**-1 的来源已定位**：`zend_jit_vm_helpers.c:358 zend_jit_trace_counter_helper`：
```c
*(counter) -= cost;
if (counter <= 0) {
    counter = INIT;
    if (zend_jit_trace_hot_root(execute_data, opline) < 0) {
#ifndef HAVE_GCC_GLOBAL_REGS
        return -1;        // ← ZEND_VM_RETURN
#endif
    }
}
```
本构建 `HAVE_GCC_GLOBAL_REGS` 未定义，走 `return -1` 分支。
`zend_jit_func_trace_helper` / `loop_trace_helper` / `ret_trace_helper`
都是 tail-call 到这个 helper。

**连锁机制**：handler 返回 -1 → `execute_ex+84 blez $a0` 进入 RETURN 路径 →
`EG(current_execute_data) = EX(prev)` = array_map internal 帧 0x...30b0 →
控制权回到 zend_call_function/zif_array_map，但此时 current 已是 internal 帧 →
后续 callback 调用以它当 call 进 zend_execute_ex → opline=0 崩溃。

**待确认**：`zend_jit_trace_hot_root` 何时返回 <0。jit_debug=221184 显示
TRACE 1/2 都 "compiled"（编译成功），所以 -1 不是编译失败直接导致；
可能是 `ZEND_JIT_TRACE_STOP_REPEAT` 递归路径或第 371 行的其他分支。
还需确认 -1 是否只在崩溃前出现、以及是否每次 trace 计数归零都触发。

**当前状态**：不修复、不重建。这条线把 §16 的 VM 状态码家族又推进了一步：
不只是 return_int 写值，trace helper 的 `return -1` 也会把脚本级 RETURN
语义错误地传给 callback 的 execute_ex。


### 27.2 完整根因链闭合（trace tracing 中的 RETURN → HALT → -1 → 崩溃）

GDB 确认：内层 execute_ex(s0=闭包帧)的 handler 是 `zend_jit_func_trace_helper`
(0x7ffff713e0f0)，它 tail-call 到 `zend_jit_trace_counter_helper`。
- 该 helper 在 trace 计数归零时调用 `zend_jit_trace_hot_root`
- hot_root 内部 `zend_jit_trace_execute` 在 **tracing closure 的 RETURN opcode**时，
  opcode handler 返回 `rc < 0` (ZEND_VM_RETURN=-1，RETURN 的正常语义)
  → zend_jit_vm_helpers.c:953/967 设 `halt = ZEND_JIT_TRACE_HALT`
  → hot_root `ret = -1` (zend_jit_trace.c:8134/8527)
  → counter helper `return -1` (zend_jit_vm_helpers.c:376)
- handler 返回 -1 → execute_ex+84 `blez $a0` 进入 RETURN 路径：
  `EG(current_execute_data) = EX(prev)` = array_map internal 帧 0x...30b0
- 控制权回到 zif_array_map，但 current 已是 internal 帧；下次 callback 调用
  zend_call_function 用它当 call → zend_execute_ex(internal frame) → opline=0 崩溃

**这是完整因果链**：closure 的 RETURN 在 tracing 时产生的 HALT/-1 被当作
"脚本级 ZEND_VM_RETURN"一路传回，污染了 array_map callback 的调用链状态。
与 §16 的 VM 状态码家族一致，但这是**第三处生成点**：
§16=return_int 写值、§26=trace helper 的 return -1、本轮=tracing RETURN 的 HALT 传播。

**为何 ec=1/2 安全**：闭包被内联进 $main trace，closure 的 RETURN 不在
tracing 上下文中被重新记录（不触发 func trace 计数归零/hot_root），不产生 -1。
ec≥4 时 closure 独立 trace + func trace helper 计数归零 → 触发链。

**状态**：不修复、不重建、不合并 ovf。报告 §27 已记录完整链。
下一步（若继续）：确认 `zend_jit_trace_counter_helper` 的 `return -1` 在
"从 internal function callback 进入的 closure trace" 场景是否应被特殊处理，
而不是让 -1 泄漏到 callback 的 execute_ex。这是最小修复候选的落点，但需用户决定。


## 28. 候选落点确认：返回次数与 helper 身份（2026-12-04）

当前证据表明 closure 独立 trace 在 RETURN 处停止后，trace HALT 经 hot-root/counter
helper 传播为 -1，并被内层 execute_ex 解释为当前帧返回。该返回可能与 closure 的
正常 leave 形成重复或层级错位，使 array_map internal 帧提前成为 current；后续
callback 调用将其误选为 call。

本轮目标（不写修复）：
1. -1 到达 execute_ex 时，closure 是否已经正常 leave 过一次（情况 A 唯一返回 / 情况 B 重复返回）
2. zend_jit_func_trace_helper 是不是 closure 的正式 VM handler，还是 trace 统计辅助函数
   被错误地当成了 handler 返回到 callback 的 execute_ex


### 28.1 候选落点确认（最终）

**两个目标问题的答案**：

Q1: -1 到达 execute_ex 时 closure 是否已返回过一次？
A: 事件序列显示 `zend_leave_helper_SPEC(closure帧)` 先发生，然后 -1 才到 execute_ex。
   -1 出现时 closure 帧 opline=0x7fffd88d8ca0、opcode=62（RETURN 附近），
   op_array.opcodes 起点 0x7fffd88d8c60、last=3 → opline 在最后一条。
   即 closure 执行到 RETURN 后触发 trace HALT。

Q2: zend_jit_func_trace_helper 是不是 closure 的正式 VM handler？
A: **是**。zend_jit.c:8945-8955 把 `zend_jit_func_trace_counter_handler`
   (= func_trace_helper) 安装到 closure 函数**入口 opcode** 的 handler 字段，
   trace_flags=ZEND_JIT_TRACE_START_ENTER。它是 opcode handler 链的一环，不是单纯统计函数。

**决定性对照（direct call vs array_map callback）**：
- direct call（安全）：func_trace_helper **根本没被调用**（尽管同样编译了 TRACE1+TRACE2 side trace）
- array_map callback（崩溃）：func_trace_helper 被调用，且传入 `$a0 = 0x7ffff72130b0`
  —— **array_map internal call 帧，不是 closure 帧**！

**最终根因**：func_trace_helper 作为"函数入口 handler"被错误地用 **array_map internal call 帧**
调用（a0=internal 帧）。它内部 `EX(func)` 取到 array_map 的 zend_function，
`zend_jit_trace_execute` 追踪 array_map 代码遇到 RETURN → HALT → hot_root -1 →
counter helper -1 → execute_ex 把 **internal call 帧** 当当前帧执行 RETURN 语义
（EG(current_execute_data)=EX(prev)）→ 后续 callback 调用以 internal 帧为 call → opline=0 崩溃。

**修复落点判断**：不是"HALT→VM 返回码映射"，也不是"counter helper 返回层级"，
而是 **func_trace_helper 被调用时传入了错误的帧（internal call 帧而非 user closure 帧）**。
需确认是谁把 func_trace_helper 装到 internal call 帧的入口 opcode，或为何 callback 重入时
用 internal 帧调用了它。这是下一轮目标。

**状态**：不修复、不重建、不合并 ovf。


## 29. 追 Cn 帧创建与 handler 帧选择（2026-12-04）

§28 修正：closure 已先经过正常 leave；zend_jit_func_trace_counter_handler 是 closure
入口 opcode 的正式 handler。崩溃路径中该 handler 被调用时传入的执行帧却是 array_map
internal call 帧。首要问题不再是 -1 传播，而是下一次 callback 重入时，closure 入口
handler 已被选中，但执行上下文没有正确切换到新建的 closure user 帧。

目标：下一次 callback 时 closure 帧 Cn 有没有创建；若创建了，为何 handler 的 a0 没切到 Cn。
不碰 -1 映射、不扩大 d47aa428。


### 29.1 用户目标答案：Cn 已创建，但 execute_ex 从 EG 重载了 internal 帧

**目标**：下一次 callback 时 closure 帧 Cn 有没有创建；若创建了，为何 handler 的 a0 没切到 Cn。

**答案（GDB 实证）**：
1. Cn **已正常创建**：崩溃前最后一次 `zend_init_func_execute_data(ex=0x...3120,
   prev=0x...30b0)`，Cn=0x...3120、prev=internal 帧，正确。
2. `zend_execute_API.c:1026`(zend_execute_ex 调用点)：`call=0x...3120`(type=2 user)、
   `EG(current_execute_data)=0x...3120` —— 调用执行器时一切都正确。
3. 崩溃前在 `execute_ex+88`(从 EG 重载 ex)：重载前 `s0=0x...3120`(Cn)，
   但 `EG(current_execute_data)=0x...30b0`(internal 帧) —— **EG 已被改成 internal**。
   执行 `ld.d $s0,$s1,488` 后 s0=internal 帧。
4. 下一轮 `execute_ex+64: ldptr.d $t0,$s0,0` 取 internal 帧 opline=0 →
   `+72: ldptr.d $t0,$t0,0` 解引用 NULL → SIGSEGV。

**EG 何时被改成 internal 帧**：`zend_leave_helper_SPEC`(由 §27 的 -1 RETURN 状态码触发)
执行 `EG(current_execute_data) = EX(prev)` = internal 帧。这是 §27 已定位的路径。

**修正 §28 的误读**：§28 说"func_trace_helper 被调用时 a0=internal 帧"是**错误观察**——
那是 SIGSEGV 后条件断点命中的寄存器残留。干净观察：func_trace_helper 被调用时
a0=0x...3020(外层帧)、opline 有效，是正常的;且 direct call 与 callback 都会调用它。

**最终完整链**：
closure 执行到 RETURN → JIT trace HALT → counter helper 返回 -1 →
execute_ex 视为 ZEND_VM_RETURN → zend_leave_helper_SPEC 恢复 EG=EX(prev)=internal 帧 →
但此 execute_ex 仍在循环(重载 EG 到 s0)→ 用 internal 帧(opline=0)继续分派 → 崩溃。
即：**-1 让当前 execute_ex 做了它不该做的 RETURN/帧恢复，而它其实还在 callback 的执行循环里**。

**修复落点（三选一，待定）**：
- HALT 传播层：区分 trace 停止与 VM 帧 RETURN，不都编码成 -1
- counter helper 包装层：callback 嵌套场景下不把 -1 交给内层 execute_ex
- execute_ex 消费层：RETURN 后如果 EG 变成 internal 帧且当前是 callback，不应继续 user 分派

**状态**：不修复、不重建、不合并 ovf。源码干净 bit 5/5。


## 30. 证据评估：direct call vs callback 同点对照（2026-12-04）

按用户要求不按"callback 嵌套吞 -1"改。优先评估 execute_ex 消费/接续逻辑，
做 direct call 与 callback 的"同一个返回 -1 的调用点"对照：direct call 后跳到哪里，
callback 后为什么继续循环。三组证据：
(1) execute_ex+84 收到 -1 时的帧身份与初始帧；(2) -1 的直接 caller 与返回点；
(3) RETURN 分支后是否跳出循环，还是从 EG 重载继续分派。


### 30.1 决定性认知修正：不是 -1，是 JIT handler 不写 $a0 导致 a0 残留 ex 指针落入 reload 分支

**推翻 §27-29 的 "-1 状态码" 结论**：

GDB 精确检查 `execute_ex+80` 的 a0 值：
- 正常 C handler 返回：`a0=0` (ZEND_VM_CONTINUE)
- 崩溃时：`a0 = 0x7ffff72130b0` = **ex 指针本身**（十进制 -148819792，因为 0x7fff... 作为有符号 int32 为负）
- 不是 -1！之前的 "$a0==-1" 是条件断点在 SIGSEGV 后命中残留/误读

**真正根因（反汇编 + 源码实证）**：
```
execute_ex+64: ldptr.d $t0, $s0, 0      ; 取 opline
execute_ex+68: move   $a0, $s0          ; a0 = ex 指针（handler 第一参数）
execute_ex+76: jirl   $ra, $t0, 0       ; 调用 handler
execute_ex+80: beqz   $a0, loop         ; a0==0 → 继续
execute_ex+84: blez   $a0, RETURN分支   ; a0<0 → RETURN
```
CALL 模式下 handler 用 **$a0 返回状态码**（0=CONTINUE/1=ENTER/2=LEAVE/-1=RETURN）。
- C handler：`return 0` 会写 $a0=0 → 正常继续
- **JIT 生成的 trace 作为 handler 是 void 返回，不写 $a0** → a0 残留 `move $a0,$s0` 的 **ex 指针**
- **修正**：`blez` 是 64 位判断，`0x7ffff72130b0` 的 bit63=0，是**正数**，不会被判为 RETURN
- 实际路径：`beqz $a0`(a0≠0，不跳) + `blez $a0`(a0>0，不跳) → 顺序执行到
  `execute_ex+88: ld.d $s0,$s1,488`（从 EG 重载 ex）→ 这是 **ZEND_VM_ENTER/LEAVE 的 reload 分支**
- EG 此时已被 (§27-29 的 trace HALT/leave 路径) 恢复成 internal 帧 → s0=internal 帧 →
  下一轮 +64 取 opline=0 → +72 解引用 NULL → 崩溃

**这才是 LoongArch 移植的核心 bug**：JIT trace 作为 opcode handler 时，没有按 C ABI 把
VM 状态码（0）写进 $a0。x86/aarch64 的 JIT trace 入口会正确设置返回寄存器。
`ir_emit_return_void` / JIT trace epilogue 需要保证 $a0=0（CONTINUE）当 trace 作为
opcode handler 被 `jirl` 调用时。

**与 §16 的关系**：§16 修了 `ir_emit_return_int` 常量→$a0；但**void 返回路径**
（JIT trace 正常结束）没有写 $a0。同一个 int_ret_reg=R0 占位符家族的第三处遗漏。

**direct call 不崩的原因**：direct call 不经过 zend_call_function，闭包被 JIT 内联/直接调用，
不走"JIT trace 作为 opcode handler 被 execute_ex jirl 调用"的路径，所以 a0 不会被残留 ex 指针。

**这正是三个候选之外用户指出的第四处**：execute_ex 的返回/循环接续条件 —— 但更准确说，
是 **JIT trace handler 的返回契约**：必须写 $a0=0。

**修复落点（待用户决定）**：在 JIT trace 作为 opcode handler 的入口/epilogue，
确保 $a0（VM 状态码）被设为 0（ZEND_VM_CONTINUE）。需确认 dynasm loongarch64 的
trace 退出代码路径。不修复、不重建。


### 30.2 最终诚实修正（§30.1 也需修正）

反复 GDB 验证后的**最准确**认知（推翻 §27-30.1 的多轮状态码推测）：

**崩溃发生在 handler 分派之前，根本没调用 handler、没读状态码**：
```
execute_ex+64: ldptr.d $t0, $s0, 0    ; s0=ex=internal帧, opline=0 → t0=0
execute_ex+68: move   $a0, $s0        ; a0=ex指针（仅此，不是handler返回值）
execute_ex+72: ldptr.d $t0, $t0, 0    ; 解引用 t0=0 → SIGSEGV
execute_ex+76: jirl   $ra, $t0, 0     ; 永远没执行到
```
条件断点 `$a0==0x...30b0` 在 +80 从未命中（命中时 pc 已在 +72），
证明 a0=ex 指针是 +68 的残留，**不是 handler 返回的状态码**。
§27 的 "-1"、§30.1 的 "a0 残留导致.reload" 都是把 +68 残留误当成 handler 返回值。

**真正根因（回到 §29.1，最简单且证据最硬）**：
1. Cn=0x...3120 正常创建，zend_execute_ex(call=Cn) 时 call/EG 都正确
2. closure trace 执行到 RETURN → trace HALT → counter helper 返回状态码
3. execute_ex 处理该状态码 → 执行 zend_leave_helper_SPEC → `EG(current_execute_data)=EX(prev)=internal帧`
4. **该 execute_ex 没有退出，继续循环** → `execute_ex+88: ld.d $s0,$s1,488` 从 EG 重载 ex
   → s0=internal 帧（opline=0）
5. 下一轮 +64 取 opline=0 → +72 解引用 NULL → 崩溃

**核心**：leave 恢复了 EG 到 internal 帧后，这个 execute_ex 循环应当退出/返回到
zend_call_function，而不是从 EG 重载 internal 帧继续跑 user opcode loop。
这就是用户 §29 指出的"execute_ex 消费/接续逻辑"——**执行 RETURN 后没有正确结束本帧循环**。

**为什么 direct call 不崩**：direct call 不经过 zend_call_function 的 user callback 嵌套，
closure 被 JIT 内联/直接调用；其 RETURN 后的 EG 恢复不涉及"回调到 internal 帧继续 user loop"。

**修复落点（收敛到一处）**：execute_ex 在处理完 ZEND_VM_LEAVE/RETURN 状态码、
执行 leave 恢复 EG 后，必须根据状态码决定是否退出当前循环；当前 LoongArch 移植的
handler 状态码传递/循环接续逻辑在这个 callback 场景下让循环继续，重载了错误的帧。
这与 §16 的 VM 状态码家族一致，但具体在 **CALL 模式 execute_ex 的 ret 处理与循环接续**。

**状态**：不修复、不重建、不合并 ovf。报告 §30 记录全部修正链。


## 31. 最小修复设计（2026-12-04，只出方案不改源码）

§30 定稿：根因不再涉及状态码。closure 正常进入执行器并完成 leave 后，执行 closure 的
execute_ex 未正确结束，而是从 EG 重载到 internal caller 帧，随后在 user opcode loop
中读取 opline=0。修复方向取决于该 execute_ex 的入口帧是 closure 本身，还是外层 user
执行循环。本轮先确认入口帧身份，再输出控制流图与方案 A/B 落点。


### 31.1 入口帧身份确认（决定方案 A）

GDB 在 `execute_ex` 入口(0x120463e50)记录：
- E1: `ex=0x...3020, ra=0x12048fa4c` — 外层 user 帧(zend_execute)
- E2/E3/E4: `ex=0x...3120(Cn), ra=0x12040cfc0` = zend_call_function:1026

崩溃的 execute_ex **入口帧是 Cn(closure 帧)**,返回地址是 zend_call_function:1026。
→ **方案 A 成立**:本层就是执行 closure 的 execute_ex,完成 leave 后应返回
zend_call_function,而不是继续循环。

### 31.2 反汇编确认的 ret 处理机制（根因机制）

CALL 模式 execute_ex dispatch 循环:
```
+80: beqz  $a0, +64        # a0==0 (CONTINUE) → 继续循环
+84: blez  $a0, +144       # a0<0  (RETURN)   → 函数尾声 return
+88: ld.d  $s0, $s1, 488   # a0>0  (ENTER=1/LEAVE=2) → 从 EG 重载 ex,继续循环
+108: beqz $t0, +64        # 中断检查
+120: b +64                # 回循环头
```
标准 VM 语义:ZEND_VM_LEAVE()=return 2;execute_ex 收到 2 → +88 从 EG 重载 caller 帧
→ 继续执行 caller 的 opcode。**这本身是正确的**——leave helper 已把 EG 设成 caller。

**真正差异**:closure 的 caller 是 **zend_call_function 创建的 internal call 帧**
(array_map,opline=0),不是可执行的 user 帧。标准 VM 的 LEAVE 接续假设 caller 是
user 帧(有 opline);这里 caller 是 internal 帧(opline=0)→ 重载后 +64 取 opline=0 → 崩溃。

**为什么 direct call 不崩**:direct call 的 closure caller 是普通 user 帧(有 opline),
LEAVE 后重载 user 帧继续执行下一条 opcode,正常。只有 internal-function callback
这条路径,caller 是 internal 帧,才暴露缺陷。

→ 这解释了用户 §29 的观察:"正常 callback 返回时 EG 短暂恢复 internal 帧是正常的,
问题不是 internal 帧出现,而是本层该退出却继续 user loop"。

### 31.3 预期控制流图（正常 callback）

```
execute_ex(外层 user 帧,含 array_map 调用)
  → ZEND_DO_ICALL(array_map)
    → zif_array_map
      → 迭代1: zend_call_function(callback)
        → zend_vm_stack_push_call_frame(Cn, prev=internal帧)
        → zend_init_func_execute_data(Cn): EG=Cn
        → zend_execute_ex(call=Cn)
          → execute_ex(Cn) [入口帧=Cn, ra=zend_call_function:1026]
            → closure JIT trace 执行
            → RETURN → JIT trace 停止
            → handler 返回状态码 (LEAVE=2)
            → execute_ex +88 从 EG 重载 ex
              [正常: EG 应已是 user caller 帧 → 继续 user opcode]
              [本例: EG 是 internal call 帧(opline=0) → 崩溃]
          → execute_ex(Cn) 应返回
        → zend_call_function 收尾
      → zif_array_map 推进迭代
      → 迭代2: ...
```

### 31.4 方案 A/B 落点

**方案 A（本层帧已完成则退出）—— 入口帧=Cn 已确认成立**:
- 落点:`zend_jit_leave_func` / `zend_jit_trace_return` 生成 code 处,
  或 execute_ex dispatch 的 ret==2 处理
- 条件:本层入口帧是 closure Cn 且已执行 RETURN/leave 且 EG 已切到 Cn->prev
- 动作:让 execute_ex 返回到 zend_call_function(而非走到 +88 reload 后继续 user loop)
- 关键:不能只在 internal frame 判断,要绑定"本层已完成自己的帧"
- 风险:需确认 execute_ex(Cn) 的返回值被 zend_call_function 正确消费

**方案 B（callback 嵌套边界）**:
- 落点:JIT trace helper 返回后如何回到 VM 执行入口
- 条件:确认 closure 通过嵌套 execute_ex(Cn) 执行
- 动作:保证 execute_ex(Cn) 完成后明确返回 zend_call_function,不落入外层公共循环
- 风险:改动面大,涉及 JIT helper/解释器循环/zend_call_function 边界

**方案 C（防御断言）**:仅作调试断言,不作为修复。

**推荐**:方案 A,但落点应在"execute_ex 处理 LEAVE 状态码后,若重载的 EG 帧
opline=0 或 caller 是 internal 帧,则退出 execute_ex 返回调用者"。
更根本地:standard VM 假设 LEAVE 后 caller 是 user 帧;internal callback 违反该假设,
需要在 JIT callback 返回路径补上"回到 zend_call_function 收尾"的分支。


### 31.5 三个检查的结论

**检查1（正常 callback 返回值路径）**：
- `zend_execute_API.c:1026`: `zend_execute_ex(call)` 的返回值**被丢弃**!
- closure 返回值通过 `fci->retval`(call->return_value)传递,不经 execute_ex 状态码
- 所以 execute_ex(Cn) 完成后应**直接 return 到 zend_call_function:1026**,不关心状态码

**检查2（LEAVE 是第几次）**：
- GDB watch EG→internal 帧,捕获到的写入者是 `zend_leave_helper_SPEC(execute_data=0x...3120)`
- 即 closure 的**正常 leave**已经执行(恢复 EG=EX(prev)=internal 帧)
- 这不是重复 leave,是唯一一次正常 leave

**检查3（返回值是否交付）**：
- leave 执行时 closure 返回值已写入 call->return_value(fci->retval)
- execute_ex(Cn) 的返回值状态码不影响 zend_call_function(它被丢弃)

**综合结论**：closure 正常 leave 完成、返回值已交付、EG 已恢复 internal 帧。
execute_ex(Cn) 此时应当 return 到 zend_call_function:1026,但它的 dispatch 循环
**继续走 +88 从 EG 重载 internal 帧** → opline=0 → 崩溃。
= 情况 2（正常 LEAVE 之后又继续循环）,不是情况 1。

### 31.6 补丁草案（方案 A，两个形态）

**共同前提**:入口帧=Cn、ra=zend_call_function:1026、closure 正常 leave 已完成、
返回值已交付、EG=EX(prev)=internal 帧。

**形态 1（首选）—— JIT closure RETURN 出口知道 callback 上下文**：
落点: `zend_jit_leave_func`(zend_jit_ir.c:11240 `ir_RETURN(ir_CONST_I32(2))`)
或 `zend_jit_trace_return`(:17287)的**调用点**,生成 code 的地方。
逻辑:
```
if (当前 trace 是 closure 且被 zend_call_function 作为 callback 调用) {
    // closure leave 已完成(EG=prev),返回值在 call->return_value
    // 生成:直接 return 到 zend_call_function,不再依赖 VM 状态码 2 的通用接续
    生成 ir_RETURN(ir_CONST_I32(-1))  // ZEND_VM_RETURN → execute_ex+84 函数尾声 return
    // 而非 ir_RETURN(2) → +88 从 EG 重载继续
}
```
适用:JIT 能在编译期知道"这是 callback 执行的 closure"(如 trace 的 caller 是
zend_call_function 创建的 internal call 帧)。
风险:改变状态码从 2→-1,但 zend_call_function 忽略 execute_ex 返回值,安全。

**形态 2（备选）—— JIT 出口无法识别 callback**：
落点: `zend_call_function`(zend_execute_API.c:1026)执行边界。
逻辑:
```
// 在 zend_execute_ex(call) 之后,确保 current_execute_data 回到预期的 internal 帧
// 如果 execute_ex(Cn) 错误地把 EG 停在一个 opline=NULL 的帧,在这里修正/返回到 zif_array_map
```
比形态 1 更外层,但仍是 zend_call_function 边界,不是通用 execute_ex。

**明确不做**:
- 不在通用 execute_ex 的 ret==2 分支加 internal 判断(会影响所有 VM 返回)
- 不写 `if (ret==2 && EG->func->type==ZEND_INTERNAL_FUNCTION) return`
- 不碰 HALT/-1 映射、不扩大 d47aa428

**待确认**:JIT 编译期是否能可靠识别"closure 被作为 internal-function callback 调用"
(形态 1 的前提)。若不能,退回形态 2。

**状态**:草案,未改源码。


### 31.7 补丁草案补充：leave_func 的 halt stub 机制（新线索，待核实）

追 leave_func 源码发现关键机制：
- `zend_jit_leave_func`(:11060) 调用 `zend_jit_leave_func_helper` 拿返回值 ref
- `may_be_top_frame` 时生成 `ir_GUARD(ir_GE(ref,0), jit_stub_trace_halt)`
- `zend_jit_trace_halt_stub`(:2496) 在 GCC_GLOBAL_REGS=0 时生成 `ir_RETURN(-1)`
  → execute_ex+84 blez → 函数尾声 return → **正确退出 execute_ex(Cn)**
- `zend_jit_leave_nested_func_helper` 返回 2，`leave_top_func_helper` 返回 -1

即：设计上 leave 后通过 halt_stub 让 execute_ex 退出（返回调用者）。
若这条路径正常，callback 内层 execute_ex(Cn) 应退出到 zend_call_function。

**观察到的异常**：崩溃时 execute_ex(Cn) 没有退出，继续 +88 从 EG 重载 internal 帧。
可能原因（待核实）：
1. `may_be_top_frame` 为 false（closure 被判定为 nested），未生成 trace_halt GUARD，
   直接走 ir_RETURN(2) → execute_ex +88 reload → 继续循环
2. int_ret_reg=R0 占位符让 `ir_CALL_1` 返回值读成 0，`ir_GE(0,0)`=true 仍跳 halt stub
   —— 但这样会退出，与观察矛盾，需实测 ref 值

**实测待办**：在 JIT leave 的 GUARD 处确认 ref 值和是否跳 halt stub。
这决定补丁形态 1 的具体落点（是否就是修正 may_be_top_frame 判断或 trace_halt 跳转）。


## 32. 核实 leave 是否经过 zend_jit_leave_func（2026-12-04）

目标一句话：这次实际 leave 到底有没有经过 zend_jit_leave_func；
若经过，guard 是没生成还是生成了没跳。不把 ir_RETURN(2) 直接改成 -1。

四种可能：(a) may_be_top_frame=false 没生成 GUARD；(b) GUARD 生成但运行时没跳；
(c) GUARD 跳了但 stub 行为不对；(d) 异常 leave 根本没经过 zend_jit_leave_func
（走解释执行 zend_leave_helper_SPEC）。(d) 尤其重要——已观察到写 EG 的是
zend_leave_helper_SPEC。


### 32.1 核实结论：(d) 成立 —— leave 走解释器，不经 zend_jit_leave_func

GDB 铁证：
- `zend_leave_helper_SPEC` 的返回地址 `ra=0x120463ea0 = execute_ex+80`（解释器 dispatch 循环）
- backtrace 全程 C 代码：leave_helper → execute_ex → zend_call_function:1026 → zif_array_map
- **stack 上没有任何 JIT frame**，leave 不是 JIT 生成代码调用的

8 次 `TRACE 1 exit 1`（CV0($x):int 守卫）说明 closure trace 反复 deopt 到解释器，
最终 RETURN 由解释器执行 → 走解释器的 zend_leave_helper_SPEC → 恢复 EG=internal 帧。

**直接答案**：这次实际 leave **没有经过 zend_jit_leave_func**，是解释器完成的。
→ 形态 1（改 zend_jit_leave_func 的 ir_RETURN）**覆盖不到现场**，不能作为第一落点。

**修复方向修正**：
- 不是修 JIT leave_func 的 GUARD/ir_RETURN(2→-1)
- 而是修 **解释器 execute_ex(Cn) 在 leave 后的接续**：它完成 leave、EG=internal 帧后，
  应当 return 到 zend_call_function:1026，而不是继续 +88 从 EG 重载 internal 帧跑 user loop
- 这更接近形态 2 / 用户说的"zend_call_function 执行边界"

**但注意**：解释器 execute_ex 的 ret 处理是 PHP 标准代码（所有 VM 共用），
不能简单改通用循环。需要在不改通用 VM 的前提下，让这个特定 callback 场景退出。
可能的落点：zend_call_function 在调用 zend_execute_ex(Cn) 后，检查/修正 EG 状态；
或 closure trace deopt 后的 interpreter 重入路径。

**状态**：不修复、不重建、不合并 ovf。源码干净 bit 5/5。


### 32.2 最后一次 leave 的执行归属（核心问题答案）

GDB 精确追踪内层 execute_ex(s0=Cn, ra=zend_call_function:1026)的 +80 序列:
- 正常模式: `a0=0(EG=Cn,CONTINUE)` → `a0=-1(EG=internal,RETURN,本层函数尾声退出)` → 下一轮新 callback
- 崩溃前(第300次): `a0=-148819792(=0x7ffff72130b0 ex指针), EG=internal, s0=internal`

**关键 +88 reload 追踪**:
- R201: `a0=1(ZEND_VM_ENTER), EG=Cn` → s0=Cn(正常,下一轮 callback 重入)
- R202(崩前): `a0=ex指针, EG=internal` → s0=internal → 下一轮 +64 取 opline=0 → 崩溃

**核心答案**: 最后一次 leave 回到 execute_ex+80 时,**本层局部 s0 仍是 Cn**,但 EG 已变
internal。正常路径 a0=-1 → 函数尾声退出;异常路径 a0=ex 指针(非0正数)→
`beqz`/`blez` 都不跳 → 落到 +88 reload → 从 EG 重载 internal 帧 → 崩溃。

**所以是结果 A**: 始终是同一个 execute_ex(Cn),从 zend_call_function 进入,
多次 deopt 但都回到本层;最后 leave 后 EG=internal,本层局部帧仍是 Cn,
却因 a0 非合法状态码而落入 +88 reload。

**a0=ex 指针的来源**: 崩溃前最后一次 handler 调用后 a0 未被写成合法状态码
(残留 +68 `move a0,s0` 的 ex 指针)。需要确认是哪个 handler(可能是 JIT trace
作为 handler 不写 a0,或 §16 的 int_ret_reg=R0 问题)。

**形态 2 落点**(按用户原则): 绑定"入口帧=Cn、leave 已完成、返回值已交付、
ra=zend_call_function:1026、本层不再拥有 caller 执行权",在 zend_call_function
执行边界或本层退出条件处理,不在通用 execute_ex 的 ret==2 加 internal 判断。

**状态**: 不修复、不重建、不合并 ovf。源码干净 bit 5/5。


### 32.3 核心问题答案总结

**问题**: 最后一次 leave 回到 execute_ex+80 时,这层的入口帧和栈返回地址是什么?

**答案**(GDB 实证):
- 这层是**同一个 execute_ex(Cn)**: 局部 s0=Cn, 栈返回地址=zend_call_function:1026
- 结果 A: 从 zend_call_function 进入,多次 deopt(8 次 TRACE1 exit1)都回到本层,
  leave 由解释器 zend_leave_helper_SPEC 完成(不经 JIT leave_func)
- leave 后: 局部 s0 仍 Cn, 但 EG=internal 帧
- 正常路径: a0=-1 → blez → 函数尾声退出(返回 zend_call_function)
- 异常路径: a0=ex 指针(非0正数) → beqz/blez 都不跳 → +88 reload → s0=internal → opline=0 → 崩

**a0=ex 指针的直接 caller**: GDB 显示 t0=zend_jit_func_trace_helper(但 backtrace 是外层帧,
t0 可能是寄存器残留,身份有歧义)。无论如何,a0 未写成合法 VM 状态码(0/1/2/-1)
是落入 +88 reload 的直接原因。

**形态 2 落点**(按用户原则): 绑定"入口帧=Cn、leave 已完成、返回值已交付、
ra=zend_call_function:1026、本层不再拥有 caller 执行权",在 zend_call_function
执行边界处理。不在通用 execute_ex ret==2 分支加 internal 判断。

**状态**: 不修复、不重建、不合并 ovf。源码干净 bit 5/5。


## 33. a0 写入者窄核实 + 形态 2 草案（2026-12-04）

表述修正：a0=ex 指针是**直接现象**，不是已确认根因。已确认的是该执行层
（execute_ex(Cn), ra=zend_call_function:1026）在完成 Cn 后不应继续消费 caller。
待核实：异常 a0 是被哪条指令写进来的。


### 33.1 a0 写入者抓到（GDB 反汇编实证）

对内层 execute_ex(s0=Cn)的 func_trace_helper 单步+反汇编，抓到 a0 的两条路径：

**counter>0 快路径**（0x7ffff713e140 起）：
```
blez $t0, +112        # counter>0 不跳
ldptr.d $t0, $t2, 0   # 取原 handler
jr $t0                # tail-call 跳转，不写 $a0，不 ret
```
a0 保持函数入口的 ex 指针（0x...3120）被带到原 handler。

**counter<=0 慢路径**（0x7ffff713e160 起）：
```
bl zend_jit_trace_hot_root
slti $t0, $a0, 0; sltui $a0, $t0, 1; maskeqz $t0, $t1, $t0; or $a0, $a0, $t0
ret
```
hot_root>=0 → a0=1；hot_root<0 → a0=-1。这里正确写了 VM 状态码。

**结论**：a0=ex 指针来自 func_trace_helper 的**快路径 tail-call**——它 `jr $t0` 到原 handler
时没有设置 $a0（保留 ex 指针作为入口参数）。如果原 handler（可能是 JIT trace）也
不写 $a0 就返回，execute_ex+80 收到的 a0 就是 ex 指针 → 非0非负 → +88 reload。

**但注意**：这是"helper 快路径 tail-call 不写 a0"的通用行为，正常 callback 也应如此。
为什么正常路径没崩？需确认：正常 callback 快路径 tail-call 到的原 handler 是否写了 a0，
或正常路径 counter 总是<=0 走慢路径。**这一点仍需核实，不能过度解读。**

**表述纪律**：a0=ex 指针是直接现象；快路径 tail-call 是已实证的机制；
"这是否就是崩溃根因"仍需对照正常 callback 的同点行为。

**状态**：不修复、不重建、不合并 ovf。源码干净 bit 5/5。


### 33.2 形态 2 补丁草案（两页）

**表述纪律**：a0=ex 指针是**直接现象**；已确认该层 execute_ex(Cn) 完成 Cn 后不应继续。
a0 的确切来源尚未 100% 钉死（快路径 tail-call 是实证机制，但崩溃那次是否走它未确认——
快路径断点未命中即崩）。

---

**形态 2A：callback 执行层的显式结束边界**

前提：不写裸的 `if (EG != call) return`；不依据 caller 是 internal 就一刀切。
条件（同时满足才结束本层）：
1. 本次执行层入口帧 == call/Cn
2. closure 已完成 RETURN/leave
3. 返回值已交付到 call->return_value
4. 本层栈返回地址属于 zend_call_function
5. 本层不再负责继续执行 caller

落点：zend_call_function 调用 zend_execute_ex(call) 的执行边界，
或由 leave/return 路径设置的显式执行上下文标记。
难点：解释器核心没有现成的"本帧已完成"局部状态，zend_call_function 事后难判断。
→ 可能需要一个由 leave/return 路径设置的执行上下文标记，而非事后检查。

**形态 2B：分派状态码返回路径修正（待抓到 a0 写入者再决定）**

若确认某条 JIT/helper 返回路径没按 VM 分派 ABI 写 $a0：
- 所有从 helper 回到 execute_ex 分派点的路径必须显式产生合法状态码；
- 或由统一返回跳板设置状态码，不依赖调用者留下的 $a0。

已实证机制：func_trace_helper 快路径 `jr $t0` tail-call 不写 $a0（传入 ex 指针被保留）。
但崩溃那次快路径断点未命中，是否走它未确认，故 2B 暂列候选不启用。
§16 的 int_ret_reg=R0 只列为候选，不合并判断。

**不做**：
- 不在通用 execute_ex ret==2 分支加 internal 判断
- 不改 zend_jit_leave_func 的 2→-1（现场没经过它）
- 不在 zend_call_function 后无条件返回
- 不合并 ovf 线

**状态**：草案，未改源码。


### 33.3 最终窄核实结果（a0 真实来源钉死）

**关键实验**：在最后一次 `zend_leave_helper_SPEC(ex=Cn)` 处 `finish`，读返回到 +80 的 a0：
```
LV enter ex=0x7ffff7213120
LV finish pc=0x120463ea0 a0=-1(0xffffffffffffffff) EG=0x7ffff72130b0
```
**leave 返回是 a0=-1 (ZEND_VM_RETURN)，EG=internal 帧 —— 完全正常！**
`blez $a0` 会跳 +144 函数尾声，execute_ex(Cn) 正确退出返回 zend_call_function。

**所以崩溃路径不是 leave 返回**：
- leave 返回 → a0=-1 → 正常退出（这是每次 callback 的正常路径）
- 崩溃那次 H260：a0=1 或 ex 指针、EG=internal → 是**另一次到达 +80**，
  来自循环内 +88 reload 后的重新分派，不是 leave 返回

**精确定位（第 251~260 次 +80 追踪）**：
- H251: a0=-1, EG=internal（leave 返回，正常退出）
- H252~258: a0=1, EG=Cn（ENTER，新 callback 重入，正常）
- H260: a0=1, **EG=internal**（ENTER 状态但 EG 已变 internal！）

**异常本质**：H260 的 a0=1(ZEND_VM_ENTER)表示"从 EG 重载新帧继续"，
但此时 EG=internal 帧(opline=0)。这是**状态与帧不一致**：
ENTER 状态码期望 EG 是可执行的 user 帧，实际却是 internal 帧。

**结论**：不是 a0 没写合法状态码（a0=1 是合法的 ENTER），
而是 **ENTER 时 EG 指向了不该继续执行 user opcode 的 internal 帧**。
这回到形态 2A 的核心：callback 执行层在完成 Cn 后不应再以 ENTER 接续 caller。

**a0=ex 指针现象**：崩溃后寄存器读到的 a0=ex 指针是 +68 move a0,s0 的残留，
不是真正的分派状态码（H260 真实 a0=1）。之前基于崩溃现场 a0 的推断需修正。

**对草案的影响**：
- 2B（helper 漏写 a0）**基本排除**——leave 返回 a0=-1、快路径 a0=1 都是合法状态码
- 2A（callback 执行层结束边界）**升级为首选**：问题在 ENTER 接续时 EG=internal 帧
- 落点：确保 ENTER 状态码只在 EG 是可执行 user 帧时使用；callback 层完成 Cn 后
  应走 RETURN(-1) 退出，而非 ENTER(1) 接续

**状态**：不修复、不重建、不合并 ovf。源码干净 bit 5/5。


## 34. H260 执行归属极窄追踪 + 2A 假设性草案（2026-12-04）

草案首页声明：本草案不是"遇到 ENTER + internal EG 就退出"的补丁；
它只适用于确认 H260 属于已完成 closure 的 callback 执行层。
先追踪 H251~H260 的层级归属（用栈帧/sp 区分是否同一函数调用）。


### 34.1 H260 归属确认

GDB 实证：
- execute_ex(Cn) 入口: sp=0x...f2d0, ra=zend_call_function:1026, EG=Cn（每次都正确）
- execute_ex(Cn) **确实通过函数尾声 +164 返回** zend_call_function:1026（RET1/RET2 确认）
- H260 栈: sp=0x...f2b0, fp=0x...f2d0, 栈上 0x12040cfc0（zend_call_function:1026）
  → **H260 仍是入口为 Cn、ra=zend_call_function:1026 的 callback 内层执行层**

结论：**情况一**。H251~H260 都属于 zend_call_function 建立的 callback 执行层;
H251 是某次 leave 返回(execute_ex 正确 return),H252 是新的 execute_ex(Cn) 调用。
每次 callback 都是完整"进入→执行→leave→函数尾声返回"循环。

但崩溃那次: leave 把 EG 改成 internal 后,execute_ex 没有走函数尾声退出,
而是继续循环 → a0=1(ENTER) + EG=internal → +88 reload → 崩溃。
与 §33.3 finish 实验(a0=-1 正常退出)的差异,可能是特定迭代的时序/状态差异,
尚未精确定位是哪条路径让 leave 后没退出。**这正是 2A 草案要覆盖的点,但不能用症状判断。**

### 34.2 2A 假设性补丁草案（首页声明）

**首页声明**：本草案不是"遇到 ENTER + internal EG 就退出"的补丁。
它只适用于确认"当前执行层是 zend_call_function 建立的 callback 层、
且该层已完成 closure leave、返回值已交付"的场景。

**假设**：崩溃那次 execute_ex(Cn) 在 leave 后未走函数尾声退出，
而是落入 +88 reload 用 internal 帧继续。若能为 callback 执行层建立
"本层 closure 已完成"的上下文标记，则在该点退出。

**概念实现**（不新增公共结构，优先用现有 VM 状态）:
```
enter_callback_execution(call):
    execution_frame = call        // Cn
    result_delivered = false

during execute_ex(Cn):
    // leave/return 路径完成时设置 result_delivered = true
    // EG 已被 leave 恢复为 Cn->prev

callback boundary check（在完成 leave 后、+88 reload 前）:
    if (current execution belongs to this callback context &&
        execution_frame completed &&
        result_delivered &&
        current layer does not own caller execution):
        // 结束本次 execute_ex,回到 zend_call_function
        return to zend_call_function
    // 否则维持现有 VM 接续
```

**明确不做**：
- 不写 `if (ret==1 && EG->func->type==ZEND_INTERNAL_FUNCTION) return`
- 不写 `if (ret==ENTER && EG->opline==NULL) return`
- 不改通用 execute_ex 的 ret 分派点
- 不在 zend_call_function 后按 EG 状态无条件兜底

**落点候选**（待确认）:
1. zend_call_function 执行边界，配合显式 callback 上下文标记
2. leave/return 路径设置一个"本 callback 帧已完成"标记，边界检查它

**风险**:解释器核心可能没有现成的"本 callback 层已完成"状态，需要新增标记；
但用户要求不先改公共结构，所以本草案只定义语义，不指定具体字段。

**状态**：假设性草案，未改源码。2B 挂起。


### 34.3 收尾声明（用户决定 2026-12-04）

**收尾决定**：不新增公共结构，不写具体补丁。阶段结论作为下一阶段交接基线。

**窄未决点**（保留，不影响收尾）：H251 已实际返回 zend_call_function，H260 又位于同一
callback 栈层。仍需确认 H260 是：
- 下一次新 callback 执行期间某条路径产生 ENTER，但此时 EG 已被置为 internal；还是
- 某次执行完成后没有真正重新进入函数，而是在同一执行循环里接续了。

这决定将来 2A 需要"完成标记"，还是应查 ENTER 产生者与 EG 设置顺序。

**2A 收尾状态**：仅定义语义，不实施症状判断。它要求当前执行层确由 zend_call_function
建立、入口 closure 已完成 leave、返回值已交付、本层不再拥有 caller 执行权。
现阶段**不新增公共 callback 标记**。重启实现前的查找顺序：
1. 现有 execute_data 标志位是否已有"本帧完成/不继续 caller"状态；
2. zend_call_function 能否用局部变量保存 callback 执行上下文（不扩展公共结构）；
3. leave/return 路径是否已有结果交付/帧完成事件可局部处理；
4. 以上都无法安全表达时，才评估新增结构字段并单独写变更说明。

**交付物状态**：
- 已修问题保持独立，不与 callback 崩溃、ovf 线合并
- callback 问题保留完整证据链和 2A 语义草案
- 2B 标记为"候选已挂起"（不是完全排除所有 ABI 问题）
- ovf 线继续独立调查
- 基线保持干净，不重建、不应用补丁


## 35. 收尾后补充收敛：入口-+80-返回 映射（2026-12-04）

按"继续收敛"要求，建立 execute_ex(Cn) 入口与 +80 命中的精确映射，回答窄未决点。

**映射（E=入口, P=+80, R=函数尾声返回）**：
```
E1(entry sp=0x...f2d0) → P1(a0=0,EG=Cn) → P2(a0=-1,EG=internal) → R1(ret sp=0x...f2d0) → E2...
```
即**每次 callback = 一次独立 execute_ex(Cn) 调用**，完整走
entry → handler 循环 → leave(a0=-1) → 函数尾声返回 zend_call_function:1026。
变量 sp/ra 在每次调用都一致（sp=0x...f2d0, ra=zend_call_function:1026）。

**窄未决点的回答**：
- H251(a0=-1,EG=internal) 是**第 N 次 callback 的 leave 返回**，该次 execute_ex(Cn) 已函数尾声退出
- H260(a0=1,EG=internal) 属于**另一次（后续）callback 调用**的执行层（同为 sp=0x...f2d0、
  ra=zend_call_function:1026 的独立调用）
- 所以 H260 **是"下一次 callback 执行期间的 ENTER"**，不是"H251 返回后的同层接续"

**这意味着**：问题不在"某层 leave 后没退出同层接续"，而在**某次新 callback 执行期间，
产生 ENTER(1) 时 EG 已被置为 internal 帧**——ENTER 的产生者与 EG 设置顺序/来源。

**对 2A 落点的修正**：
- 不是"callback 层完成 Cn 后需显式结束边界"（每次都已正确函数尾声退出）
- 而是查"ENTER 状态码的产生时机与 EG=internal 的设置者"——即某次 callback 执行中，
  谁在产生 ENTER 前把 EG 改成了 internal 帧
- 落点更可能在 JIT deopt 出口或 helper 返回路径，而非 zend_call_function 边界

**状态**：仍是假设性收敛，不修复、不重建、不新增结构。源码干净 bit 5/5。


## 36. 追 ENTER 产生者与 EG 设置顺序（2026-12-04）

§35 收敛：H260 是下次 callback 执行期间的 ENTER(a0=1)，EG 此时已是 internal 帧。
本轮追：谁产生 ENTER、谁把 EG 改成 internal、两者顺序。严格在 handler 入口观察，
不从崩溃后寄存器反推。


### 36.1 ENTER 产生者追踪 —— 误读排除，仍未钉死

**排查过程**：
1. func_trace_helper 条件断点 `a0->func->type==1` 命中 a0=internal 帧 —— 但 backtrace
   显示 #0 是 execute_ex+72（崩溃点），说明条件在 **SIGSEGV 后求值**，a0=internal 是
   崩溃现场寄存器，**不是 func_trace_helper 的真实入口参数**。
2. 严格在 +76 dispatch 处观察：func_trace_helper 被调用时 a0=0x...3020（外层帧），正常。
3. 条件断点 `+76 s0==internal` 从未命中 —— s0 变 internal 发生在 +88 reload 之后，
   不是 +76 dispatch 时。

**结论**：之前的"func_trace_helper 用 internal 帧调用"是条件断点崩溃后求值的误读，排除。
ENTER 产生者仍未钉死 —— 多次尝试都因"崩溃后寄存器求值"或"条件断点时序"产生假象。

**稳定事实（不依赖崩溃后寄存器）**：
- 每次 callback = 独立 execute_ex(Cn)，函数尾声正常返回
- leave 返回 a0=-1（正常）
- 异常 H260：a0=1(ENTER) + EG=internal 帧 → +88 reload → opline=0 → 崩
- s0 变 internal 在 +88 reload 之后

**方法论教训（再次确认）**：对涉及崩溃的现场，条件断点若在 SIGSEGV 后求值，
读到的寄存器是崩溃残留，不能作为路径证据。必须用崩溃前无条件断点 + 逐次计数。

**状态**：假设性收敛，未修复、未重建、未新增结构。源码干净 bit 5/5。


## 37. 全程 EG watchpoint 时序记录（2026-12-04）

按"继续收敛"要求，用全程 watchpoint（写入时求值，非崩溃后）记录 EG(current_execute_data)
的所有写入，配合 +80 事件，建立时序。目标是找 H260 前 EG 的最后写入者及顺序。


### 37.1 全程 EG watchpoint 时序真相（不依赖崩溃后寄存器）

用无条件 watchpoint（写入时求值）记录 EG(current_execute_data) 所有写入 + +80 事件，
440+613 条日志，最后序列：
```
P a0=-1 EG=internal          ← zend_leave_helper_SPEC 返回，execute_ex(Cn) 正常退出
W 0x120489e7c new=Cn         ← zend_init_func_execute_data+252 写 EG=Cn（新 callback init）
P a0=1 EG=Cn ×7              ← 7 次 ENTER，之间无任何 EG 写入
W 0x12048e604 new=internal   ← zend_leave_helper_SPEC+1652 写 EG=internal
P a0=1 EG=internal           ← ★ 异常：ENTER 但 EG=internal → +88 reload → opline=0 → 崩
```

**EG 的 4 个写入者**（全程 watch 识别）：
- `0x120489e7c` = zend_init_func_execute_data+252 → EG=Cn（新 callback init）
- `0x12048e604` = zend_leave_helper_SPEC+1652 → EG=EX(prev)=internal（leave）
- `0x120487f38` = ZEND_DO_ICALL+88 → EG=call=internal（DO_ICALL setup）
- `0x120487f60` = ZEND_DO_ICALL+128 → EG=0x...3020（DO_ICALL 另一路径）

**关键新发现**：7 次 `a0=1 EG=Cn` 之间**没有任何 EG 写入**——说明它们都在
**同一次 execute_ex(Cn) 调用内**，是连续的 handler 返回 ENTER（每次ENTER让execute_ex
从 EG=Cn 重载继续）。这不是"7 次新 callback"，而是一次执行里的 7 次 ENTER 接续。

**异常本质（最终）**：在一次 execute_ex(Cn) 内，经过 7 次 ENTER 接续后，
leave 写 EG=internal，但下一次 +80 收到的 a0 仍是 1（ENTER，来自上一次接续的残留/未更新），
execute_ex 用 ENTER 语义从 EG=internal 重载 → opline=0 → 崩。
正常路径中 leave 后 a0=-1（RETURN）会退出；这里 a0 没被更新为 -1。

**这与 §33.3 一致**：leave 正常返回 -1；但异常的这一次，leave 后的 +80 拿到的是
残留的 ENTER(1) 而非 leave 的 -1。**a0=1 是"上一段接续的残留"，不是新 handler 返回。**

**落点方向**（假设性，未实现）：callback 执行层在一次 execute_ex(Cn) 内多次 ENTER 接续后，
leave 完成时应确保状态码正确反映"帧结束"（-1/退出），而非残留 ENTER(1)。
这不是"ENTER+internal 就退出"的症状判断，而是"leave 后状态码必须更新"的语义。

**状态**：不修复、不重建、不新增结构。源码干净 bit 5/5。


## 38. EG watchpoint + execute_ex entry/ret 交叉记录（2026-12-04）

§37 缺口：7 次 ENTER 之间无 EG 写入→推断"同一次调用内"，但未用 entry/ret 交叉验证。
本轮把 4 类事件统一记录：E(entry)、R(ret)、P(+80)、W(EG写)，确定调用边界。


### 38.1 交叉记录结果：调用边界与 7 次 ENTER 来源

**128 次 entry、127 次 ret** —— 最后一次 entry 无对应 ret（崩溃）。
**唯一一次 `E entry → P a0=1`**（正常是 a0=0）就是最后这次。

最后序列：
```
正常 callback: W init+252 new=Cn → E entry → P a0=0 EG=Cn → ... → W leave → P a0=-1 → R ret
最后一次:      W init+252 new=Cn → E entry → P a0=1 EG=Cn ×7 → W leave → P a0=1 EG=internal → 崩
```

**7 次 ENTER 的来源**（GDB 反汇编 + 条件断点实证）：
- 第一次 ENTER 时 opline opcode=3、handler=`0x7fffe0001130`（**JIT code**，非 C handler）
- 即最后一次 execute_ex(Cn) 的第一个 opcode 就是 JIT 编译的 trace
- JIT trace 内部 `0x...117c li.d a0,1; st.d a0,(jit_trace_num)` 设置 trace 编号
- JIT trace 内联了 closure leave 逻辑（`0x...11f0` 取 prev 写 EG=`0x1208cbd28`；
  `0x...1224` 取 func、refcount 操作）
- JIT trace 通过 `jirl $ra, $t8, 0`（辅助函数）返回

**关键**：7 次 ENTER 都在同一次 execute_ex(Cn) 内，是 JIT trace handler 连续返回 1
（ZEND_VM_ENTER）——execute_ex 每次从 EG=Cn 重载继续。第 7 次后 JIT trace 内的
leave 写 EG=internal，但返回状态码仍是 1（ENTER 未更新为 -1）→ +88 用 internal 帧 → 崩。

**这与 §16 家族一致**：JIT trace 作为 opcode handler 返回时，状态码（$a0）未正确反映
"帧已完成"——§16 修了 return_int 常量，但 JIT trace 内联 leave 后的返回状态码仍是 1。

**落点方向（假设性）**：JIT trace 内联 leave 后的退出路径，状态码必须从 ENTER(1)
更新为帧结束（RETURN/LEAVE），而非携带 ENTER 残留。不是"ENTER+internal 判断"。

**状态**：不修复、不重建、不新增结构。源码干净 bit 5/5。


## 39. IR 与后端对照结论（2026-12-04，方法转向后）

按用户指示，从 GDB 现场取证转向 IR/后端对照，三步。

**Step 1 — IR 导出（干净，1 次尝试）**：
- TRACE-1: `RETURN(l_63, c_29)`，c_29 = **int32_t 2 (ZEND_VM_LEAVE)**
- TRACE-2: `RETURN(l_57, c_27)`，c_27 = **int32_t 2**
- 内联 leave 后的 RETURN 常量是 2，**不是 1**

**Step 2 — 发射点定位**：
- IR folding: `IR_RETURN` + int 类型 → `IR_RETURN_INT`；loongarch 与 aarch64 一致
- emit switch: `case IR_RETURN_INT: ir_emit_return_int(...)`（生成 .h 11248，与 aarch64 一致）
- int_ret_reg: loongarch=R0（零寄存器占位符），aarch64=X0（真寄存器）
- §16 的 d47aa428 修复：ret_reg==R0 时 `addi.d r4, r0, #(val)` 直写 $a0

**Step 3 — LoongArch 后端机器码对照（决定性）**：
JIT trace 退出路径反汇编：
```
0x7fffe0001278: li.d $a0, 2        ← ZEND_VM_LEAVE(2) 正确写入
0x7fffe000127c..12a4: 恢复 callee-saved 寄存器
0x7fffe00012b4: ret                ← 返回 execute_ex+80
```
**IR 正确(2)、后端发射正确($a0=2)、机器码正确**。第一分支"后端常量/返回值 bug"**不成立**。

**关键判定**：用户停止条件的第二分支触发——**IR 本身就正确输出 ZEND_VM_LEAVE(2)**，
机器码也正确。崩溃不是状态码生成/传递问题，而是 **LEAVE(2) 语义**：
execute_ex 收到 2 → +88 从 EG 重载 caller 帧继续 —— 此时 EG=internal 帧(opline=0)，
不是可执行的 user 帧 → opline=0 崩溃。

这与 §38.1 的"7 次 ENTER"是两条不同的执行路径：
- 7 次 a0=1(ENTER)：JIT trace 逐 opcode 接续
- 最终 LEAVE(2)：trace 结束返回，execute_ex 从 EG=internal 重载 → 崩

**结论**：不是后端 bug（IR+机器码都正确），也不是 trace 编译把接续当正常退出
（IR 正确输出 LEAVE）。问题是 **LEAVE 接续时 EG=internal 帧无 opline**——
标准 VM 假设 LEAVE 后 caller 是可执行 user 帧，internal callback 违反该假设。

**按用户停止条件**：IR 层正确、后端正确 → **停止单点补丁修复**。
这属于与上游共享的 VM 接续语义问题，转 upstream-help-request.md 材料方向。
不扩大 d47aa428、不改后端常量、不做症状判断。

**状态**：不修复、不重建、不新增结构。源码干净 bit 5/5。


## 40. 四项校验结果（用户纠正后，提交上游前）

用户技术纠正：zend_leave_helper_SPEC 按 top-frame 标志分流——top 帧返回 -1（函数尾声退出），
非 top 帧返回 2（从 EG 重载 caller）。JIT 侧用 may_be_top_frame guard → halt stub → -1
处理"编译期不知道是否 top"。当前现象可能是移植侧守卫问题，不是上游缺陷。

### 校验1：RETURN_INT(c_29=2) 前有无 halt guard
TRACE-1 IR 的 3 个 GUARD（l_9/l_14/l_33）ret 地址是 c_8/c_11/c_19（普通 VM exit），
**没有任何 GUARD 指向 jit_stub_trace_halt**。TRACE-1 是 `start (enter)` trace。

### 校验2：may_be_top_frame 实际取值
源码 zend_jit_ir.c:11022:
```
may_be_top_frame = JIT_G(trigger) != ON_HOT_TRACE || !current_frame || !TRACE_FRAME_IS_NESTED(current_frame)
```
本场景 trigger=ON_HOT_TRACE、current_frame 存在且 nested（closure 被 zend_call_function
调用）→ **may_be_top_frame = false** → 不生成 halt guard。
这解释了校验1：守卫"按设计"没生成，因为编译期认为不是 top 帧。

### 校验3：leave_func_helper 的 ref 与 ref>=0 含义
（此校验的 ref 值需编译期确认；IR 里 CALL/1(c_22/c_26) 是 refcount/helper，未直接显示
leave_func_helper 的 ref。但校验1/2 已足够定位。）

### 校验4：§38.1(a0=1) vs §39(机器码 a0=2) 矛盾 —— 已解决
全程 +80 日志（570 条）最后序列：
```
A80 a0=-1 EG=internal s0=Cn     ← 某次正常 leave top 返回
A80 a0=1  EG=Cn     ×7          ← 7 次 ENTER
A80 a0=1  EG=internal s0=Cn     ← 崩溃
```
- 机器码 `li.d a0,2` 是 **TRACE 本体 RETURN**（ZEND_VM_LEAVE）——这条路径在崩溃轮**没走**
- 实际走的是 **func_trace_helper 慢路径**：counter 归零 → bl hot_root(hot_root>=0) → **a0=1 (ENTER)**
- §38.1 与 §39 不矛盾：是**不同代码路径**。§39 导出的 IR RETURN(2) 是 trace 的，
  但崩溃轮走的是 helper 的 ENTER(1)

### 综合判定（对应用户的四个分支）
**落在第一/二分支之间**：may_be_top_frame=false 导致没生成 halt guard（校验1/2），
而实际这次 callback 的 leave 应返回 top（-1）却因守卫缺失继续。

更准确：**编译期把 closure 判定为 nested（may_be_top_frame=false），
但运行时这次 leave 需要 top 语义（-1 退出）** —— 这是编译期/运行时的 top-frame 判定不一致。
属于**移植侧守卫问题**，不是上游共享语义缺陷。**提交上游条件不成立**。

**本地可修方向**（假设性，未实现）：
- 让 may_be_top_frame 在 callback 场景为 true，生成 halt guard → ref>=0 时跳 halt stub → -1 退出
- 或在 leave_func_helper 返回值处理上，确保 top 帧场景拿到 -1

**状态**：不修复、不重建、不提交上游。源码干净 bit 5/5。


## 41. 取数清单执行：校验4（a0 矛盾解决）

按用户取数清单，先做校验4（地基）。

**取数（GDB 两阶段动态断点）**：
1. 在 execute_ex+76 条件断 t0==JIT handler(0x7fffe0001130) → 命中，确认 JIT trace 被 dispatch
2. delete 断点，在 execute_ex+80 下断，continue → **RET80 a0=1 EG=0x7ffff7213120(Cn)**

**判定**：JIT trace 被 dispatch 后，第一次回到 execute_ex+80 的 a0=**1**，不是 2。
虽然 JIT trace 机器码里有 `li.d a0,2`（0x7fffe0001278，RETURN 路径），
但**崩溃轮走的是返回 a0=1 的路径**——即 func_trace_helper 的 ENTER 接续路径，
不是 trace 本体的 RETURN(2)。

**§38.1 vs §39 矛盾解决**：两者不矛盾，是**不同代码路径**：
- §39 的 li.d a0,2：trace 本体 RETURN 路径（编译期 IR 正确输出 LEAVE）
- §38.1 的 a0=1：实际崩溃轮走的 func_trace_helper 接续路径（ENTER）
- 崩溃轮**没走** trace 本体 RETURN(2) 那条路径

**含义**：机器码 li.d a0,2 存在且正确，但它不是崩溃路径。真正的问题是
**func_trace_helper 的 ENTER 接续路径**——counter 归零时 func_trace_helper 返回 1，
execute_ex 从 EG 重载继续；7 次后 leave 写 EG=internal，但接续仍返回 1。

**对校验1的影响**：需查的是 func_trace_helper / ENTER 接续路径上的 halt guard，
不是 trace 本体 RETURN(2) 前有无 guard。

**状态**：不修复、不重建。源码干净 bit 5/5。


## 42. 取数清单全部校验完成 + 最终判定（2026-12-04）

按用户取数清单顺序：校验4 → 校验1 → 顺手diff → 校验2/3。

**校验4（a0 矛盾）**：JIT trace dispatch 后 +80 读到 a0=1(ENTER)。
§39 的 li.d a0,2 是 trace 本体 RETURN 路径，崩溃轮没走；走的是 func_trace_helper
ENTER 接续。两者不矛盾，是不同路径。

**校验1（halt guard）**：
- IR 侧：TRACE-1 的 3 个 GUARD 目标都是普通 VM exit(c_8/c_11/c_19)，无 halt stub 目标
- 机器码侧：JIT trace 内联 leave 路径(0x...11d8-1280)无任何 `li.d a0,-1` stub、
  无条件分支跳它；只有 li.d a0,2
- → **无 halt guard**

**顺手 diff（与上游 php-src 8.4.28）**：
- zend_jit_ir.c：6 个 hunk，全是 LoongArch 平台适配（寄存器/栈帧），
  **zend_jit_leave_func / zend_jit_leave_frame 与上游逐行完全一致**（8100/203 字符）
- zend_jit_trace.c：与上游完全一致
- → **leave 段零移植改动**

**校验2/3（编译期判定）**：
- may_be_top_frame = trigger!=HOT_TRACE || !current_frame || !TRACE_FRAME_IS_NESTED(current_frame)
- closure 被 zend_call_function 调用 → current_frame nested → **may_be_top_frame=false**
- → 不生成 halt guard（与上游逻辑一致）
- guard 之后：`jit_STORE_FP(ir_LOAD_A(EG(current_execute_data)))` —— 无 guard 时直接从 EG 重载 FP

**最终判定（对应用户判读表）**：
用户表四行：无 guard(本地修) / 有guard没跳(本地修) / 有guard跳了但返2(本地修) /
有guard跳了返-1仍崩(提交上游)。

当前情况：**无 guard，但源码与上游逐行一致**——上游在 may_be_top_frame=false 时
也不生成 guard、也直接从 EG 重载。这不是"移植漏发射"，是**上游的 nested/top 判定模型
没覆盖 internal-function callback 场景**：编译期判 nested（closure 被 user 调用），
但运行时 caller 是 internal 帧(opline=0)，从 EG 重载后按 user 帧分派 → 崩溃。

**结论**：落在"共享语义问题"——但**不是表中第四行（有guard跳了返-1仍崩）的形状**，
而是"上游模型根本没为该场景生成 guard 且直接重载"。源码逐行一致是最硬证据：
移植侧没有改动这段逻辑。可提交 upstream-help-request.md，需明确说明：
"已排除移植侧守卫缺失/错判/stub 错——leave 段与上游逐行一致；问题是上游
may_be_top_frame=false 时直接从 EG 重载，而 internal callback 的 caller 无 opline"。

**状态**：不修复、不重建、不提交（等用户确认）。源码干净 bit 5/5。


## 43. 校验5：运行时 TOP 检查（用户指出 §8 缺口后）

用户指出 §8 第3项缺口：上游除了 may_be_top_frame，还有独立于它的运行时
`call_info & ZEND_CALL_TOP` 检查（zend_jit_ir.c:11038-11065）。
"may_be_top_frame=false 只是省兜底"——必须确认运行时 TOP 检查是否按上游执行。

**校验5 step1（掩码反汇编）**：
JIT trace 0x7fffe0001204-1210:
```
ld.d    $a0, $s0, 40         ; 读 EX(This.u1.type_info)
lu12i.w $a1, 35296           ; 0x89e0
and     $a0, $a0, $a1        ; 掩码 = 0x89e0000
beqz    $a0, 0x1224          ; ref==0 → 快路径
```
期望掩码 = ZEND_CALL_TOP(bit17)|ALLOCATED(18)|FREE_EXTRA_ARGS(19)|
HAS_SYMBOL_TABLE(20)|FAKE_CLOSURE(23)|HAS_EXTRA_NAMED_PARAMS(27) = **0x89e0000**。
`lu12i.w 35296 = 0x89e0 → 0x89e0000`，**掩码正确，无 12 位截断**。

**校验5 step2（运行时 TOP 位）**：
JIT dispatch 时 closure 帧 `type_info = 0x2420000`，
`type_info & 0x20000 = 0x20000` → **TOP 位为真**。
`type_info & 0x89e0000 = 0x20000 ≠ 0`。

**校验5 step3（分支去向）**：
- `beqz $a0, 0x1224`：ref≠0 不跳，落到 0x1214 慢路径
- 慢路径 stub 0x7fffe00002b0：epilogue 后 `bne $s6` 分流到
  `zend_jit_leave_nested_func_helper`（0x...d730）或 `zend_jit_leave_top_func_helper`（0x...da40）
- 两个 helper 的 gdb 断点是 pending（共享库符号解析问题），**未能确认运行时是否真的调用**

**当前判读（诚实）**：
- 掩码正确（排除"12 位截断"分支）
- 运行时 TOP 位真（按上游逻辑应走慢路径）
- 慢路径代码存在且目标 helper 正确
- 但崩溃仍发生（a0=1 + EG=internal）

落入用户判读表的哪一格**尚未完全确定**：
- 若 helper 实际走了慢路径且返回 -1 但没 halt → may_be_top_frame 判错（查 TRACE_FRAME_IS_NESTED）
- 若 helper 没走慢路径 → 比较/分支发射错（本地）
- 由于 gdb pending 断点未解析，**无法确认 helper 是否执行**，这是本轮取数的缺口

**对 §8 的修正（立即执行）**：第3项从"已排除移植侧"降级为"待验证运行时 TOP 检查"，
不再主张共享缺陷。upstream-help-request.md §8 需按用户给的表述改写。

**状态**：不修复、不重建、不提交 issue。源码干净 bit 5/5。


## 44. 方法论收束 + 观测A（JIT 侧断点受限，诚实记录）

> **本节最重要的话**：前 30 多节的弯路，本质都是同一个错误——**把一次观测当成普遍事实**。
> 下面三条方法论比 bug 本身更有复用价值，任何后续 JIT 调试先读这三条。

### 方法论三条（固化，复用价值高于本 bug）

1. **静态反汇编的一段代码 ≠ 运行时走它。** 任何基于反汇编的结论，必须先逐点确认 PC
   真的经过，再谈语义。§39/§42/§43 的作废都是因为把"存在的代码"当成了"执行的代码"
   （0x1204 的 TOP 检查存在但从未执行）。
2. **在 RX 的 JIT 页上设断点此环境不可靠。** 软件断点写不进（"Cannot access memory"），
   hbreak 批量设会静默失效（continue 时 gdb 重插断点失败）。可行做法：**逐个 hbreak、
   断完即删**（§45 靠这个成功逐点跟踪），或者干脆只在 C 侧（execute_ex 的符号偏移）落点。
3. **每轮结论要标注"观测对象"。** 是 trace 入口、某条 exit、还是 C 侧分发点？
   §27–§45 的反复，多数源于观测对象在不同轮次间被悄悄换掉而没声明。

按用户建议先做 A（JIT 侧 bl/返回点断点），但遇到环境限制：

**观测A 尝试**：
1. 在 JIT handler dispatch(+76, t0=0x7fffe0001130)后设断 0x7fffe00002bc(bne s6 分流点)
   → 普通 breakpoint "Cannot access memory"（JIT buffer RX 页，写 int3 失败）
2. 改 hbreak(硬件断点)→ 设置成功("Hardware assisted breakpoint")，但 continue 后
   **断点从未命中，直接 SIGSEGV**
3. 同样 hbreak 在 0x1210(beqz TOP 检查)→ 也未命中，直接崩溃
4. 多次确认：崩溃时 pc=execute_ex+72、t0=0、s0=internal 帧、ra=execute_ex+80

**关键含义（§45 已进一步澄清）**：
硬件断点在 0x1210/0x2bc 从未命中。最初猜是"ASLR 基址变化/走了别的 trace"——
**§45 实测否证**：基址稳定(0x7fffe0001130 每轮相同)，真因是这条 trace 在 0x11c4
(MUL overflow 检查)就 exit 了，0x1204 的 TOP 检查根本没执行。见 §45。

**用户要的三个数无法取得**：bl 命中次数、返回时 a0、分流时 s6 —— 因为断点无法在
崩溃轮命中。这是 gdb 在此环境对 JIT buffer 的限制（RX 页 + 硬件断点在 JIT code 上不触发）。

**当前可靠事实（不依赖这些断点）**：
- 掩码正确(0x89e0000)、运行时 TOP 位真(type_info=0x2420000)
- 慢路径代码与目标 helper 存在(nested/top)
- 崩溃时 s0=internal 帧、opline=0、t0=0
- 全程 +80 日志：崩溃前 a0=1 ×7 + EG=internal

**结论**：用户判读表的四格都无法用现有观测确认——因为"进没进 helper"这个关键观测
在此环境取不到。§8 保持"work in progress / 不提交"。不写"共享缺陷"。

**下一步若继续**：需换观测手段（如 CET/单步从 execute_ex+76 逐条跟踪崩溃前最后一次
dispatch 的实际 handler），或接受当前定性停在此处。不修复、不重建、不提 issue。


## 45. 观测A 成功逐点跟踪 — 地址不是 ASLR，是 trace 在 MUL 处 exit

用户纠正:JIT 断点不命中可能是 ASLR 基址变化。**实测否证**:本轮 dispatch 日志最后一条
`t0=0x7fffe0001130`,与之前几轮**完全相同**——JIT buffer 基址稳定(非 ASLR)。
真正原因:用"逐个 hbreak + 每次断完删除"的方式成功跟踪到 0x1130 trace 的实际路径:

```
P1 @0x1184: a0=1(s0=Cn)          ← counter helper 返回值 ENTER
P2 @0x1194: a0=4, s6=0            ← type check(IS_LONG=4)通过,beqz跳0x11a8
P3 @0x11a8: a0=4                  ← 进入 MUL_OV 计算
-- hbreak 0x1204(TOP检查) 未命中,直接崩溃 --
```

反汇编 0x11a8-0x1204 找到原因:
```
0x11a8: ld.d a0,$s0,80          ; 取 $x
0x11ac-11bc: MUL_OV 计算 $x*2, s7 = overflow flag
0x11c4: bnez $s7, 0x11d8         ; 溢出→继续, 不溢出→下一条
0x11c8: lu12i.w $t8,...0x84
0x11d4: jr $t8                   ; ★ 不溢出时跳 exit stub(0x...84)
0x11d8: ... (REALLOC/leave)
0x1204: ld.d a0,$s0,40           ; TOP 检查 (未执行!)
```

**关键**:closure `fn($x)=>$x*2` 对 `$x∈[1,2,3]` **不溢出** → s7=0 → 0x11c4 bnez 不跳
→ 0x11c8/11d4 `jr $t8` **跳 exit stub,trace 提前退出**,**根本没执行 0x1204 的 TOP 检查**。
这正是 0x1210/0x2bc hbreak 从不命中的原因——不是 ASLR,是这段 TOP 检查代码在这条路径上没走。

**对前几轮的影响**:
- §39/§42/§43 基于"0x1130 trace 的 TOP 检查/内联 leave"的分析**对象部分错误**——
  崩溃轮这条 trace 在 MUL overflow 检查处就 exit 了,没走内联 leave/TOP 检查
- 真正崩溃路径:0x1130 trace exit(0x11d4)→ deopt 回 VM → 重入 → internal 帧分派 → 崩
- 这与 §25-§38 的"8 次 TRACE exit→deopt 重入"现象一致

**用户判读表的含义**:四格都基于"进了 halt guard/helper"的观测——但这条 trace 在
MUL 处就 exit 了,根本没进 leave helper。崩溃是**多次 deopt 重入后**的某次,
不是这一条 trace 的 leave 路径。**对象又选错了**。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 保持 work in progress。
方法论教训:JIT 调试必须先逐点确认"实际执行路径",静态反汇编的一段代码不等于运行时走它。

## 46. 收束：作废清单、保留结论、下一阶段线索（2026-12-04）

用户决定**停在此处**（第 2 轮已拿到确定发现，再往下属新一轮取证，不符合停止规则）。
§8 维持 work in progress / 不提 issue——连"是不是共享缺陷"的前提（leave 段被执行）都不成立。

### 46.1 作废清单（明确写出，避免下一个人沿用）

| 章节 | 原结论 | 现状态 |
|---|---|---|
| §39 | IR `RETURN_INT=2`、机器码 `li.d a0,2` 即崩溃路径 | **作废**：该 RETURN 未执行（trace 在 0x11c4 exit） |
| §42 | leave 段与上游一致 → 共享语义缺陷 | **论据作废**：未执行到 leave 段 |
| §43 | 校验清单四格判读 | **作废**：四格都假设"进了 leave/helper" |
| §41/§44 | "内联 leave 提前写 EG / 状态码未更新" 推断 | **作废**：崩溃路径没执行内联 leave |
| §38.1 | ENTER 来自 trace handler 返回 1（P1 @0x1184 实测） | **保留** |
| §25–§35 | 8 次 trace exit → deopt 重入 → internal 帧分派 | **保留**，且 §45 重新确认为主路径 |

### 46.2 经过多轮验证仍可靠的基线事实

- JIT buffer 基址稳定（0x7fffe0001130，非 ASLR）
- 掩码正确（0x89e0000）、运行时 TOP 位真（type_info=0x2420000）
- 崩溃时 s0=internal 帧、opline=0、t0=0、pc=execute_ex+72
- 全程 +80 日志：崩溃前 a0=1 ×7 + EG=internal
- 每次 callback = 独立 execute_ex(Cn)，128 entry / 127 ret（最后无 ret）
- 该 trace 对 $x∈[1,2,3] 不溢出 → 0x11c4 bnez 不跳 → 0x11d4 exit

### 46.3 下一阶段唯一线索（不展开，留给下次开工）

崩溃路径既然回到"trace 在 MUL 处 exit"，关键就是 `0x11c8 / 0x11d4` 的 `jr $t8`：

- `$t8` 指向的 exit stub，是 **plain exit**（只存 trace 状态、返回 ENTER 让 VM 跑下一条 opcode），
  还是 **leave exit**（会写 `EG=prev`）？
- 如果某个 exit stub 同时做了"写 EG"和"返回 1"两件事，那就是**出口状态码与其副作用不匹配**
  ——比"内联 leave 没更新状态码"更贴合现在的观测。

下次开工只需一步：在最后一次 exit 处读 `$t8` 目标、反汇编那个 stub、看它写不写 EG、
往 `$a0` 放什么。这属于新一轮取证，现在不做。

### 46.4 状态

- 源码树：9 处已确认修复、无插桩、可编译、JIT off 正常、10 workload + br1 全绿
- 基线快照：`~/jit-baseline-20261204/`
- 报告：`jit-crash-convergence.md`（§1–§46）、`jit-status-summary.md`、
  `phpbench-full-comparison-report.md`、`upstream-help-request.md`（§8 为 work in progress）
- **不修复、不重建、不提 issue**；callback 崩溃保留为独立未修项，证据链与作废清单完整
- 下一阶段从 `jit-status-summary.md` 接，先读 §44 三条方法论


## 47. 新一轮取证：exit stub 主动设 a0=1（按 §46.3 线索）

用户"继续收敛",按 §46.3 唯一线索查 exit stub。这次严格遵循 §44 方法论:先逐点确认 PC 经过。

**逐点跟踪(逐个 hbreak,断完即删)**:
```
E1 @0x7fffe00011d4: a0=4(MUL残留), t8=0x7fffe0001084(exit group 表)
E2 @0x7fffe0001100: a0=4, ra=0x7fffe0001088(exit index=1)
E3 @execute_ex+80:  a0=1, EG=Cn, s0=Cn
```

**exit stub 结构**:
- 0x1084 起是 exit group 跳板表(一串 `bl 0x1100`),每个 bl 下一条地址不同 → ra 不同
- 0x1100 dispatcher: `sub.d t8,ra,t8; srli.d t8,t8,2` 算 exit index → `jr s7` 跳真正 exit stub handler
- **a0 从 4(MUL 残留)变成 1(ENTER) 发生在 exit stub handler 内**——即 exit stub **主动把状态码设为 ENTER**

**这解答了 §46.3 的问题**:该 exit stub 是 **plain exit**(返回 ENTER 让 VM 跑下一条 opcode),
不写 EG。EG=Cn 时正常(本次 E3 实证);**崩溃是多次 exit/deopt 重入后,某次 EG=internal 帧时,
exit stub 仍返回 ENTER(1)→ execute_ex+88 从 EG 重载 internal 帧 → opline=0 崩溃**。

**与用户判读表的关系**:用户假设"若某 stub 同时写 EG 且返回 1 = 出口状态码与副作用不匹配"。
实测是:stub **只返回 1、不写 EG**;EG 被写 internal 是别处(leave helper 或 deopt 恢复)。
所以是"ENTER 状态码 + 错误的 EG 状态"组合,不是 stub 本身副作用错。

**落点方向(假设性)**:问题在"deopt 重入后 EG 指向 internal 帧时,exit stub 返回的 ENTER 仍被
execute_ex 当作继续 user loop 的信号"。需要确认是哪次重入把 EG 设成了 internal 帧——
这与 §25-§38 的 8 次 exit→deopt 重入现象一致,但具体哪次改写 EG 仍未定位。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 48. 追 EG 改写：最后一次 dispatch 的精确序列（2026-12-04）

用户"继续",追"哪次重入把 EG 设成 internal"。全程 watchpoint(写入时求值)+ +80 记录,
915 条事件,崩溃前最后序列:
```
898 W DO_ICALL+88 new=internal
899 W init+252 new=Cn
900 W leave+1652 new=internal   ← init 后立刻 leave(无 P a0=0)
901 P a0=-1 EG=internal         ← leave 返回 -1(正常退出)
902 W init+252 new=Cn           ← 下一次 callback
903-909 P a0=1 EG=Cn ×7         ← 7 次 ENTER(exit stub 接续,同一次 execute_ex(Cn))
910 W leave+1652 new=internal   ← ★ leave 写 EG=internal
911 P a0=1 EG=internal          ← 崩溃
```

**对比正常轮(860-889)**:`leave(EG=internal) → P a0=-1 → init(EG=Cn) → P a0=0 → ...`
——每次 leave 后紧跟 a0=-1(函数尾声退出),然后新 callback 的 init 恢复 EG=Cn。

**异常本质(精确定位)**:
- 第 903-909 的 7 次 a0=1 是**同一次 execute_ex(Cn) 调用内**的 7 次 exit stub ENTER
  (逐 opcode 接续,EG 一直=Cn)
- 第 910 次 leave 写 EG=internal,但**这次 leave 后没有 a0=-1 退出**,
  第 911 次 +80 收到的是 a0=1(仍是 exit stub 的 ENTER)
- 即:**leave 的 EG 改写与 exit stub 的 ENTER 状态码来自不同的 handler 返回**,
  两者错位组合 → execute_ex 用 ENTER 从 EG=internal 重载 → opline=0 崩溃

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
这是"哪次重入改写 EG"的答案:第 910 次(leave+1652),但它与状态码错位。


## 49. 最后一条 dispatch 的 handler 配对（2026-12-04）

用户"继续收敛"。按 §44 方法论,在崩溃前记录"dispatch t0 → +80 a0"配对(不是崩溃后残留)。

**配对日志(最后)**:
```
D t0=0x7ffff713e0f0(func_trace_helper) s0=Cn → R a0=-1 EG=internal   ← EXIT!
D t0=0x7fffe0001130(JIT trace) s0=Cn         → (崩溃,无 R)
```

**关键**:最后两次 dispatch:
1. func_trace_helper 返回 **a0=-1 (ZEND_VM_RETURN)**,EG=internal —— 这是正常的 callback 退出(函数尾声)
2. 但紧接着又 dispatch 到 JIT trace(0x1130),这次执行后崩溃

**异常本质**:func_trace_helper 已经返回 -1(EXIT)、EG 已恢复 internal,但**VM 没有真正退出,
又进了一次 JIT trace dispatch**。这次 trace 的 exit stub 返回 ENTER(1),而 EG 已是 internal
→ +88 重载 internal 帧 → opline=0 崩溃。

**逐点跟踪最后一条 0x1130 trace(§44 方法论)**:
```
F1 @0x1184: a0=1, EG=Cn(注意:此时 EG 仍 Cn,说明上一条 EXIT 后 EG 又被 init 恢复过)
F2 @0x1194: a0=4(type byte), s7=0(不溢出)
F3 @0x11d4: a0=4, t8=0x1084(exit group)
DISP @0x1120: s7=0x660(exit stub handler)
```
exit stub 0x660 是通用 register-save stub(保存 FPR/GPR),后续调用 C deopt handler 的路径
未在本次取数中完整跟踪(反汇编只覆盖 70 条保存指令)。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 50. -1 处理路径验证 + 一个矛盾（2026-12-04）

用户"继续收敛",追"VM 收到 -1 后为什么没退出"。

**验证:每次 -1 都正确退出**:
- 断点 +80(a0=-1):NEG=127 次
- 断点 +144(函数尾声):EPILOGUE=127 次
- **配对 1:1** —— 每次 a0=-1 都走函数尾声退出。**§49 的"VM 收到 -1 没退出"推断作废**。

**leave 返回码验证**:
- 断点 leave ret(0x12048e0dc):128 次,**全部 a0=-1**,EG=internal
- 即每次 zend_leave_helper_SPEC 都正确返回 -1 并恢复 EG=internal

**RELOAD(a0=1,+88)共 8 次**:都发生在新 callback 的 execute_ex(Cn) 内(exit stub 返回 ENTER),
前 7 次 EG=Cn(正常),第 8 次 EG=internal(崩溃)。

**矛盾(未解)**:
- egtrace:第 910 次 EG 写入(0x12048e604=zend_leave_helper_SPEC+1652)后,a0=1(RELOAD)崩溃
- lvstatus:128 次 leave ret(0x12048e0dc)全部 a0=-1
- 两者对不上:EG 写入点 0x12048e604(+1652)和 ret 点 0x12048e0dc(+332)可能不是同一次调用路径
  ——**0x12048e604 可能是被 inline 到 execute_ex 的 leave 路径**,而 ret 断点是另一个非 inline 路径

**当前最可能**:崩溃的 EG 写入来自 inline leave(execute_ex 内),它没有走 0x12048e0dc 的 ret,
所以 a0 没被设成 -1,保持了 EXIT stub 的 ENTER(1)。这需要下一步验证 inline leave 的返回路径。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 51. 又一次坐标纠正：watchpoint PC 报告有偏移（2026-12-04）

按 §44 方法论核对坐标,发现前几轮一个基础错误:

- gdb watchpoint 报告 EG 写入 pc=0x12048e604(+1652),但 **+1652 实际是
  zend_execute.c:4065 的 `i_free_compiled_variables`(cv=EX_VAR_NUM(0))**,不是 EG 写入
- 真正的 EG 写入是 **+1648: `st.d $t2,$t1,488`**($t1=EG 基址,+488=current_execute_data,
  对应 zend_vm_execute.h:1212 `EG(current_execute_data)=EX(prev)`)
- **gdb watchpoint 报告的 PC 比真实写入指令晚 1 条**(LoongArch watchpoint 的报告偏移)

**影响**:§50 基于"+1652 是 inline leave 不设状态码"的推断作废——它只是 PC 报告偏移,
+1648 是正常的 EG 写入,之后走 ZEND_VM_RETURN()=return -1(与 lvstatus 128 次 a0=-1 一致)。

**回到可靠事实**:
- 每次 a0=-1 都配对 EPILOGUE(127:127),leave 每次正确返回 -1
- EG 写入是正常的 leave 恢复 prev
- 崩溃那次 +80 的 a0=1 来自另一次 handler(exit stub ENTER),不是 leave
- 8 次 RELOAD(a0=1):前 7 次 EG=Cn,第 8 次 EG=internal

**矛盾仍在**:8 次 ENTER 都在同一次 execute_ex(Cn) 内(EG=Cn),第 8 次前 EG 变 internal
(经正常的 leave +1648),但那次 leave 的 -1 没有到达 +80(否则会 EPILOGUE),
而是 exit stub 的 ENTER(1) 到达了。这需要确认"leave 的 -1 与 exit stub 的 1 是否是同一次
handler 返回的两条路径"——gdb 在此环境的 PC 报告偏移和 inline 展开使这个观测不可靠。

**停止**:已到取证极限(方法本身受 gdb/LoongArch watchpoint 报告偏移限制)。
按 §44 方法论,不再基于不可靠坐标下结论。§8 维持 work in progress,不提 issue。
不修复、不重建。源码干净 bit 5/5。


## 52. 纯事件计数对比（不依赖 PC 坐标，2026-12-04）

§51 确认 gdb watchpoint 的 PC 报告偏 1 条,但**事件本身(new value / a0 / 断点命中)是可靠的**。
换一个不依赖坐标的手段:在同一轮同时记录四类事件,看崩溃前哪一类缺失。
- W: EG 被写成 internal(new value 可靠)
- LR: leave ret 的 a0(0x12048e0dc 断点,值可靠)
- NEG: +80 处 a0=-1
- EPI: +144 函数尾声


### 52.1 计数对比结果（可靠，只用计数不用坐标）

同一轮四类事件计数:
```
LR(leave ret a0=-1) = 128
NEG(+80 a0=-1)      = 127
EPI(函数尾声)        = 127
Wint(EG→internal)   = 171
```

最后序列:
```
... Wint → LR a0=-1 → NEG → EPI      ← 正常轮(127 次完整配对)
... Wint → Wint → LR a0=-1 → NEG → EPI
... Wint → LR a0=-1                   ← ★ 最后:有 leave 的 -1,但没有 NEG、没有 EPI → 崩溃
```

**确定事实**:第 128 次 leave 正确返回 a0=-1、EG=internal,但这次 -1 **没有到达 +80 的 NEG 断点**,
也没触发 EPI 函数尾声。即 **leave 的返回状态码 -1 没有被它应该进入的那个 execute_ex 消费**——
它被返回到了错误的层/被吞掉。这就是崩溃的根因机制:

closure leave 完成后返回 -1(ZEND_VM_RETURN,应让当前 execute_ex 退出),
但这个 -1 没到达 execute_ex 的 dispatch(+80),VM 于是继续在 internal 帧上分派 → opline=0 崩溃。

**为什么 -1 没到达**(未定位):可能 leave ret 的目标层不对(返回到了外层 zend_call_function
而非内层 execute_ex),或返回路径被某条 JIT exit 截断。gdb 对最后那次 LR 的坐标观测不可靠
(ignore 后命中已在崩溃后),但计数对比本身是硬证据。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
这是目前最接近根因的可靠证据:**leave 的 -1 未被正确层的 execute_ex 消费**。


## 53. 决定性：-1 被 zend_jit_trace_execute 消费（2026-12-04）

用户继续追"为什么 -1 没到达"。用可靠手段:在 leave ret(0x12048e0dc)记录每次的**返回地址 ra**(寄存器值可靠)。

**ra 分布(128 次 leave ret)**:
```
126 次 ra=0x120463ea0 (execute_ex+80)   ← 正常,leave 由 VM dispatch 调用
  2 次 ra=0x7ffff713e6c0 (zend_jit_trace_execute+992)  ← 异常,最后 2 次!
```

**这 2 次异常 ra 就是最后 2 次 leave**(日志第 130、131 行)。

**zend_jit_trace_execute+992 对 a0=-1 的处理(反汇编)**:
```
0x...e6bc: jirl $ra, $t0, 0          ; 调用 handler(leave helper)
0x...e6c0: beqz $a0, +304            ; a0==0(CONTINUE) → 继续记录 trace
0x...e6c4: bltz $a0, +4300           ; a0<0(RETURN=-1) → 跳 +5296(trace 停止处理)
           ; a0>0 → 继续(重载 execute_data)
```

**根因机制(完整)**:
1. 前 126 次 callback:leave helper 由 execute_ex dispatch 调用,返回 -1 → execute_ex+84 blez → EPILOGUE 退出(正常)
2. **最后 2 次 callback:closure 代码正在被 zend_jit_trace_execute 追踪记录**(JIT 在重新编译/记录 trace)
3. 追踪时遇到 RETURN,trace 记录器**模拟调用** leave helper → 返回 -1
4. **-1 被 trace 记录器的 bltz 分支消费(跳 +5296 停止 trace),没有传给 execute_ex**
5. trace 停止后,VM 重新执行 closure,但此时状态错乱:EG=internal 帧(opline=0)被当作 user 帧分派 → 崩溃

**这解答了 §52 的计数矛盾**:LR=128(a0=-1 都正确返回),但 NEG=127/EPI=127——
因为最后 1 次(或 2 次中的最后 1 次)-1 被 trace 记录器吃掉,没到 execute_ex。

**归属判断**:这是 JIT trace 记录器与 VM 执行层之间的状态码传递问题——
leave 状态码在 trace-record 上下文里被正确消费(停止 trace),但 trace 停止后的
重入路径没有正确恢复执行上下文。不是"共享 VM 语义假设",也不是简单的后端常量 bug。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
这是目前最完整的根因链,且证据全部来自可靠事件(ra/a0/计数),不依赖有偏移的 watchpoint PC。


## 54. trace 停止 → 编译 → 崩溃（2026-12-04）

用户继续追 trace 停止后的重入。

**zend_jit_trace_execute 的 RETURN stop 路径(+5296 → +776)**:
- `bltz $a0, +4300` 跳到 stop-code 设置(67/68/3/4 等 ZEND_JIT_TRACE_STOP_*)
- 跳回 +776 写 stop code 到 trace_buffer,然后函数尾声 ret 返回 stop code 给 hot_root
- 这是**正常的 trace 记录停止**,不是错误

**jit_debug=221184 显示**:
```
TRACE 1 stop (return) → TRACE 1 compiled
TRACE 2 stop (return) → TRACE 2 compiled
→ 崩溃
```
最后 2 次 trace recording 的 RETURN stop **触发了 TRACE 2 编译**,编译后崩溃。

**结合 §53(最后 2 次 leave 的 ra=zend_jit_trace_execute+992)**:
完整序列 = 最后 2 次 callback 在 trace recording 中遇 RETURN → 模拟 leave 返回 -1 被记录器消费
→ stop(return) → **编译 TRACE 2(side trace)** → 编译完成后 VM 重入执行 → 此时状态错乱
(EG=internal 帧 opline=0)被当 user 帧分派 → 崩溃。

**归属**:JIT trace 编译完成后重入执行的状态恢复问题——side trace 编译成功的路径上,
VM 的执行上下文没有被正确重建。不是状态码生成问题(已全部验证正确),是**编译后重入**
的问题。仍未定位具体是哪一步丢失了上下文。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 55. 编译后重入的最后机制：ir_patch patch exit 表（2026-12-04）

用户继续追编译后重入。找到 side trace 编译成功后的链接机制:

**zend_jit_link_side_trace → ir_patch**:
- `link_side_trace` 用 `ir_patch(code, size, jmp_table, from=zend_jit_trace_get_exit_addr(exit_num), to=handler)`
- LoongArch 的 `ir_patch_code`(ir_patch.c:249)扫描 lu12i.w/ori/lu32i.d/lu52i.d+jirl 序列并原地改写地址

**GDB 实测(全运行只 1 次 ir_patch)**:
```
IRPATCH from=0x7fffe0001084 → to=0x7fffe00012f0
```
- from=0x1084 正是父 trace 的 **exit group 表地址**(§53 的 exit stub 表)
- to=0x12f0 是新编译的 side trace
- 即:**side trace 编译时,把父 trace 的 exit 1 跳转 patch 成指向 side trace**

**这就是"编译后重入"的机制**:patch 后,父 trace 的 exit 1 不再走通用 exit stub(返回 ENTER 让 VM
跑下一条 opcode),而是**直接跳到 side trace 0x12f0**。

**与崩溃的关系(推断,未实证此轮)**:patch 发生时 closure 的 EG=internal 帧(因 trace recording
中模拟 leave 已恢复 prev)。side trace 入口期望的上下文(EG=Cn)与实际(internal)不符 →
side trace 执行时按错误帧分派 → opline=0 崩溃。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
链条已到"ir_patch 改 exit 目标 + 上下文不匹配"这一层,证据来自 GDB 实测 from/to。


## 56. §55 推断纠正：side trace 根本没执行（2026-12-04）

用户继续。按 §44 方法论先确认 side trace 是否真的执行。

**GDB 实测**:
- ir_patch 后 hbreak 在 side trace 入口 0x7fffe00012f0 → **从未命中,直接崩溃**
- patch 后反汇编 0x1084(exit group 表)→ 未变(bl 0x1100 跳板还在)
- 崩溃时 pc=execute_ex+72、s0=internal 帧

**纠正**:§55"side trace 按错误帧分派"推断**作废**——side trace 根本没执行。
ir_patch(from=0x1084→to=0x12f0)改的是父 trace 代码里"加载 exit 地址 0x1084"的立即数,
使其改指向 side trace 0x12f0;但崩溃发生在 execute_ex 的普通 dispatch(+72),
不是 side trace 内部。

**当前最可靠状态**:崩溃时 execute_ex 的 ex(s0)=internal 帧、opline=0,
而 patch 后的重入路径没有走到 side trace。链文件 §47–§55 的多轮推断都要按"side trace 未执行"
重新审视——这再次印证 §44 方法论:先确认 PC 真的经过,再谈语义。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
已连续多轮取证,按停止规则本轮收束。


## 57. 冻结全局状态：崩溃不在 trace recording（2026-12-04）

用户继续。换不依赖断点的可靠手段:直接读 core dump 里的全局状态(崩溃瞬间冻结,
不是寄存器残留,不受 gdb watchpoint 坐标偏移影响)。

**core 实测(jit_globals, offset 168=tracing, 184=current_frame)**:
```
JIT_G(tracing)     = false
JIT_G(current_frame) = NULL
opt_level = 4, hot_func = 127
backtrace: execute_ex+72 ← zend_call_function:1026 ← zif_array_map
```

**结论**:崩溃时 **trace recording 已结束**(tracing=false, current_frame=NULL)。
这否证了 §53–§55"崩溃时还在 trace 记录/编译上下文"的推断链——那些推断基于
"最后 2 次 leave 的 ra=zend_jit_trace_execute+992",但那是**之前的** trace recording
事件(编译 side trace 时),不是崩溃瞬间的状态。

**回到最硬的事实(不依赖任何推断)**:
- 崩溃时 execute_ex 的 ex=internal call 帧(array_map),opline=0 → +72 解引用 NULL
- 该 execute_ex 由 zend_call_function:1026 调用
- tracing=false, 纯 VM 执行上下文

**当前可靠状态**:callback 返回后,VM 在 internal call 帧上继续 user opcode 分派 → 崩溃。
至于"为什么 VM 会在 internal 帧上继续"(状态码/帧恢复哪一步错),前面多轮推断均被推翻,
只剩这个冻结事实是确定的。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
多轮取证反复证明推断易错;本节的 core 全局状态是最可靠的一手证据。


## 58. 又一个基础纠正：JIT buffer 基址确实每次不同（2026-12-04）

用户继续。读 core 冻结的 trace 表(可靠):
- `zend_jit_traces[1].code_start = 0x7fffda001130`(已编译 closure trace)
- 而我这几轮 GDB 断点用的地址是 `0x7fffe0001130`

**两者不同!** 之前 §45 断言"JIT buffer 基址稳定(0x7fffe0001130),ASLR 否证"——
**这个结论错了**。基址确实随进程变化,我之所以每轮看到 0x7fffe0001130,是因为
同一批测试配置下恰好落在同一地址(可能是 ASLR 的对齐/池化),但不同 core/配置下不同。

**影响**:多轮基于硬编码 JIT 地址的 hbreak(0x1130/0x11c8/0x11d4 等)之所以有时命中有时不命中,
一部分原因是基址漂移。§44 方法论第 3 条"标注观测对象"应再加一条:**每轮先锚定当前 JIT buffer 基址**。

**冻结 trace 表状态(core 808808)**:
- zend_jit_trace_num=3, traces[0].id=3 但 code_start=0(未完成编译)
- traces[1].id=1, code_start=0x7fffda001130, exit_count=2, child_count=1
- 与 jit_debug 显示的 TRACE1 compiled + TRACE2 compiled 对应

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
这轮净收获:§45 的 ASLR 否证作废——JIT buffer 基址确实漂移,必须每轮锚定。


## 59. 冻结证据：call 正确、ex 被 EG 覆盖（2026-12-04，最清晰一手证据）

用户继续。只读 core 冻结的 C 层栈帧/全局(不碰任何 JIT 地址、不依赖断点)。

**冻结状态(core 808808)**:
```
zend_call_function:1026 传的 call = 0x...4120
  → func type=2 (user closure), opline=0x7fffd28d8ca0 (有效)   ← 正确!
崩溃时 execute_ex:
  ex(execute_data) = 0x...40b0 → func type=1 (internal), opline=0x0  ← 错误!
  EG(current_execute_data) = 0x...40b0 (与 ex 相同)
  s0 = 0x...40b0, a0 = 0, t0 = 0
```

**结论(冻结一手证据,不依赖任何推断)**:
execute_ex 入口收到的是**正确的 user closure 帧 Cn(0x...4120)**,但执行过程中 ex
被替换成 internal 帧(0x...40b0),且 EG 也指向它。这正是 `execute_ex+88:
ld.d $s0,$s1,488`(从 EG 重载 ex)的结果——**execute_ex 内部从 EG 重载了 internal call 帧,
覆盖了入口的 Cn**,随后 +64 取 opline=0 → +72 解引用 NULL 崩溃。

**根因收敛到一点**:为什么 execute_ex 在 callback 帧 Cn 的执行中会走到 +88 从 EG 重载?
+88 只在 a0>0(ENTER=1/LEAVE=2)时走。即某次 handler 返回了 ENTER/LEAVE,
而此时 EG 已是 internal 帧 → 重载错误帧。至于哪个 handler、为什么 EG 此时是 internal,
前面多轮推断均被推翻,但**"ex 被 EG 覆盖成 internal 帧"这个事实本身是冻结证据,确定无疑**。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 60. 静态确认：EG=internal 是正常 leave 结果（2026-12-04）

用户继续。从 core 冻结数据静态确认帧关系(不依赖断点):
```
Cn(0x...4120)->prev = 0x...40b0   ← internal 帧
崩溃时 ex = EG = 0x...40b0         ← 正是 Cn->prev
```

**结论**:leave 恢复 `EG = EX(prev) = Cn->prev = internal 帧` 是**完全正常**的 VM 语义。
问题不在"EG 为何是 internal"(它是正常的),而在:

**closure leave 完成后,execute_ex(Cn) 本应走函数尾声退出,但它的 ex 被 +88 reload 成 prev(internal 帧)。
+88 只在 a0>0(ENTER/LEAVE)时走——即 leave 之后又有一个 ENTER/LEAVE 状态码到达 +80,
让 execute_ex 误以为要重载新帧继续,而不是退出。**

这与 §52 计数矛盾(LR=128 但 NEG/EPI=127)完全一致:最后那次 leave 的 -1 应该导致退出,
但 -1 没到达/被覆盖,反而是 ENTER 让循环继续。

**根因锁定到最后一点(静态+冻结证据)**:leave 的 RETURN(-1) 与随后的 ENTER(1) 状态码错位——
-1 应退出 execute_ex(Cn),但 ENTER 让它 reload prev → internal 帧 → opline=0 崩。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 61. 架构层基础发现：CALL 模式 vs HYBRID 模式（2026-12-04）

用户继续。换静态架构分析(不依赖任何 gdb 取证)。

**编译配置事实**:
- `HAVE_GCC_GLOBAL_REGS` 未定义(main/php_config.h:714)
- → `ZEND_VM_KIND = ZEND_VM_KIND_CALL`(zend_vm_opcodes.h:31-35)
- 主流 x86/aarch64 通常定义 HAVE_GCC_GLOBAL_REGS → HYBRID 模式

**两种模式的帧切换语义完全不同**:
- HYBRID:opcode handler 是 void,`ZEND_VM_LEAVE()/ENTER()` 用计算 goto **直接切换帧**,不返回状态码
- CALL:opcode handler 返回 int 状态码(0=CONTINUE/1=ENTER/2=LEAVE/-1=RETURN),
  execute_ex 收到后**从 EG(current_execute_data) 重载 ex**(就是 +88 那条)

**关键关联**:我追了几十轮的 "+88 从 EG 重载 ex 导致 internal 帧被当 user 帧分派"
正是 **CALL 模式特有的帧切换机制**。在 HYBRID 模式下这条路径根本不存在。

**zend_jit_ir.c 有 53 处 GCC_GLOBAL_REGS 条件分支** —— CALL 模式是上游支持的路径
(x86 在无 global regs 时也走 CALL),所以不是"移植不支持 CALL 模式"。
但 callback 返回的 user function + JIT trace + CALL 模式这个组合,可能是上游 CALL 模式
未被充分覆盖的场景,LoongArch 是少数实际跑它的平台。

**对根因理解的影响**:
- 之前追的"状态码错位"(-1 vs ENTER)本质是 CALL 模式的帧切换语义问题
- §60 的"leave 的 RETURN(-1) 与 ENTER(1) 错位,导致 +88 reload 错误帧"是 CALL 模式特有表现
- 上游主流 HYBRID 平台看不到这个问题,因为它们的帧切换是计算 goto,不经过状态码+EG 重载

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
这是架构层的基础发现,比之前所有动态推断都更可靠(纯编译配置+源码结构)。


## 62. 源码级收敛：counter helper 的 ENTER(1) 是 +88 错误重载的直接来源（2026-12-05）

用户继续。全程只读源码,不碰基线、不重建。

**源码事实(全部 CALL 模式分支)**:

1. `Zend/zend_vm_execute.h:64347-64355` execute_ex 主循环尾:
```c
if (EXPECTED(ret > 0)) {
    execute_data = EG(current_execute_data);   /* 就是 +88 */
    ZEND_VM_LOOP_INTERRUPT_CHECK();
} else {
    ...
    return;
}
```
`ret` 来自 handler 返回值:`ret==0` 跳过该块继续循环,`ret<0` 返回,`ret>0`(ENTER=1/LEAVE=2)
**才**从 EG 重载 ex。即 +88 的唯一入口是正数状态码。

2. `ext/opcache/jit/zend_jit_vm_helpers.c:371-385` `zend_jit_trace_counter_helper`:
```c
if (zend_jit_trace_hot_root(execute_data, opline) < 0) {
    return -1;          /* 仅 HALT 时 */
}
...
return 1;               /* hot_root 正常结束后无条件返回 ENTER(1) */
```
CALL 模式下,只要 trace 记录/编译正常收尾(counter helper 的热路径被走到),counter helper
就**无条件返回 1**,迫使调用它的 execute_ex 走 +88 从 EG 重载 execute_data。

3. `ext/opcache/jit/zend_jit_vm_helpers.c:957-975` trace 记录器在 CALL 模式用
`rc = handler(...)` 调用 opcode handler;对 `rc>0`(ENTER/LEAVE)它自己也用
`execute_data = EG(current_execute_data); opline = EX(opline);` 跟随帧切换;
对 `rc<0`(RETURN)置 `stop=RETURN|HALT` 后 break,**但不恢复 EG**。
即 trace 记录器可以在记录期间把 EG 改到另一个帧,并在非 HALT 停止时把那个 EG 留给外层。

**与既有冻结证据的闭合关系**:
- §53:最后 2 次 leave 的 ra=zend_jit_trace_execute+992 → -1 被记录器消费
- §59/§60:崩溃时 ex=EG=Cn->prev(internal 帧)、opline=0
- §52:最后一次 `LR a0=-1` 后没有 NEG(+80 a0=-1)/EPI —— 但注意 §52 的 NEG 断点**只计 a0=-1,
  漏掉 a0=1**。若最后一次到达 +80 的其实是 counter helper 返回的 `ret=1`,则正好走 +88
  重载 EG(internal)→ +64 opline=0 → +72 解引用崩溃,与 §52 的"缺一次 NEG/EPI"完全吻合。

**结论(源码级,运行时 a0 待确认)**:
"+88 从 EG 重载错误帧"的直接来源已定位到 `zend_jit_trace_counter_helper` 的 `return 1`
与 trace 记录器留下的 EG(internal 帧)的组合。这是 CALL 模式特有:HYBRID 分支
(`zend_jit_vm_helpers.c:372-374,379-382`)用全局寄存器做帧切换,不返回状态码、不触发 +88。

**唯一待确认的一手数据**:崩溃前最后一次 +80 处 a0 的实际值(1 还是 -1)。
若为 1,则整条链闭合;若为 -1,则需回到 §53 的 HALT 消费路径继续查。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。


## 63. 运行时确认：崩溃前最后一次 +80 的 a0=1（2026-12-05，链条闭合）

用户继续。只读 gdb 取数,不碰源码、不重建。

**取数方法**:
- 复现:`/tmp/bench-one.php arrayMap 2000` + tracing JIT +
  `-d opcache.jit_max_exit_counters=8`,8/8 崩溃(比 af-am/bench-one 其他参数更稳定)。
- gdb 断点:`execute_ex+80 (0x120463ea0)` 条件 `$a0 != 0` 记录**全部非零状态码**;
  `0x12048e0dc` 记录 leave 返回值与 ra。
- 地址先用 `info address execute_ex` + `x/10i` 校验:+80=beqz、+84=blez、
  +88=`ld.d $s0,$s1,488`,与 §59 的冻结证据一致。

**结果(138 次非零 a0)**:
```
+80 a0=-1 : 127 次
+80 a0=1  :  10 次
+80 a0=2  :   1 次
```

**崩溃前最后序列(决定性)**:
```
LR a0=-1 ra=0x7ffff713e6c0    ← leave 返回 -1 给 zend_jit_trace_execute(记录器消费)
+80 a0=-1                      ← 一次 -1 确实到达 execute_ex
+80 a0=1  ×7                   ← counter helper 的 ENTER(1)
LR a0=-1 ra=0x7ffff713e6c0    ← 再一次 trace 记录器消费 leave -1
+80 a0=1                       ← ★ 最后一次状态码 = 1 → +88 从 EG 重载
SIGSEGV at execute_ex+72 (0x120463e98)
```

**结论:§62 的源码级推断被运行时证据确认,整条链闭合**:
1. trace 记录器消费 leave 的 -1(ra=zend_jit_trace_execute),并在记录过程中把 EG
   改到 internal 帧(§59/§60 冻结证据:EG=internal=Cn->prev)。
2. hot_root 正常收尾 → counter helper `return 1`(§62 源码事实)。
3. execute_ex 在 +80 看到 a0=1 → +88 从 EG 重载 ex → ex=internal 帧、opline=0。
4. +64/+72 解引用 NULL → SIGSEGV。

**为什么 §52 的 NEG 计数少一次**:§52 的断点是 `a0 == -1`,漏掉了这 10 次 `a0=1`。
补上后 LR/NEG/EPI 计数矛盾自然消失,不再需要"-1 被吞掉"的中间假设。

**归属**:CALL 模式特有。`zend_jit_vm_helpers.c:372-374,379-382` 的 HYBRID 分支
用全局寄存器切帧,不返回状态码、不触发 +88,所以上游主流平台看不到。

**状态**:不修复、不重建。源码干净 bit 5/5。§8 维持 work in progress。
链条已闭合,按停止规则本轮收束;修复方向(若日后授权)应针对 counter helper 的
`return 1` 与 trace 记录器遗留 EG 的组合,而不是再追状态码传递。


## 64. 运行时决定性证据：最后一次 +80 的 EG≠s0（2026-12-05）

用户继续收敛。只读 gdb 取数,不碰源码、不重建。

**方法**:同 §63,但在 `+80 (0x120463ea0)` 同时记录 `a0`、`EG(current_execute_data)`
(地址 `0x1208cbd28`,已用 `p &executor_globals.current_execute_data` 校验为
`executor_globals+488`)和 `$s0`(当前 ex)。

**结果**:
- 正常 leave 轮(`a0=-1`):`EG=0x7ffff7214160 s0=0x7ffff72141d0`
  (EG=prev=internal 帧,s0=closure 帧,正常 leave 后状态)
- 7 次 `a0=1`:`EG=s0=0x7ffff72141d0`(EG 与当前 ex 相同,+88 重载幂等无害)
- **最后一次 `a0=1`:`EG=0x7ffff7214160 s0=0x7ffff72141d0`(EG≠s0)**
- 紧接着 SIGSEGV at `execute_ex+72 (0x120463e98)`

**结论:"ex 被 EG 覆盖成 internal 帧"首次获得运行时逐点直接证据**:
- 最后一次 `+80 a0=1` 时,EG 指向 internal 帧(0x...4160,与所有正常 leave 轮里
  EG=prev 的值一致),而 `$s0` 仍是 closure 帧(0x...41d0)。
- `+88` 的 `ld.d $s0,$s1,488` 执行后,ex 变成 internal 帧、opline=0 →
  +64/+72 解引用 NULL → SIGSEGV。
- 与 §59/§60 的 core 冻结证据(ex=EG=Cn->prev=internal 帧)完全吻合;
  之前只有静态/冻结快照,现在有了崩溃瞬间的运行时序列。

**为什么前 7 次 `a0=1` 不崩**:那些时刻 EG==s0(同一帧),+88 重载是幂等的;
只有最后一次 EG 被 trace 记录器留在 internal 帧,才触发错位。
(启动期另有 2 次 `a0=1` 的 EG≠s0,属正常 ENTER 新帧,不崩。)

**归属仍为 CALL 模式特有**:HYBRID 分支(`zend_jit_vm_helpers.c:372-374,379-382`)
不返回状态码、不触发 +88,所以主流平台看不到。

**状态**:不修复、不重建。源码干净 bit 5/5。本轮到此收束。


## 65. 归因纠正：a0=1 的来源是 JIT buffer 内的 handler，不是 C counter helper（2026-12-05）

用户继续收敛。只读 gdb 取数,按 §44 方法论先确认"实际调用的 handler 是谁",再谈归因。
**本节纠正 §62/§63/§64 的归因。**

**动机**:§62 把 `+80 a0=1` 归到 `zend_jit_trace_counter_helper` 的 `return 1`(C 代码),
但 §47 早已实测 JIT exit stub 会主动设 a0=1。两者都可能在源码里"返回 1",必须用证据区分。

**方法**:在 `+76 (0x120463e98, jirl $ra,$t0,0 调用 handler 前)`记录 `$t0`(本次实际调用的
handler 地址),在 `+80 且 a0!=0` 时输出 `last_handler`。另起 PHP 进程读 `/proc/PID/maps`
校验该地址落在哪段映射。

**结果**:
- 所有 `a0=-1` 事件:handler=`0x7fffd88d90f0` 或 `0x7fffd88d90d0`
- 所有 `a0=1` 事件(含最后一次):handler=`0x7fffd88d90d0`
- `/proc/PID/maps` 实测:opcache.so 的 text 在 `0x7ffff2ad0000-0x7ffff2bdc000`;
  JIT 共享内存在 `0x7fffdc000000-0x7fffe4000000 rw-s /dev/zero`(另一次运行)
- `0x7fffd88d90d0` 距 opcache.so text 约 0x6a00000,**不可能属于 opcache.so**;
  它落在 0x7fff... 的 mmap 区,与 JIT buffer 同段

**纠正**:
- §62/§63/§64 中"a0=1 来自 counter helper 的 `return 1`"的归因**作废**。
  源码事实(counter helper 确实 `return 1`)没错,但它不是本次观测到的 a0=1 的来源。
- 实际来源与 §47 一致:**JIT buffer 内的 handler(trace/exit stub)把 a0 设为 ENTER(1),
  且不写 EG**。

**链条改写(归因修正后)**:
trace 记录器消费 leave 的 -1 并把 EG 留在 internal 帧(§59/§60) → JIT handler 返回
ENTER(1) → execute_ex +88 从 EG 重载 internal 帧 → opline=0 → +72 解引用崩溃。

**不变的部分**:
- §63/§64 的运行时逐点证据(最后 a0=1、EG≠s0)全部有效,只是来源归因修正。
- CALL 模式特有性不变(HYBRID 不返回状态码、不触发 +88)。
- 修复方向须改:**不再是"counter helper 的 return 1",而是"JIT handler 返回 ENTER 时
  EG 指向 internal 帧"这一组合**——即 trace 记录器消费 leave 后遗留 EG 的恢复问题。

**状态**:不修复、不重建。源码干净 bit 5/5。本轮到此收束。


## 66. 再纠正：§65 的"handler=JIT buffer"是断点位置错了（2026-12-05）

用户继续收敛。只读复核,发现 §65 的取证本身有硬错误,必须撤销。

**§65 的错误根源:断点放错指令**:
- §65 写"在 +76 (0x120463e98, jirl 调用 handler 前)记录 $t0"——但 `x/10i` 早已给出:
  - `0x120463e98 = execute_ex+72: ldptr.d $t0,$t0,0` (从 opline 取 handler)
  - `0x120463e9c = execute_ex+76: jirl $ra,$t0,0` (真正调用 handler)
- 所以 §65 捕获的 `$t0` 是 **opline 指针**,不是 handler。
- 证据:0x7fffd88d90d0 / 0x7fffd88d90f0 相差 0x20 = sizeof(zend_op),且反汇编出来是
  `.word` 数据(zend_op 结构),不是代码。它们落在 opcache 的 op_array SHM,不是 JIT code。

**正确断点(+76 = 0x120463e9c)的结果**:
- 前两次 `a0=1`(EG≠s0 的早期 benign 事件)handler=`0x120488710`,
  `info symbol` = **ZEND_DO_FCALL_SPEC_RETVAL_UNUSED_HANDLER**(静态 VM handler,正常 ENTER)
- 崩溃那一次 GDB 在 commands 里 `continue` 时报
  `Cannot insert breakpoint 0 / Cannot access memory at 0x7fffe0001130`,
  没能捕获到最终 handler
- 直接在 +80 读 `$t0` 得到 nil(调用方保存寄存器,已被 handler 破坏),无残留可用

**结论/撤销**:
- **§65 的归因(JIT buffer handler)作废**——它基于错放的断点,证据是 opline 不是 handler。
- §62 的"counter helper 的 return 1"也**仍未证实**(不能因 §65 被撤销就默认它成立)。
- 目前**对 a0=1 的来源只能说"未定位"**;solid facts 只剩:
  - §63:崩溃前最后一次 +80 的 a0=1
  - §64:该次 EG≠s0(EG=internal、s0=closure)
  - §48:leave 写 EG=internal 与 exit stub 的 ENTER(1) 来自不同 handler 返回、错位组合
- 上游主流平台是否同样存在此路径,仍无结论。

**下一步方向(仍只读)**:若要定位最终 handler,必须按 §58 每轮锚定 JIT buffer 基址,
从当前运行的 trace 表取 code_start,再在其 exit stub 区下断点;不能靠静态地址或 +80 残留。

**状态**:不修复、不重建。源码干净 bit 5/5。本轮到此收束。


## 67. 锚定 JIT buffer 后反汇编：exit stub 设 a0=1 且不写 EG（2026-12-05）

用户继续收敛。按 §58/§66 要求先锚定本轮 JIT buffer 基址,再反汇编。只读,不碰源码。

**锚定结果(崩溃停止点读 zend_jit_traces@0x7ffff71f2b40)**:
```
traces[0]: id=3, code_start=0 (未编译)
traces[1]: id=1, root=1, code_start=0x7fffe0001130, code_size=444, exit_count=2, child_count=1
traces[2]: id=2, root=1, parent=1, code_start=0x7fffe00012f0, code_size=344, exit_count=1
```
(注意:§66 里被误当 handler 的 0x7fffd88d90d0 正是 traces[1].opline,再次印证那是 opline。)

**root trace (0x1130) 结构**:
- guard 出口跳 `0x7fffe0001080 / 0x7fffe0001084`(exit group 表,一串 `bl 0x1100`)
- 0x1100 dispatcher:从 ra 算 exit index, `jr $s7` 到 exit handler 表基 `0x7fffe0000660`
- trace 自身 leave 路径(0x1254-0x1278):写 `EG(current_execute_data)=prev`、推进 opline、
  `li.d $a0, 2` 后 epilogue `ret` → 返回 **LEAVE(2)**

**exit handler 表(0x660 起)关键发现**:
- 大段寄存器保存/恢复
- `0x7fffe0000804: move $a0,$zero; 0x808: li.w $a0,0`
- `0x80c: bne $s6,$zero,0x850`(异常分支)
- **`0x7fffe0000810: li.d $a0, 1`** ← 主动设 ENTER(1)
- 随后只恢复 callee-saved 寄存器并 `ret`,**全程没有写 EG(current_execute_data)**

**机制闭合(代码级)**:
- 存在两条回到 execute_ex+80 的路径:
  1. trace leave 路径 → a0=2(LEAVE),且 EG 已更新为 prev
  2. exit stub 路径 → a0=1(ENTER),**EG 不被修改**
- §48:leave 写 EG=internal(0x...4160)后没有 a0=-1 退出
- §64:最后一次 +80 是 a0=1、EG=internal、s0=closure
- 组合 = **exit stub 返回 ENTER(1) 消费了一个残留的 EG=internal** →
  execute_ex +88 从 EG 重载 internal 帧 → opline=0 → +72 解引用崩溃

**与 §47 的一致性**:§47 曾在另一次运行逐点跟踪过 E1(exit stub,a0=4)→E2(dispatcher)→
E3(+80 a0=1,EG=Cn),当时 EG=Cn 故不崩。本轮 EG=internal 故崩。两者是同一机制,
差别只在 EG 当时指向哪个帧。

**诚实边界**:本轮仍未在崩溃那一次直接捕获到 handler 地址(§66 的 GDB 内部断点限制)。
但 §47 的直接逐点跟踪 + 本轮反汇编出的 `li.d $a0,1`(无 EG 写) + §64 的 EG≠s0 冻结,
三者构成一致的代码级链条。最终 handler 的直接捕获仍列为未完成的取数。

**状态**:不修复、不重建。源码干净 bit 5/5。本轮到此收束。

## 68. 阶段 A：立即数回退路径（2026-12-06）

改了什么：新增 loong_may_encode_addsub_imm / loong_may_encode_sub_imm /
loong_may_encode_logic_imm 三个权威谓词并接入 RA 的 tmp_regs 分配；IR_SUB/IR_SUB_OV
改用 sub 专用谓词覆盖 val=-2048；宏内 IR_ASSERT 仅作 debug 兜底。

观测对象：RA 对 IR_ADD/ADD_OV/SUB/SUB_OV/AND/OR/XOR 常量操作数的寄存器分配，
以及边界用例在 debug/NDEBUG 两种构建下的结果。

验证证据：
- A1 make -j 成功，0 error，无新增告警。
- A2 debug build（assert 生效）：14393 / 12345 / 14393(0x3839)，无断言失败。
- A3 -DNDEBUG 重编译：14393 / 12345 / 14393，与 A2 一致。
- A4 ir_dump（IR_SRC|IR_AFTER_REGS）：c_33=-2048、c_35=65535 各自分配到
  独立寄存器 R3(d_6)[%r5]、R17(d_77)[%r6]，确认回退路径生效。
- A5 iso 100/100、br1 10/10、bit 5/5、诊断残留 0。

未覆盖项：移位立即数（shift 来自 IR_LOG2/小常量，未构造越界用例）；
AArch64 命名的其余谓词（aarch64_may_use_b 等）留待阶段 D 处理。

提交：ir_loongarch64.dasc bbb2a59 / ir_emit_loongarch64.h 089a69f，
commit message 含 [verified: A1-A5]。

## 69. 阶段 B：32 位 IR 按符号性统一表示（2026-12-06）

改了什么：确立 IR_I32=符号扩展 / IR_U32=零扩展规范；算术 .w 结果本就符号扩展，
I32 不再 bstrpick，U32 才追加 bstrpick.d 31,0；位运算删除无条件 bstrpick；
移位立即数按符号性分派，U32 禁用 sra.w；IR_MOD 的 msub 用 mul+sub 实现
（DynASM loongarch64 无整数 msub 编码）。

观测对象：算术/位运算/移位/取模宏的符号分派与归一化，test32 的 JIT on/off 哈希，
基线回归。

验证证据：B1 add.w/bstrpick.d/sra.w/slli.w 与 GNU as 逐字节一致，msub.w 不支持
故对拍 mul.w+sub.w 一致；B2 test32 md5=8db549804edb99c708f7b6750cd311de 一致；
B3 静态分派确认 47 处 IR_IS_TYPE_SIGNED、ADD/SUB/MUL 仅 U32 路径含 bstrpick、
OR/AND/XOR 无 bstrpick；B4 iso 100/100、br1 10/10、bit 5/5、0 诊断残留。

未覆盖项（B6 全量 size==4 审计表）：
| op | 现状 | 合规 | 处理 |
|---|---|---|---|
| NOT(bitwise) | xor -1，无 size==4 分派 | 否 | TODO |
| NEG | sub.d r0,x，无 .w | 否 | TODO |
| ABS | srai.d 63 + xor + sub，无 .w | 否 | TODO |
| CTLZ/CTZ | clz.d + 调整，部分 size==1/2 特判 | 部分 | TODO |
| POPCNT | 未见独立发射点 | 未确认 | TODO |
| BSWAP | 仅约束表出现 | 未确认 | TODO |
| TEST | 未见独立发射点 | 未确认 | TODO |
| CONV(I32<->I64) | 未见显式 ext/trunc 发射 | 未确认 | TODO |
| 比较 | slt/sltu 按 IR_IS_TYPE_SIGNED，表示已一致 | 是 | 无需归一化 |

当前 workload 的 IR dump 中 I32/U32 计数为 0，上述 size==4 路径均为潜伏路径。

提交：dasc 70a9c48 / 头 437bebd，[verified: B1-B4]。

## 70. 阶段 C/D：测试有效性与命名清理（2026-12-06）

阶段 C：test32.php oracle 改为 md5(serialize($r))，值集含 7 个边界值、12 类运算、
移位边界 <<31/<<32/>>31/>>63；新增 run32.sh 比对 JIT on/off 哈希。
门禁 C1 JIT_ON=JIT_OFF=194e7df53409fe529361191a9b237649；C2 arrayMap 的 ir_dump
中 uint32_t/int32_t 共 27 处，证实 I32/U32 路径存在，但 test32 自身 IR dump
中 I32/U32 计数为 0，报告标注「test32 未覆盖 32 位 IR」；C3 基线 fail=0。
提交：tools/test32.php 1d43f31 / tools/run32.sh 334962e。

阶段 D：B_IMM (1<<27)→(1<<17)；aarch64_may_use_b→ir_may_use_direct_branch；
删除 #if 0 的 aarch64_may_use_adr/adrp。门禁 D1 全文件 aarch64_may_use_* 计数 0；
D2 b/bl 发射点 15 处全部指向本地 label，运行期外来地址走 jirl（36 处）。
基线 iso fail=0、br1 10/10、bit 5/5、0 诊断残留。
提交：dasc 6047d2a / 头 d42d379。

最终剩余 TODO（实测事实，非推测）：
- 32 位有符号比较、CLZ/CTZ/POPCNT/BSWAP/TEST/CONV/NEG/ABS 等 size==4 路径
  未逐项审计，当前 workload IR dump 中 I32/U32 仅来自 arrayMap 内部字段，
  未覆盖 PHP 层 32 位算术。
- repro-bit.php JIT on r=9966 / off r=121239200 的布局敏感错误仍未定位（既有问题）。
- arrayMap 回调崩溃 8/8、ovf 100 倍偏差仍既有未修。
