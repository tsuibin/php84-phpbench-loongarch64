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

**当前根因（§35–§38.1，已推进）**：
- 每次 callback = 独立 execute_ex(Cn)，128 次 entry / 127 次 ret（最后一次无 ret = 崩溃）
- 最后一次 execute_ex(Cn) 的第一个 opcode handler 就是 **JIT code**（0x7fffe0001130），
  不是 C handler；JIT trace 内部设置 jit_trace_num、内联 closure leave（写 EG=prev、refcount 操作）
- 7 次 `a0=1 (ENTER)` 且 `EG=Cn` 之间无 EG 写入 → **同一次 execute_ex(Cn) 内**逐 opcode
  接续，每次 handler 返回 ENTER，VM 从 EG=Cn 重载继续
- 第 7 次后：JIT 内联 leave 已写 EG=internal，但该路径返回状态码**仍是 1（ENTER）**，
  没切换成"帧结束" → +88 从 EG=internal 重载 → opline=0 → +72 解引用 NULL 崩溃

**定性**：与 §16 同类——**状态码没跟着状态更新**。§16 修 return_int 常量写 $a0；
这里是 JIT 处理 RETURN 并内联 leave 后，返回值没切换成帧结束。属 VM 状态码家族，
但**不同生成点**。

**方法转向（用户 2026-12-04 指示）**：从 GDB 现场取证转向 **IR 与后端对照**。
GDB 只能描述"谁写了 EG、第几次返回什么"，无法回答"为什么生成的是 1"——
答案在 codegen 层（那条 ir_RETURN 的常量/寄存器）。

## 4. 修复草案与下一步（未应用）

**3 步 IR 对照（成本可控）**：
1. 导出崩溃 trace 的 IR：最后 callback 的 closure trace 末端，找内联 leave 后的那条
   `ir_RETURN`，记录是常量 1 / 常量 -1 / 寄存器值
2. 定位发射点：zend_jit_ir.c 中 ZEND_RETURN 分支与内联 leave helper，确认 IR 与上游
   aarch64 是否一致；一致则转第 3 步
3. LoongArch 后端对照该 IR op：重点常量写 $a0、寄存器返回、GCC_GLOBAL_REGS=0 返回约定

**两个分支与停止条件**：
- IR 正确、机器码为 1 → 后端 bug，修复面小（≈再修一次 return_int），可提交补丁
- IR 本身就输出 1 → trace 编译阶段把"逐 opcode ENTER 接续"当正常退出，属上游共享判定逻辑；
  **停止单点修复**，转上游提问材料（docs/upstream-help-request.md）
- 第 1 步 3 次尝试拿不到干净 IR → 不再换 GDB 手段，按第二分支处理

**旧草案（已被 §38.1 推进取代）**：2A"callback 执行层结束边界"——已否定"callback 层没退出"
假设；2B 挂起。不再按"ENTER+internal EG 就退出"做症状判断。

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


## 8. 收尾声明（2026-12-04）

用户决定：**到此收尾，不新增公共结构，不写具体补丁**。本状态作为下一阶段交接基线。

2A 仅定义语义，不实施症状判断（不是"ENTER + internal EG 就退出"）。它要求当前执行层
确由 zend_call_function 建立、入口 closure 已完成 leave、返回值已交付、本层不再拥有
caller 执行权。现阶段**不新增公共 callback 标记**。

**窄未决点**（保留，不影响收尾）：H251 已实际返回 zend_call_function，H260 又位于同一
callback 栈层。需确认 H260 是"下一次 callback 执行中的 ENTER（EG 已被置 internal）"，
还是"某次执行完成后未真正重新进入函数、在同一循环里接续"。这决定将来 2A 需要
"完成标记"还是查 ENTER 产生者与 EG 设置顺序。

重启 2A 实现前的落点查找顺序：
1. 现有 execute_data 标志位是否已有"本帧完成/不继续 caller"状态；
2. zend_call_function 能否用局部变量保存 callback 执行上下文（不扩展公共结构）；
3. leave/return 路径是否已有结果交付/帧完成事件可局部处理；
4. 以上都无法安全表达时，才评估新增结构字段并单独写变更说明。

交付物状态：已修问题独立保留；callback 问题保留完整证据链 + 2A 语义草案；
2B 标为"候选已挂起"；ovf 线独立调查；基线干净、不重建、不应用补丁。
