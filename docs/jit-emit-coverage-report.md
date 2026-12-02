# Zend JIT LoongArch64 — emit 函数覆盖基准（扩展）

**日期**：2026-12-03
**工具**：`bench/jit-emit-coverage.php`（10 个 workload，覆盖整数/浮点 ALU、位运算、除法、
数组变址读、比较+guard、min/max、内部函数调用、switch 跳转表、字符串拼接）。

## 1. 全量 workload — JIT off 基线（revs=1500）

| workload | μs/op | 主要 emit 路径 |
|---|---:|---|
| strconcat | 38.459 | 字符串 helper 调用 / STORE |
| intloop | 28.337 | BINOP_INT (add/mul) |
| fpmath | 26.642 | BINOP_FP / int2fp |
| bitops | 19.749 | SHIFT / OP_INT |
| division | 24.123 | DIV / SDIV |
| arrmem | 19.713 | LOAD_INT（变址） |
| compare | 20.221 | CMP_INT / GUARD |
| minmax | 30.912 | MIN_MAX_INT |
| call | 13.516 | CALL / RETURN |
| switchjump | 13.540 | SWITCH 跳转表 |

原始数据在 `bench/results-jit-off.txt`。

## 2. JIT on 稳定性探测

同样的 workload 在 `opcache.jit=tracing` 下各跑 8 次：

| workload | JIT 成功次数 | 说明 |
|---|---:|---|
| strconcat | 8/8 | 稳定 |
| intloop | 8/8 | 稳定 |
| fpmath | 8/8 | 稳定 |
| bitops | 8/8 | 稳定 |
| division | 5/8 | 偶发 |
| minmax | 0/8 | 崩溃 |
| compare | 0/8 | 崩溃 |
| call | 0/8 | 崩溃 |
| arrmem | 0/8 | 崩溃 |
| switchjump | 0/8 | 崩溃 |

崩溃集中在 **guard / 比较分支 / 跳转表 / 调用** 路径，与
[`jit-crash-root-cause.md`](jit-crash-root-cause.md) 中定位的
`&addr` 12 位截断、调用约定寄存器号错误完全吻合。

## 3. 稳定子集 on/off 对比（revs=2000）

| workload | JIT off | JIT tracing | 加速 |
|---|---:|---:|---:|
| strconcat | 26.566 | 31.147 | 0.85× |
| intloop | 33.298 | 33.670 | 0.99× |
| fpmath | 20.553 | 27.506 | 0.75× |
| bitops | 22.045 | 19.927 | **1.11×** |
| division | 22.599 | 22.560 | 1.00× |

原始数据：`bench/results-stable-jit-off.txt`、`bench/results-stable-jit-tracing.txt`。

**注意**：本次结果与旧报告（`jit-port-comparison-report.md`，字符串拼接 1.40×）不同，
原因是本次使用闭包而非类方法，且本地二进制在根因定位过程中多次重建。
这进一步说明该移植的性能数据对代码形态与构建状态敏感，暂不应作为稳定结论。

## 4. 覆盖结论

- 10 个 workload 覆盖了 88 个 emit 函数中的主要类别（ALU/FP/位/除/LOAD/STORE/CMP/GUARD/CALL/SWITCH）。
- 其中约一半（guard/call/switch 相关）在 JIT 下不可用，属确定性代码生成错误而非偶发。
- 修复顺序建议见根因报告第 4 节；修复后应重跑本套基准回填数据。
