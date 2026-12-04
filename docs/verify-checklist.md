# §39 后校验清单：确认崩溃是移植问题还是共享语义问题

> 用途：在把 `upstream-help-request.md` 递上去之前，用这份清单排除"移植侧 top-frame guard 缺失/错判/stub 错"三类可能。
> 性质：**只读取证，不修改源码、不重建、不动基线**。
> 结论表见 §5；只有落到最后一行的情形，才可以把问题写成"共享语义问题"并交付上游。
> 背景：§39 已证明 IR 常量=2、后端发射=`li.d $a0,2`。但这并不足以说明是共享缺陷——
> `zend_leave_helper_SPEC` 对带 `ZEND_CALL_TOP_FUNCTION` 的帧返回的是 `ZEND_VM_RETURN(-1)`，
> 只有非 top 帧才返回 `LEAVE(2)`。JIT 编译期无法静态决定，靠 `may_be_top_frame` 守卫 + halt stub 兜底。

## 检出进度

- [ ] 校验 4：§38.1 的 `a0=1` 与 §39 的 `a0=2` 矛盾已解清
- [ ] 校验 1：崩溃 trace 是否生成 halt guard（IR + 机器码双向确认）
- [ ] 顺手项：`zend_jit_ir.c` leave 段与上游 8.4.28 逐行 diff
- [ ] 校验 2：编译期 `may_be_top_frame` 取值及其输入
- [ ] 校验 3：`leave_func_helper` 返回的 `ref` 与 `ir_GE(ref, 0)` 语义
- [ ] 结论归档到 `jit-crash-convergence.md` §40

---

## 1. 校验 4 —— 先把 `a0` 到底是 1 还是 2 钉死

整套结论压在这条上：返回 1 指向 ENTER 接续，返回 2 指向 LEAVE 重载，两种机制完全不同。

**在哪取**（不要在崩溃后求值，必须在返回发生时求值）：

- 断点 1：`execute_ex+80`，条件为 `$ra == <trace 出口 ret 指令的下一条>`
  已知地址参考：`0x7fffe00012b4` 是 `ret`，其返回点即 `execute_ex+80`
- 断点 2：`0x7fffe0001278`（`li.d $a0,2`），无条件

**取什么**：

| 字段 | 说明 |
|---|---|
| `$a0` | 在 ret 刚返回时读到的那一次才是真值 |
| `EG(current_execute_data)` | 此时是 Cn 还是 internal 帧 |
| `$ra` | 是否就是该 trace 出口 |
| 命中序号 | 与 §38.1 的 128 entry / 127 ret 计数对齐 |
| `0x7fffe0001278` 执行次数 | 确认它是否在最后那次调用里被执行 |

**判读**：

- 读到 `2` → §38.1 的 `a0=1` 属另一轮或读错，后续按 LEAVE 语义走；
- 读到 `1` → §39 的 `li.d $a0,2` 不是这次路径，须重新定位退出块。

**记录**：

```text
最后一次 execute_ex(Cn) 的 +80：
  a0            = ____
  EG            = Cn / internal
  $ra           = ____ (是否 = trace 出口下一条)
  li.d a0,2 执行次数 = ____
```

- [ ] 已确认

---

## 2. 校验 1 —— 崩溃 trace 有没有 halt guard

**2.1 IR 侧**

- 用导 `TRACE-1` / `TRACE-2` 时同一套 `opcache.jit_debug` IR 打印开关，只导崩溃那一轮；
- 在 `RETURN_INT(c_29=2)`（或 `RETURN(l_63, c_29)`）**之前**找形如 `GUARD(...)` / `if (...) goto L_x` 的条件跳转；
- 记录该跳转目标标签，以及目标块是否就是 trace 的 halt / exit 块。

**2.2 机器码侧（比 IR 更硬）**

- 反汇编 trace 退出块（`0x7fffe0001278` 附近往前）；
- 看 `li.d $a0,2` **之前**是否存在条件分支，目标是某个写 `$a0=-1` 的 stub；
- 记录该 stub 的入口地址与它的返回值。

**判读**：

| IR 有 guard | 机器码有分支 | 结论 |
|---|---|---|
| 有 | 有 | 守卫已生成，转校验 3 |
| 有 | 无 | **发射丢分支** → 移植 bug（与 guard_jcc 同族） |
| 无 | 无 | **漏发射守卫** → 移植 bug |

**记录**：

```text
RETURN_INT 之前的 GUARD： 有 / 无 ，目标标签 = ____
机器码条件分支：          有 / 无 ，目标地址 = ____
halt stub 入口：           ____ ，其 $a0 = ____
```

- [ ] 已确认

---

## 3. 顺手项 —— leave 段与上游 diff（成本最低）

IR 层本与上游共享，这段若有移植改动，答案往往一步到位。

```bash
# 在源码树内
grep -n "may_be_top_frame" zend_jit_ir.c
grep -n "zend_jit_leave_func_helper" zend_jit_ir.c
grep -n "zend_jit_trace_halt_stub" zend_jit_ir.c

# 与上游同名文件对照（上游路径按本地 php-src 8.4.28 调整）
diff -u <upstream>/ext/opcache/jit/zend_jit_ir.c zend_jit_ir.c \
  | grep -n -A6 -B6 -E "may_be_top_frame|leave_func|trace_halt"
```

- 若 diff 在 leave 段为空 → 发射逻辑与上游一致，直接跳校验 2/3 看运行时输入；
- 若有改动 → 逐行判断该改动是否影响 top-frame 判定或 stub 生成。

**记录**：

```text
leave 段 diff：空 / 有改动（说明：____）
```

- [ ] 已确认

---

## 4. 校验 2 / 3 —— 定位到具体变量

### 校验 2：编译期 `may_be_top_frame`

- **断点**：在**编译该 closure trace 时**（不是运行时）`may_be_top_frame` 被赋值/使用的行，用 trace 号过滤（trace 号从 IR dump 读）；
- **取什么**：该变量实际值、参与计算的输入（帧标志、trace flags、`ZEND_CALL_TOP_FUNCTION` 来源）。
- **判读**：编译期 false，而运行时该帧确实带 `ZEND_CALL_TOP_FUNCTION` → 判断条件错，落点在该表达式。

**运行时对照（同轮取）**：在 closure 帧上读 `ZEND_CALL_INFO(ex)`，确认是否带 `ZEND_CALL_TOP_FUNCTION`。这一条单独就能说明"解释器会返回 -1，而 JIT 返回 2 是错的"。

```text
may_be_top_frame(编译期) = ____
ZEND_CALL_TOP_FUNCTION(运行时该帧) = 有 / 无
trace 号 = ____
```

- [ ] 已确认

### 校验 3：`leave_func_helper` 的 `ref`

- **断点**：`zend_jit_leave_func_helper` 调用返回处；
- **取什么**：返回的 `ref`（ir_ref 编号）、它在 IR dump 里对应哪个值、以及 `ir_GE(ref, 0)` 中 `0` 的语义；
- **判读**：`ref` 若源自"帧是否 top"的运行时位，检查后端是否把这个位算对（LoongArch 上最易出常量/标志位错）。

```text
ref = ____ （IR dump 对应 l_xx = ____）
ir_GE(ref, 0) 的 0 语义 = ____
运行时 ref 实际值 = ____
```

- [ ] 已确认

---

## 5. 结论对照表

| 校验 1 | 校验 2 / 3 | 结论 | 动作 |
|---|---|---|---|
| 无 guard | — | 漏发射守卫 | 本地修，属 guard_jcc 同族 |
| 有 guard，运行时不跳 | `ref` / 条件错 | 判断条件错 | 本地修，查 `leave_func_helper` |
| 有 guard，跳了 | stub 仍返 2 | halt stub 状态码错 | 本地修，属 §16 同族 |
| 有 guard，跳了，返 -1 | 仍崩 | 共享语义问题 | 提交上游 |

**只有最后一行成立**，才在 `upstream-help-request.md` 补一句：

> 已排除 top-frame guard 缺失、编译期错判、halt stub 状态码错误三类移植侧可能；崩溃发生在守卫与 stub 均已正确工作之后，属共享接续语义。

---

## 6. 纪律

- 全程只读：不修改源码、不 `make clean`、不重建、不应用补丁；
- 所有状态码/帧值必须在**写入时或返回时**求值，崩溃后读寄存器一律不作为路径证据（§36.1 教训）；
- 现有 IR dump 与反汇编已足够完成校验 1/2/3，不额外重跑现场；
- callback 线与 ovf 线不合并。
