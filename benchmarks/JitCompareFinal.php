<?php
namespace PhpBench\JitCompare;

/** 最终对比基准：LoongArch64 PHP 8.4.28，JIT on/off 对比 */
class JitCompareFinal
{
    private array $data;
    private string $text;
    public function __construct() {
        $this->data = ['name'=>'loongarch64','values'=>range(1,100)];
        $this->text = str_repeat('The quick brown fox 12345 jumps over 67890 lazy dogs; ', 20);
    }
    /** @Subject @Revs(5000) @Iterations(10) */
    public function benchStringConcat(): void { $s=''; for($i=0;$i<200;$i++){$s.='x';} }
    /** @Subject @Revs(5000) @Iterations(10) */
    public function benchArrayMap(): void { array_map(fn($x)=>$x*2+1,$this->data['values']); }
    /** @Subject @Revs(5000) @Iterations(10) */
    public function benchJsonEncode(): void { json_encode($this->data); }
    /** @Subject @Revs(3000) @Iterations(10) */
    public function benchArithmeticLoop(): void { $sum=0; for($i=0;$i<500;$i++){$sum+=$i*$i;} }
    /** @Subject @Revs(2000) @Iterations(10) */
    public function benchRegexMatch(): void { preg_match('/\d+/',$this->text,$m); }
    /** @Subject @Revs(2000) @Iterations(10) */
    public function benchRegexReplace(): void { preg_replace('/\d+/','N',$this->text); }
    /** @Subject @Revs(2000) @Iterations(10) */
    public function benchRegexEmail(): void { preg_match_all('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i',$this->text,$m); }
}
