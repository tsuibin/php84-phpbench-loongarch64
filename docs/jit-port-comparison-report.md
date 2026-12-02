# Zend OPcache JIT on LoongArch64 — 移植后 on/off 对比报告

**日期**：2026-12-02
**平台**：Loongnix Server 23.3 / loongarch64（Loongson 3C6000）
**PHP**：8.4.28，自编译并移植 Zend OPcache JIT 后端（详见 `~/php-jit-port/`）
**JIT 模式**：off / tracing / function

## 1. 背景

PHP 8.4 上游 IR JIT 只支持 x86/x64/aarch64，本工作为其新增了 LoongArch64 后端
（88 个 emit 函数、DynASM VREG/IMMV 补丁、显式溢出/比较标志寄存器等）。
本报告对比移植后的 JIT 与关闭 JIT 的性能。

## 2. 方法

- benchmark runner：内联类定义（6 个 workload：字符串拼接、array_map、json_encode、
  算术循环、正则匹配、密集 switch），warmup 300 轮后按各 subject 固定 revs 计时。
- 三种 JIT 模式各采集 5 次有效运行，取中位数。
- 注：phpbench 框架自身在 JIT 下会触发本移植的一个已知间歇性崩溃（见第 5 节），
  故用等价的内联 runner 代替（测试 workload 与 phpbench benchmark 相同）。

## 3. 结果（μs/op，中位数）

| subject | JIT off | tracing | function | tracing 加速 | function 加速 |
|---|---|---|---|---|---|
| 字符串拼接 (200 次 .=) | 21.311 | **15.274** | 24.007 | **1.40×** | 0.89× |
| array_map (100 元素) | 13.549 | 14.647 | 15.378 | 0.93× | 0.88× |
| json_encode | 2.107 | **1.843** | 2.424 | **1.14×** | 0.87× |
| 算术循环 (500 次) | 23.324 | 23.322 | 23.350 | 1.00× | 1.00× |
| 正则匹配 | 0.589 | 0.587 | 0.502 | 1.00× | 1.17× |
| 密集 switch (12 case) | 0.125 | 0.136 | 0.135 | 0.92× | 0.93× |

**关键结论**：JIT tracing 在字符串拼接上达到 **1.40×** 加速，json_encode 1.14×；
算术循环因主体是 PHP 解释器内部函数（`$s += $i*$i` 的 VM 指令），tracing JIT 收益不明显；
function 模式整体偏慢（编译开销 + 调用频率）。

## 4. 与之前"无 Zend JIT"时的对比

此前（上游无 LoongArch JIT 后端时）只能测 PCRE JIT，正则替换 3.5×；
现在 Zend JIT 可用后，纯 PHP 字符串操作获得 1.4× 加速——这是此前完全做不到的。

## 5. 已知问题（如实记录）

1. **间歇性崩溃**：JIT 模式下同一脚本多次运行偶发 SIGSEGV（本次采集中 tracing 约 40% 概率），
   与文件路径/opcache 缓存状态相关；用全新文件可稳定复现成功运行。
   推测为 JIT 生成代码中的地址重定位（32 位截断）与 ASLR 交互问题，待进一步定位。
2. **跨文件 JIT 崩溃**：phpbench 框架（大量 vendor 文件）在 JIT 下必崩，
   内联同文件的 benchmark 类则正常，指向跨文件 op_array 的 JIT 代码生成问题。
3. **switch 跳转表**：已用 BL 技巧实现（ra 作表基址），密集 switch 功能正确
   （240000/240000 用例通过），但性能未体现优势。

## 6. 复现

```sh
PHP=/home/username/php84/install-jit/bin/php
OPC=$(find /home/username/php84/install-jit -name 'opcache.so' | head -1)
$PHP -d zend_extension=$OPC -d opcache.enable_cli=1 \
  -d opcache.jit=tracing -d opcache.jit_buffer_size=128M /tmp/jb-full.php
```

JIT 后端源码与补丁见：
- `https://github.com/tsuibin/php84-jit-loongarch64`
- `https://github.com/tsuibin/dynasm-loongarch64`
