# Zend OPcache JIT LoongArch64 移植 — 阶段总结

> 截至 2026-12-05，已同步到 `jit-crash-convergence.md` §38.1。
> 本文件是阶段快照，结论以专题报告为准；§34 的收尾结论已被 §35–§38.1 部分修正。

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
`opcache.jit_max_exit_counters=1/2` 不崩（closure 内联进 `$main` 循环 trace），`≥4` 崩
（closure 走独立 trace），差异在执行形态而非类型守卫。

**已排除**：
- 闭包对象生命周期/引用计数（gdb watch 显示正常）
- op_array 被释放（opline=0 是 internal 帧初始状态，非内存破坏）
- 类型守卫误判（§26：`type < 4` 对 `IS_LONG=4` 正确放行，8 次 exit 是正常预热）
- `-1` 状态码异常（§30.2/§33.3：leave 返回 `a0=-1` 正常；崩溃现场的 `a0=ex` 是 `+68` 残留）
- "handler 用 internal 帧调用"（§36.1：条件断点在 SIGSEGV 后求值，读的是崩溃残留）
- `zend_jit_leave_func` 的 top-frame guard/halt stub（§32.1：现场未经过该函数）
- **callback 执行层未退出**（§35：每次 callback 都是独立 `execute_ex(Cn)`，
  经函数尾声正常返回 `zend_call_function:1026`）

**已确认事实（§35 / §37.1 / §38.1）**：
- 128 次 entry / 127 次 ret，唯一缺 ret 的是最后（崩溃）那次
- 7 次 `a0=1(ENTER) EG=Cn` **不是 7 次新 callback**：之间无任何 EG 写入，属同一次
  `execute_ex(Cn)` 内的连续 handler 返回 ENTER 接续
- 最后一次 `execute_ex(Cn)` 的第一个 opcode handler 就是 JIT 代码
  （`0x7fffe0001130`），内部 `li.d a0,1; st.d a0,(jit_trace_num)` 设 trace 号；
  并**内联了 closure leave**（取 prev 写 `EG`、refcount 操作），经 `jirl` 辅助函数返回
- 第 7 次接续后内联 leave 已写 `EG=internal`，但 `+80` 收到的 `a0` 仍是 `1`（ENTER），
  未更新为帧结束状态 → `+88` 从 EG 重载 internal 帧 → `+64` 取 `opline=0` → `+72` 崩溃

**定性（§38.1）**：JIT trace 作为 opcode handler 返回时，内联 leave 后未把状态码从
`ENTER(1)` 更新为"帧已完成（RETURN/LEAVE）"。与 §16 的 `return_int` 状态码丢失属同一家族，
但**不同生成点**。这不是"ENTER + internal EG 就退出"的症状判断问题。

## 4. 修复方向（未应用）

- **2A（已作废，§35）**："callback 执行层的显式结束边界"不成立——每次 callback 都已
  正确经函数尾声退出，不存在"本层没退出"这一缺陷。原计划的"完成标记"方向不适用。
- **2A'（当前方向，§38.1）**：修 JIT trace **内联 leave 后的退出状态码**，必须从残留的
  `ENTER(1)` 改成反映"该帧已结束"的 `RETURN / LEAVE`。落点在 trace 生成期那条
  `ir_RETURN`（或等价的返回状态写入点），不是通用 `execute_ex` 的 `ret==2/==1` 分支。
- **2B（候选已挂起）**：helper 返回路径未写 `$a0` —— 崩溃路径未支持，但**不等于完全排除
  所有 ABI 问题**。
- **不做**：通用 `execute_ex` 加 internal 判断、改 `zend_jit_leave_func`、
  `zend_call_function` 后无条件返回、按症状吞 ENTER、合并 ovf 线、新增公共结构。

## 5. 下一步计划（IR 层对照，取代 GDB 现场）

GDB 已能描述"第 N 次返回了什么"，但无法回答"为什么生成的是 1"。改在 codegen 层取证：

1. **导出崩溃 trace 的 IR**：定位内联 leave 之后那条 `ir_RETURN`，记录常量是 `1`、
   `-1`，还是某个寄存器值。
2. **定位发射点**：在 `zend_jit_ir.c` 找 ZEND_RETURN 及其内联 leave 分支，与上游 aarch64
   同文件对照；若该文件已与上游一致，转第 3 步。
3. **LoongArch 后端对照该 IR op**：常量写 `$a0`、寄存器返回值传递、
   `GCC_GLOBAL_REGS=0` 下的返回约定（与 §16 修的同一族）。

**停止条件**：
- **IR 输出正确、机器码仍是 1** → 后端常量/返回值传递 bug，修复面小，可提交补丁；
- **IR 本身就输出 1** → trace 编译期把"逐 opcode ENTER 接续"当成正常退出，属与上游共享的
  判定逻辑问题，**停止单点修复**，转 `docs/upstream-help-request.md` 向上游提问。

若第 1 步 3 次尝试内拿不到干净 IR，不再换 GDB 手段，直接按第二分支处理。

## 6. 独立未解：ovf 跨函数 trace 类型污染

`function m($n){...$s=$s*3...}` 在循环中调用时 JIT on 输出错误（off 正确）。
与 callback 问题**不合并修**。曾怀疑类型守卫失败，但 §26 证明守卫逻辑正确、
8 次 exit 是正常 trace 预热。真实机制未定。

## 7. 方法论教训

- 崩溃后条件断点的寄存器是残留，不能反推路径（§27–§33 多次误判源于此）
- **条件断点若在 SIGSEGV 后才求值，读到的是崩溃现场**，必须用崩溃前无条件断点 + 逐次计数（§36.1）
- **优先用"写入时求值"的 watchpoint 而非"崩溃后读寄存器"**（§37 正是靠它拿到 440/613 条干净时序）
- 32/64 位截断：`0x7fff...` 作为 int32 是负数，但 `blez` 是 64 位判断（正数）
- reverse debugging（GDB record）在此环境不可用（syscall 261 不支持）
- 定点 trace dump + watchpoint + `finish` 是有效的替代；但"为什么这样生成"必须回到 IR 层

## 8. 交付物

- 源码：`~/php84/php-8.4.28`（9 处修复，无插桩）
- GitHub：`tsuibin/php84-jit-loongarch64`（补丁分提交）、
  `tsuibin/php84-phpbench-loongarch64`（报告）
- 报告：`jit-crash-convergence.md`（§1–§38.1）、`phpbench-full-comparison-report.md`、本文件
- 基线快照：`~/jit-baseline-20261204/`
- 源码基线状态：`local == github committed`、0 诊断残留、可编译、bit 5/5

## 9. 历史收尾声明（§34.3，已被部分修正）

2026-12-04 曾决定：到此收尾、不新增公共结构、不写补丁，以该状态作为交接基线。
其中两项已被后续证据修正：

1. "2A 需确认 H260 归属"→ §35 已答：H260 是**下一次 callback 执行期间的 ENTER**，
   不是同层接续；且每次 callback 都已正确退出，2A 前提不成立。
2. "2A 可能需要 callback 完成标记"→ §38.1 表明问题在 **JIT trace 内联 leave 的返回状态码**，
   不需要新增结构标记。

仍然有效的约束：**不新增公共结构**、已修问题独立保留、2B 挂起、ovf 与 callback 线不合并、
基线干净不重建。
