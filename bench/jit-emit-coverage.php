<?php
/**
 * Zend JIT LoongArch64 — emit 函数覆盖基准
 *
 * 每个 workload 针对一组 IR emit 路径：
 *   strconcat    : 字符串拼接（LOAD/STORE/字符串 helper 调用）
 *   intloop      : 整数 ALU（BINOP_INT: add/mul）
 *   fpmath       : 浮点 ALU（BINOP_FP / int2fp）
 *   bitops       : 位运算（SHIFT / OP_INT: and/or/shl）
 *   division     : 除法（DIV/SDIV）
 *   arrmem       : 数组读（LOAD_INT，变址）
 *   compare      : 比较 + 分支（CMP_INT / GUARD）
 *   minmax       : MIN_MAX_INT
 *   call         : 内部函数调用（CALL/RETURN）
 *   switchjump   : 跳转表（SWITCH）
 *
 * 用法：
 *   php [-d opcache.jit=... ] jit-emit-coverage.php [revs]
 */
$revs = isset($argv[1]) ? (int)$argv[1] : 2000;
$only = isset($argv[2]) ? explode(',', $argv[2]) : null;
$warmup = 300;

function bench_callable(string $name, callable $fn, int $warmup, int $revs): void {
    for ($i = 0; $i < $warmup; $i++) $fn();
    $t = microtime(true);
    for ($i = 0; $i < $revs; $i++) $fn();
    printf("%-11s %9.3f us/op\n", $name, (microtime(true)-$t)/$revs*1e6);
}

$cases = [
    'strconcat'  => function(){ $s=''; for($i=0;$i<200;$i++) $s.='x'; },
    'intloop'    => function(){ $s=0; for($i=0;$i<500;$i++) $s+=$i*$i; return $s; },
    'fpmath'     => function(){ $s=0.0; for($i=0;$i<500;$i++) $s+=$i*1.5; return $s; },
    'bitops'     => function(){ $s=0; for($i=0;$i<500;$i++) $s=($s<<1)|($i&7); return $s; },
    'division'   => function(){ $s=0; for($i=1;$i<500;$i++) $s+=$i/3; return $s; },
    'arrmem'     => function(){ $a=[1,2,3,4,5]; $s=0; for($i=0;$i<500;$i++) $s+=$a[$i%5]; return $s; },
    'compare'    => function(){ $s=0; for($i=0;$i<500;$i++) if($i<250) $s++; else $s--; return $s; },
    'minmax'     => function(){ $s=0; for($i=0;$i<500;$i++) $s=max($s,$i%100); return $s; },
    'call'       => function(){ $s=0; for($i=0;$i<500;$i++) $s+=strlen("abc"); return $s; },
    'switchjump' => function(){ $s=0; for($i=0;$i<200;$i++){switch($i%4){case 0:$s+=1;break;case 1:$s+=2;break;case 2:$s+=3;break;default:$s+=4;}} return $s; },
];

echo "# JIT: ", ini_get('opcache.jit'), "  revs=$revs  warmup=$warmup\n";
foreach ($cases as $name => $fn) { if ($only !== null && !in_array($name, $only, true)) continue; bench_callable($name, $fn, $warmup, $revs); }
