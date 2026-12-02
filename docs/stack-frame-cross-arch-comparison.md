# 第 4 项（栈帧模型）跨架构对比：x86/x64 vs aarch64 vs (riscv64) vs LoongArch64

**日期**：2026-12-03
**目的**：解释为什么 LoongArch64 JIT 的 guard→exit-stub 会栈越界，
通过对比 PHP 8.4 自带的 x64 / aarch64 后端、RISC-V ABI 约定，定位结构性差异。

> 说明：PHP 8.4 上游 **只有 x86/x64 与 aarch64 两个 IR JIT 后端**，
> 没有 RISC-V 或 LoongArch 后端。RISC-V 只有 `Zend/asm/*_riscv64_*` 的
> 协程上下文切换汇编（非 JIT）。因此 riscv64 一栏是 **ABI/约定参考**，
> 不是可对照的 PHP 后端实现。

## 1. 核心参数对照表

| 项 | x64 (SysV) | aarch64 | riscv64 (ABI 参考) | LoongArch64 (本移植) |
|---|---|---|---|---|
| SP 寄存器 | rsp | x31(sp) | x2(sp) | r3 |
| FP 寄存器 | rbp | x29 | x8(s0) | r2 |
| ZREG_FP (execute_data) | r14/rbx | x27 | (无 PHP 实现) | **r23** |
| ZREG_IP | r15/r12 | x28 | — | r24 |
| callee-saved GPR | rbx,rbp,r12-15 (6) | x19-x28 (10) | x8-9,x18-27 (12) | r22-r31 (10) |
| callee-saved FPR | — | — (PRESERVED 只含 GPR) | fs0-11 | **f24-f31 (未列入 PRESERVED)** |
| `fixed_stack_frame_size` | 9×8=72 | **16×8=128** | — | **32×8=256** |
| 帧注释 | 6 saved + 3 spill | 10 saved + 6 spill | — | "save r22-r31 + spills" |
| call 全寄存器保存区 | push 若需要 | 512 (16 GPR 对 + 16 FPR 对) | — | 512 (同 aarch64) |
| guard→exit 的栈假设 | 固定帧 72 | 固定帧 128 | — | 固定帧 256，但 **trace 实际需 336** |

## 2. 关键差异 1：`fixed_stack_frame_size` 与实际需求不符

- aarch64：10 个 callee-saved GPR + 6 spill = 16×8 = 128，**恰好覆盖**其寄存器保存需求。
- LoongArch：注释写 "save r22-r31 + spills" = 10 GPR + spills，按同样算法应约 16×8=128，
  但实际设成 **32×8=256（2 倍）**。
- 然而插桩实测（`JIT_LOG_FRAME`）：`sc` trace 需要 **336 字节**，仍超过 256。
  说明 256 既不是按 GPR 数算出来的，也不够用——是个拍脑袋值。

更严重的是 `ir_loongarch64.dasc:6602` 把越界检查放松成：
```c
if (0 && ctx->stack_frame_size > ctx->fixed_stack_frame_size) /* LoongArch: relaxed */
```
aarch64 原版是 `if (ctx->stack_frame_size > ...)` 直接 abort。
即 **LoongArch 把"帧超限就报错"的保护关掉了**，强行把所有 trace 钳到 256。

## 3. 关键差异 2：FPR 保存策略不一致（最可疑）

这是三后端间最本质的差异：

- **aarch64**：`IR_REGSET_PRESERVED = x19..x28`（**只有 GPR**）。
  prologue/epilogue **完全不保存浮点 callee-saved 寄存器**。
  原因：AArch64 的 IR 分配器把浮点值都放在 caller-saved 寄存器或 spill 槽，
  不依赖 FPR 的 callee-saved 语义。
- **x64**：`IR_REGSET_PRESERVED`  likewise 只有 GPR（rbx/rbp/r12-15）。
- **LoongArch 移植**：prologue/epilogue 里出现了大量 `fst.d $fs0..$fs7`（f24-f31）
  的保存/恢复（dump 中 176 字节 exit stub 恢复 42 个寄存器 = 10 GPR + 32 FPR）。
  但 `zend_jit_ir.c` 的 `IR_REGSET_PRESERVED` **只列了 r22-r31（GPR），没列 f24-f31**。

这造成一个矛盾：
- 分配器认为 FPR 不需要保留（不在 PRESERVED 集合），但 prologue/epilogue 却保存/恢复它们，
  并且把它们计入 336 字节帧需求。
- 于是帧需求（336，含 32 个 FPR×8=256 + GPR + spill）远超固定帧 256，
  而固定帧又是按"只保存 10 GPR"的思路给的。

对比 RISC-V ABI：callee-saved 是 **12 GPR (x8-9,x18-27) + 12 FPR (fs0-11)**，
上下文切换汇编 PHP 明确保存全部 24 个寄存器到 0xc0 偏移处的栈块。
也就是说，**RISC-V 这类 RISC 架构确实同时保存 GPR 和 FPR**——
LoongArch 移植里保存 FPR 的思路本身没错（LP64D ABI 的 f24-f31 确实是 callee-saved），
但**忘了把它们加入 `IR_REGSET_PRESERVED` 并据此正确计算 `fixed_stack_frame_size`**。

## 4. 关键差异 3：call 全寄存器保存区的栈平衡

三后端在 `ir_emit_call` 里调用无法用固定寄存器传参的 helper 时，
都会把全部寄存器压栈（aarch64/LoongArch 都是 512 字节 = 32 GPR + 32 FPR），
调用后恢复：

- aarch64：`stp xN,xM,[sp,#-16]!` × 16 → `add sp,sp,#(32*8+32*8)`，平衡。
- LoongArch：`addi.d r3,r3,-16` × 32（逐对压 GPR/FPR）→ `add.d sp,sp,512`，平衡。

这一点 LoongArch 与 aarch64 一致，**不是第四项的直接原因**；
但它解释了崩溃 trace 开头的 512 字节保存区从何而来。

## 5. 综合判断（为什么第 4 项修不掉）

guard→exit-stub 栈越界是上述差异叠加的结果：

1. LoongArch 保存了 32 个 FPR（模仿 RISC-V/LP64D ABI 的 callee-saved），
   使 trace 帧需求膨胀到 336 字节；
2. 但 `fixed_stack_frame_size` 仍按"10 GPR"给 256，且越界检查被 `if(0&&...)` 关掉；
3. prologue 强行按 256 分配，exit stub 按固定偏移（如 `sp+256` / `sp+264`）恢复寄存器；
4. 当 guard 在 call 保存区已释放（sp 回到帧基）后失败并跳到 exit stub 时，
   `sp+256` 已越过实际分配的小帧 → SIGSEGV。

**修复方向**（按跨架构对照）：
- 方案 A（对齐 aarch64）：LoongArch 后端**不保存 FPR**，
  从 prologue/epilogue 中移除 `fst.d/fld.d fs*`，把 `fixed_stack_frame_size` 改回 16×8=128，
  并把 f24-f31 明确设为 caller-saved（IR 层只用 spill 槽）。
  这是最小改动，与 aarch64/x64 的成功实现一致。
- 方案 B（对齐 RISC-V）：保留 FPR 保存，但把 f24-f31 加入 `IR_REGSET_PRESERVED`，
  并据实把 `fixed_stack_frame_size` 提到 ≥336（如 48×8=384），恢复越界检查。
  注意：本轮实测单纯把 256→384 **未改变崩溃签名**，说明还有其它硬编码偏移（exit stub 的
  `sp+256/264`）需要一并改，工作量更大。

## 7. 方案 A 实施中发现的第 5 个真实 bug：IR_REGSET_PRESERVED 符号扩展

实施 Option A 时插桩 `used_preserved_regs`，发现：
```
修复前: preserved=0xffffffffffc00000  (bit 22..63 全 1 —— 所有 FPR 被当成 preserved!)
修复后: preserved=0xffc00000          (仅 bit 22..31 = r22-r31 GPR)
frame:  修复前 336  →  修复后 80
```

根因：`zend_jit_ir.c` 的 LoongArch `IR_REGSET_PRESERVED` 用 `(1<<31)`——
**`1<<31` 是有符号 int 且符号位为 1**，OR 出的表达式为负，
赋给 64 位 `used_preserved_regs` 时符号扩展成 `0xffffffffffc00000`，
把 bit 32-63（所有 FPR）也标成 preserved，导致 prologue/epilogue 保存 32 个 FPR，
帧需求从应有的 80 膨胀到 336。

对比：aarch64 掩码最高位 `1<<28`、x64 `1<<15`，都不会符号扩展。
**LoongArch 是唯一触及 bit 31 的后端**，这是它独有的 bug。

修复：把掩码改成 `1ULL<<22 ... 1ULL<<31`（无符号）。
已应用并验证：preserved 正确、frame 从 336 降到 80。

## 8. 方案 A 的最终结果（部分成功）

- 符号扩展修复（真 bug，已确认）：frame 336→80，FPR 不再被错误保存。
- 但崩溃仍存在，签名变化：pc 从 0x8a0 → 0x5a0，exit stub 从 176 字节缩到 48 字节
  （FPR 移除生效），但 stub 仍用 `sp+256/264`、`sp+272` 这些基于 **256 字节固定帧**的偏移，
  与实际 80 字节帧不符 → 仍越界。
- 尝试把 `fixed_stack_frame_size` 从 32×8 改到 16×8（对齐 aarch64）无效，已回退：
  说明 exit stub 的偏移来自另一处独立的 stub 编译，不受此常量控制。

**结论**：方案 A 修掉了一个真实 bug（符号扩展），但第四项的完整修复仍需
系统性统一 deopt exit stub 的帧布局常量——它硬编码了 256 字节帧偏移，
与 trace 实际帧（80）脱节。这是比预期更深的一处结构性问题。

**结论**：方案 A 与已工作的 aarch64/x64 完全一致，是更稳妥的路径；
方案 B 更贴近 LP64D ABI（和 RISC-V 一样保存 FPR），但需要系统性改所有帧偏移常量。

## 6. 附：三后端 guard→exit 栈约定小结

| 后端 | guard 失败时 | exit stub 假设 |
|---|---|---|
| x64 | `jmp` 到固定 exit group（每个 4 字节 push+jmp） | 固定帧 72，从 rbp 相对取 snapshot |
| aarch64 | `b` 到 exit group，`adr` 取表基址 | 固定帧 128，从 x29 相对取 snapshot |
| LoongArch | `jr` 到 exit stub（当前跳到 0x8a0 的纯 epilogue） | **固定帧 256（实际需 336），从 sp 相对 → 越界** |

aarch64 用 frame pointer（x29）做相对寻址，对帧大小变化不敏感；
LoongArch 的 exit stub 直接用 `sp+offset`，一旦帧大小算错就越界——
这是它比 aarch64 更脆弱的根本原因，也是 RISC-V 类后端需要特别注意的点。
