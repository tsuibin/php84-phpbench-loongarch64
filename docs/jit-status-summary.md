# Zend OPcache JIT LoongArch64 移植 — 阶段总结

> 截至 2026-12-04。详细证据链见 `jit-crash-convergence.md`（§1–§46）。**先读 §44 三条方法论。**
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

**当前定性（§45 最终，部分推翻 §35–§43）**：
- 每次 callback = 独立 execute_ex(Cn)，128 entry / 127 ret（最后无 ret = 崩溃）
- 崩溃路径：**JIT trace 在 MUL overflow 检查处 exit（0x11c4→0x11d4）→ deopt 回 VM
  → 重入 → internal 帧分派 → opline=0 崩溃**。与 §25–§35 的 8 次 exit/deopt 重入一致
- `$x∈[1,2,3]` 乘法不溢出 → trace 在 0x11c4 就 exit，**没执行 0x1204 的 TOP 检查、
  没执行内联 leave**。§39/§42/§43 基于"TOP 检查/内联 leave"的分析对象错误（见 §46 作废清单）
- 保留：ENTER 来自 trace handler 返回 1（§38.1 P1 实测）、JIT buffer 基址稳定（非 ASLR）

**已排除/作废**（详见 §46.1）：§39 RETURN_INT=2 即崩溃路径、§42 leave 段一致→共享语义、
§43 四格判读、"内联 leave 提前写 EG" 推断 —— 均因崩溃路径没执行到 leave 段而作废。
**不主张共享缺陷**：§8 维持 work in progress，不提 issue（连前提"leave 段被执行"都不成立）。

**下一阶段唯一线索（§46.3，不展开）**：0x11c8/0x11d4 的 `jr $t8` exit stub
是 plain exit（返回 ENTER 让 VM 跑下一条 opcode）还是 leave exit（写 EG=prev）？
若某 exit stub 同时写 EG 并返回 1，即"出口状态码与副作用不匹配"。下次只需读 $t8 目标、
反汇编 stub、看写不写 EG 及 $a0 放什么。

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


## 8. 收尾声明（2026-12-04，最终）

用户决定：**停在此处，不新增公共结构，不写具体补丁，不提 issue**。本状态作为下一阶段交接基线。
（此前 §8 的"2A 语义草案 / 窄未决点 H260"已随 §45 作废——崩溃路径根本没执行内联 leave。）

### 8.1 方法论三条（最高复用价值，下次开工先读）

1. **静态反汇编的一段代码 ≠ 运行时走它。** 任何基于反汇编的结论，必须先逐点确认 PC
   真的经过，再谈语义。§39/§42/§43 作废都是因为把"存在的代码"当成"执行的代码"。
2. **在 RX 的 JIT 页上设断点此环境不可靠。** 软件断点写不进，hbreak 批量设会静默失效；
   可行做法是**逐个 hbreak、断完即删**，或只在 C 侧（execute_ex 符号偏移）落点。
3. **每轮结论要标注"观测对象"**（trace 入口 / 某条 exit / C 侧分发点）。
   §27–§45 的反复，多数源于观测对象在不同轮次间被悄悄换掉。

> 前 30 多节的弯路，本质都是同一个错误：**把一次观测当成普遍事实**。

### 8.2 作废清单（详见 jit-crash-convergence.md §46.1）

| 章节 | 原结论 | 现状态 |
|---|---|---|
| §39 | RETURN_INT=2 / li.d a0,2 即崩溃路径 | 作废：该 RETURN 未执行 |
| §42 | leave 段与上游一致 → 共享语义 | 论据作废：未执行到 leave 段 |
| §43 | 四格判读 | 作废：都假设进了 leave/helper |
| §41/44 | 内联 leave 提前写 EG | 作废 |
| §38.1 | ENTER 来自 trace handler 返回 1 | 保留（P1 实测） |
| §25–§35 | exit → deopt 重入 → internal 帧分派 | 保留，§45 确认主路径 |

### 8.3 下一阶段唯一线索（§46.3）

崩溃回到"trace 在 MUL 处 exit"，关键在 `0x11c8/0x11d4` 的 `jr $t8` exit stub：
是 plain exit（返回 ENTER 继续跑下一条 opcode）还是 leave exit（写 EG=prev）？
若某 stub 同时写 EG 且返回 1，即"出口状态码与副作用不匹配"。
下次只需读 $t8 目标、反汇编 stub、看写不写 EG 及 $a0 放什么——属新一轮取证，现在不做。

### 8.4 交付物状态

已修 9 处独立保留；callback 崩溃保留完整证据链 + 作废清单，独立未修；
2B 候选挂起；ovf 线独立调查；§8 upstream-help-request 为 work in progress、不提 issue；
基线干净、不重建、不应用补丁。下一阶段从本文件接，先读 §8.1 三条方法论。
