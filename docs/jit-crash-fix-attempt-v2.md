# LoongArch64 JIT 崩溃：系统性修复尝试（第 2 轮）

**日期**：2026-12-03
**背景**：按 `jit-crash-root-cause.md` 第 4 节顺序系统性修复：
① 调用约定 → ② `&addr` 绝对跳转 → ③ switch 跳转表 → 每步回归。

## 1. 执行结果（全部失败）

| 步骤 | 改动 | 结果 |
|---|---|---|
| ① | `int_param_regs`=R4-R11、`int_ret_reg`=R4、scratch=R4-R19/F0-F23、callee-saved=R22-R31/F24-F31（三个 calling convention 结构体全改） | sc/arith/cmp/switch 全部 0/8 |
| ①+② | 再加 43 处 `&addr`→`ir_emit_load_imm_int` | 仍全部 0/8 |
| ①(窄) | 仅 `int_param_regs`=R4-R11 + ② | 仍全部 0/8 |
| ③ | 未及实施——前两步已无法回归 | — |

## 2. 关键新发现：源码与二进制状态已分叉

尝试用 `make clean` 从保存的快照重建时暴露出一个重要事实：

- `ir_loongarch64.dasc.working`（18:56 快照）**根本无法通过 DynASM 编译**：
  ```
  dasc:2582: error: out of range immediate1 `0xffff'
  dasc:5854: error: out of range immediate1 `0xfffffffffffffff8'
  ```
- 22:08 版本（即本会话开始时源码树中的版本）可以编译，但**重建后的二进制**
  对全部 workload 100% 崩溃；而会话开始时那个 22:05 构建的二进制
  `sc`/`arith`/`fpmath`/`bitops` 是 8/8 通过的。
- 该 22:05 二进制已被本轮重建覆盖，`ext/opcache/.libs/` 与 `modules/` 下的副本
  也被 `make clean` 清除，**无法恢复**。

结论：之前根因报告所依据的“可工作二进制”与当前源码树并不对应。
基于该二进制行为得出的结论（尤其是“修完这几处就能工作”）需要重新验证；
本轮所有修复都未能复现原有部分可用性。

## 3. 对根因结论的修正

- `ir_emit_load_imm_int` 的地址加载**本身是正确的**：
  用 `JIT_DUMP_CODE` 把生成代码 dump 成二进制后用 objdump 反汇编，
  `jr $s7` 前的 `lu12i.w $s7, 0xda000 / ori 0x2e0 / lu32i.d 0x7fff`
  精确等于期望的 `0x7fffda0002e0`（JIT 出口 stub 地址）。
- 崩溃 PC 呈现为**小偏移**（0x218、0x728、负值 -1000/-1400），
  说明截断发生在更下游（出口 stub 内部或 VM 的退出处理），
  而不是根因报告推测的 43 处 `addi.d &addr`。
- 因此第 2 轮把 43 处改为 `load_imm_int` 是**无害但无效**的；
  调用约定修正在原理上正确（execute_data 确实保住了），
  但单独修它同样不足以让 trace 跑通。

## 4. 当前状态

- 源码树已恢复到**可编译状态**（22:08 版本 + prologue 偏移修复），
  `make install` 成功，`opcache.jit=off` 下 PHP 正常。
- JIT on 仍 100% 崩溃，且已无法回到会话开始时的部分可用状态。
- 未把这些半成品改动提交到 `php84-jit-loongarch64` 源码仓库，避免污染已有产物。

## 5. 建议的后续路线

这个移植不是“几处补丁就能修好”的状态，需要按工程化方式重做：

1. 先固定一个**单一可比对的源码版本**（建议以当前可编译的 22:08 版本为基线），
   把 config.m4/configure/zend_jit*.c/dasc/dynasm 的全部改动合成一套完整 patch，
   确保 `make clean && make` 可重复构建。
2. 用 `JIT_DUMP_CODE` + objdump 建立回归：逐个 guard/switch/call 检查生成代码的
   跳转目标是否为完整 64 位地址。
3. 对照 aarch64 原版逐条核对 `ir_emit_*` 的**操作数顺序**（特别是 `alsl.d` 与
   出口编号计算），而不是只修寄存器号。
4. 每修一类 emit 就用 `cmp`/`switch` workload 做 8 次稳定性回归，达标后再进入下一类。

在此之前，不建议把该 JIT 用于任何性能结论或生产场景。
