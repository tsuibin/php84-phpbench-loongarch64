<?php

namespace PhpBench\Example;

/**
 * 基础 PHP 8.4 性能基准测试
 */
class ExampleBench
{
    /**
     * @Subject
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchStringConcat(): void
    {
        $s = '';
        for ($i = 0; $i < 100; $i++) {
            $s .= 'x';
        }
    }

    /**
     * @Subject
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchArrayMap(): void
    {
        $arr = range(1, 100);
        array_map(fn($x) => $x * 2, $arr);
    }

    /**
     * @Subject
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchJsonEncode(): void
    {
        $data = ['name' => 'test', 'values' => range(1, 50)];
        json_encode($data);
    }
}
