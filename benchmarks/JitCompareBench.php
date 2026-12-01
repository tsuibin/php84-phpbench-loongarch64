<?php

namespace PhpBench\JitCompare;

/**
 * JIT 对比基准测试 (LoongArch64 / PHP 8.4.28)
 *
 * 覆盖两类负载：
 *  - 纯 PHP 计算（受 Zend OPcache JIT 影响，但 LoongArch64 上不可用）
 *  - 正则处理（受 PCRE JIT / SLJIT 影响，LoongArch64 上有后端）
 */
class JitCompareBench
{
    private array $data;
    private string $text;

    public function __construct()
    {
        $this->data = ['name' => 'loongarch64', 'values' => range(1, 100)];
        $this->text = str_repeat('The quick brown fox 12345 jumps over 67890 lazy dogs; ', 20);
    }

    /** @Subject @Revs(2000) @Iterations(5) */
    public function benchStringConcat(): void
    {
        $s = '';
        for ($i = 0; $i < 200; $i++) { $s .= 'x'; }
    }

    /** @Subject @Revs(2000) @Iterations(5) */
    public function benchArrayMap(): void
    {
        array_map(fn($x) => $x * 2 + 1, $this->data['values']);
    }

    /** @Subject @Revs(2000) @Iterations(5) */
    public function benchJsonEncode(): void
    {
        json_encode($this->data);
    }

    /** @Subject @Revs(1000) @Iterations(5) */
    public function benchArithmeticLoop(): void
    {
        $sum = 0;
        for ($i = 0; $i < 500; $i++) { $sum += $i * $i; }
    }

    /** @Subject @Revs(500) @Iterations(5) */
    public function benchRegexMatch(): void
    {
        preg_match('/\d+/', $this->text, $m);
    }

    /** @Subject @Revs(500) @Iterations(5) */
    public function benchRegexReplace(): void
    {
        preg_replace('/\d+/', 'N', $this->text);
    }

    /** @Subject @Revs(500) @Iterations(5) */
    public function benchRegexEmail(): void
    {
        preg_match_all('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $this->text, $m);
    }
}
