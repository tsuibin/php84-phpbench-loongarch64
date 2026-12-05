# ZEND_JIT_TARGET_LOONGARCH 目标宏审计

日期：2026-12-06
基线：`aa7303d` → 本次改动（`zend_jit.h` / `zend_jit_internal.h`）

## 背景

原补丁把 `__loongarch_lp64` 并入 `ZEND_JIT_TARGET_ARM64` 分支，使
`zend_jit_internal.h` 中所有 `#if ZEND_JIT_TARGET_ARM64` 分支在 LoongArch 上一比一生效。
这些分支按 AArch64 ABI 编写，会污染后续所有手册基准，因此改为独立目标宏。

## 改动

- `ext/opcache/jit/zend_jit.h`：新增 `ZEND_JIT_TARGET_LOONGARCH`，
  三个架构分支均显式定义 X86/ARM64/LOONGARCH 三个宏为 0 或 1。
  x86: 1/0/0；aarch64: 0/1/0；loongarch64: 0/0/1。
- `ext/opcache/jit/zend_jit_internal.h:732`：`JIT_CACHE_FLUSH` 条件改为
  `ZEND_JIT_TARGET_ARM64 || ZEND_JIT_TARGET_LOONGARCH`，错误信息同步更新。
  实测 LoongArch GCC 的 `__builtin___clear_cache` 生成 `ibar 0x0`（指令屏障），非 no-op，
  因此该分支对 LoongArch 适用。

## 每个 ARM64 分支的适用性判定表

### `ZEND_JIT_TARGET_ARM64`（全树唯一一处使用）

| 位置 | 内容 | 判定 | 处理 |
|---|---|---|---|
| `zend_jit_internal.h:732` | `JIT_CACHE_FLUSH` 用 `__builtin___clear_cache` | **适用** | 改为 `ARM64 \|\| LOONGARCH` |

### `IR_TARGET_AARCH64`（IR 层，与 `ZEND_JIT_TARGET_ARM64` 不同源，构建时用 `-DIR_TARGET_LOONGARCH64`）

| 位置 | 内容 | 判定 | 处理 |
|---|---|---|---|
| `zend_jit.c:3640` | buffer >128M 警告（AArch64 veneer 范围限制） | 不适用 | 保持 ARM64-only |
| `zend_jit.c:3715/3723` | stub handlers 双槽布局 | **TODO** | 未审计 LoongArch 是否需要双槽 |
| `zend_jit_ir.c:50` | SP/FP/ZREG 寄存器编号 | 不适用 | LoongArch 已有独立分支 |
| `zend_jit_ir.c:373` | FreeBSD TLS descriptor | 不适用 | 仅 AArch64 FreeBSD |
| `zend_jit_ir.c:2751` | veneer get/set | **TODO** | 未审计 LoongArch veneer 机制 |
| `zend_jit_ir.c:2763` | frame pointer / 固定栈帧 | 不适用 | LoongArch 分支紧随其后 |
| `zend_jit_ir.c:2949` | veneer commit/discard | **TODO** | 未审计 |
| `zend_jit_ir.c:3251/3596` | HYBRID VM sp 调整 | 不适用 | LoongArch 为 CALL 模式，不走 HYBRID |
| `zend_jit_ir.c:3422` | ZTS TCB offset | **TODO** | 未审计 LoongArch TLS |
| `zend_jit_ir.c:16605` | trace deoptimization exits / get_exit_addr | **TODO** | 未审计 LoongArch exit 地址机制 |
| `zend_jit_ir.c:16638` | GDB sp_offset（仅调试输出） | 不适用 | 调试用 |

### `GCC_GLOBAL_REGS`

当前构建 `HAVE_GCC_GLOBAL_REGS` 未定义（`ZEND_VM_KIND=CALL`），所有
`GCC_GLOBAL_REGS` 分支走非全局寄存器路径，不受本次目标宏改动影响。
`zend_jit_ir.c` 中这些分支（约 60 处）**尚未按 LoongArch 手册逐条审计**。

## 明确 TODO

- `zend_jit_ir.c` 中 `IR_TARGET_AARCH64` 专属分支（上表 TODO 项）全部未审计，
  不得默认假定其行为对 LoongArch 适用。
- `zend_jit_ir.c` 中 `GCC_GLOBAL_REGS` 相关分支（约 60 处）全部未审计。
- 本轮未改变这些分支的运行时行为，仅修正目标宏与 I-cache flush 归属。

## 验收

- 增量编译通过（未 `make clean`），无新增 `-Wundef` / `-Wimplicit` 告警。
- 10 个 iso workload 各 10/10、br1 10/10、bit 5/5，无回退。

## DynASM veneer / thunk 残留函数处置（2026-12-06）

### 选择：方案 A —— 删除

`ir_loongarch64.dasc` 末尾四个 AArch64 专用函数 `ir_add_veneer` / `ir_needs_thunk` /
`ir_emit_thunk` / `ir_fix_thunk` 已删除（用户列出三个，第四个 `ir_fix_thunk` 同为 AArch64
MOVZ/MOVK/BR 实现，一并删除）。`ir_emit.c` 的 LoongArch 分支从未定义 `DASM_ADD_VENEER`，
这四个函数无调用者，是死代码。`ir_emit.c.patch` 已加注「龙架构不使用 DynASM veneer」。

### dasm 超距行为实测（非推测）

构造 `.dasc`：`b >1` 后跟 N 条 `addi.d`（每条 4 字节），标签在末尾；用
`minilua dynasm.lua` 生成头，再用 C 程序调用 `dasm_link` / `dasm_encode`，
`objdump -D -b binary -m loongarch64` 反汇编首条指令：

| 间隔 | DASM_CHECKS | link rc | 首条指令 | 目标 |
|---|---|---|---|---|
| 160 KB | 开/关 | 0 | `52710400 b` | 160004（正确） |
| 2.4 MB | 开/关 | 0 | `509f0409 b` | 2400004（正确） |
| 8.8 MB | 开 | 0 | `52470421 b` | 8800004（正确） |

结论：LoongArch `b/bl` 不是 simm16<<2（±128KB）。`dasm_loongarch64.h` 的
`e = 16 + ((ins>>12)&15)` 对 B/BL 得到 26 位范围（±128MB），
`dasm_link` 在 DASM_CHECKS 下做范围断言，实测 8.8MB 内无静默截断、无报错。
140MB 测试因测试程序自身内存问题 core dump，未作为结论依据；
但 JIT buffer 上限 128MB，实际 trace 不可能超过该范围。

### 验收

删除后增量编译通过、无 unused-function 告警；10 workload 10/10、br1 10/10、bit 5/5。

## 32 位 IR 运算规范（2026-12-06）

### 基线（task 1，未改代码时）
`~/php84/test32.php` 覆盖 0x7fffffff / 0x80000000 / 0xffffffff / 0x100000000 / -1
五值与 + - * & | ^ << >> 有符号/无符号比较共 275 项；JIT on/off 输出一致
（`sum=1.6602069740158E+20 n=275`）。IR dump（opcache.jit_debug=1<<24）中
`I32` 出现 0 次——PHP 层 zend_long 是 64 位，这些运算实际走 IR_I64。
静态调用点表（改前）：`add.d`×5、`sub.d`×5、`mul.d`×2、`or/and/xor`×2，
`ASM_REG_REG_REG_OP` 的 if/else 两分支完全相同，32 位类型会发 64 位助记符。

### 选定规范：A（对齐 AArch64，零扩展）
- 32 位 IR 运算使用 `.w`，结果用 `bstrpick.d rd, rd, 31, 0` 显式零扩展到 GRLEN
  （等价 AArch64 w 运算的零扩展语义）。
- 32 位 load 用 `ld.wu`（无符号）/ `ld.w`（有符号），与算术零扩展规范一致。
- 32 位比较必须在零扩展后的值上进行；这一点尚未逐 op 改造（见 TODO）。
- 理由：上游 IR 的 32 位语义建立在 AArch64 w 寄存器零扩展之上；LoongArch `.w`
  是符号扩展，若直接使用会与 load/比较双向不一致。选 A 可只改算术发射点，
  不触动已验证的 load 路径，风险最低。

### 实现
将 `ASM_REG_REG_REG_OP` 按语义拆为 ASM_ADD_REG / ASM_SUB_REG / ASM_MUL_REG /
ASM_OR_REG / ASM_AND_REG / ASM_XOR_REG；每个宏按 `ir_type_size[type]` 分派：
8 字节发 `.d`，4 字节发 `.w` + `bstrpick.d` 零扩展。全部 18 处调用点按语义替换。
`ASM_REG_REG_REG_OP` 已从 dasc 与生成头中消失（grep=0）。

### 验收
- test32.php JIT on == off（275 项逐项一致，含 0x80000000 参与的无符号比较）
- 生成头含 add.w/sub.w/mul.w/bstrpick.d 与新宏，dasm_put 数 548（无断崖）
- 增量编译通过；10 workload 10/10、br1 10/10、bit 5/5

### 未覆盖 IR op（TODO，不许默认沿用）
- 32 位有符号比较：LoongArch `slt` 按 64 位有符号比较，零扩展后的 I32 会被当作正数；
  需先对低 32 位做符号扩展或改用专用 32 位比较序列。
- IR_SHR / IR_SAR / IR_SHL 的 32 位路径（dasc 中部分用 bstrpick/bstrins，未逐项审计）。
- IR_MIN/IR_MAX/IR_NEG/IR_ABS 的 32 位变体。
- 上述 IR op 在现有 workload 的 IR dump 中均未出现（I32 计数 0），属潜伏路径。
