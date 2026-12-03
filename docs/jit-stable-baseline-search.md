# 寻找 LoongArch JIT 稳定配置 / 最小基线（结论：不存在）

## 背景

多轮修复后 JIT on 仍会崩。本轮换思路：不去追单次崩溃，而是系统性地找
"能稳定跑通"的 JIT 配置或 workload 子集，作为可用基线。

## 1. 穷举全部 4 位 opcache.jit 配置

PHP 8.4 的 4 位配置为 CRTO（见 `zend_jit.c:zend_jit_parse_config_num`）：
- O(个位) 1-5：优化级别
- T(十位) 0/1/2/3/5：触发方式（0=script load, 1=first exec, 3=hot counters, 5=tracing）
- R(百位) 0-2：寄存器分配/CPU flags
- C(千位) 0-1：AVX

穷举全部 120 个组合（workload: `sc` 字符串拼接，2s 超时）：

| 结果 | 数量 |
|---|---|
| OK | 24 |
| SEGV | 78 |
| 其它 | 18 |

**24 个 OK 的配置全部是 T=1**（`ON_FIRST_EXEC`）。但用 `opcache.jit_debug=16384`
验证发现：**T=1 配置编译了 0 个 trace**。也就是说这些配置"稳定"是因为 CLI 模式下
根本没触发 JIT，是假象。

**唯一真正编译 trace 的是 T=5（tracing）**，而它必定触发崩溃。结论：不存在
"降低复杂度就能稳定 JIT"的配置——只要真编译 trace，就会进入同一套崩溃路径。

## 2. 隔离 opcode / workload 子集

用单循环、短时运行（500 次迭代）逐个测 10 个 workload，tracing 模式：

| 初始观察 | workload |
|---|---|
| 稳定 5/5 | add, mul, float, concat, array, cmp |
| 间歇 | func (2/5) |
| 必崩 | switch, mod, bit (0/5) |

一度以为找到了"稳定子集"。但把同样 workload 提高 revs（2000→20000）或
改成 warmup+bench 双循环后，**原先稳定的也全部开始崩**（add 从 5/5 降到 0/6）。

最终连最初 20/20 通过的 `min.php`（纯加法）在后续运行也 SIGSEGV。

## 3. 结论

崩溃是**真正间歇性**的：同一个脚本、同一配置，短时能正确执行并输出正确结果
（如 `min.php` 输出 499500），但反复运行必然触发 SIGSEGV。表现与运行时长、
循环结构、地址布局相关，但无法用配置或 workload 子集规避。

因此：
- **不存在可用的 JIT 稳定基线**，不能用当前 JIT 做性能对比或生产用途。
- "稳定子集"是短时运行的假象，不能作为结论；已删除相关基准脚本。
- 这与根因报告一致：符号扩展/A/B/C 是确定修复，但 exit-stub/栈帧/deopt 路径
  的间歇性缺陷仍未被消除。

## 4. 与之前结论的关系

本轮没有改动任何源码（源码树保持 4 个已固化提交的干净状态，无插桩、
`opcache.jit=off` 正常）。本轮价值在于**排除了"配置规避"这条路**，证明问题
在 JIT 代码生成本身，而不是配置或 workload 选择。后续若要继续，只有回到
exit-stub / deopt / 栈帧约定的系统性修复，没有捷径。
