<?php
spl_autoload_register(function ($c) { $f = __DIR__.'/cls/'.basename(str_replace('\\', '/', $c)).'.php'; if (is_file($f)) require $f; });
use App\Jdy2Formula\FormulaChecker;
$f = fn ($id, $t, $l, $x = [], $p = null) => ['id' => $id, 'code' => $id, 'type' => $t, 'label' => $l, 'specialSettings' => $x] + ($p ? ['parentId' => $p] : []);
$dv = fn ($t) => ['defaultMode' => 'formula', 'defaultFormulaText' => $t];
foreach ([[10, 1], [50, 3], [200, 3], [500, 3], [1000, 3], [5000, 3]] as [$rows, $cols]) {
    $s = [$f('q', 'number', '数量'), $f('p', 'number', '单价'), $f('amt', 'number', '合计', ['formulaText' => '{数量}*{单价}']), $f('s', 'subform', '明细'), $f('a', 'number', '件数', [], 's'), $f('b', 'number', '价格', [], 's'), $f('k', 'input_text', '类别', [], 's')];
    for ($i = 0; $i < $cols; $i++) $s[] = $f("c$i", 'number', "列$i", $dv($i ? 'ROUND([明细-列'.($i - 1).']*1.13,2)' : '[明细-件数]*[明细-价格]'), 's');
    $s[] = $f('sum', 'number', '总价', $dv('SUM([明细-列0])')); $s[] = $f('sif', 'number', '甲类', $dv('SUMIF([明细-类别],"甲",[明细-价格])'));
    for ($i = 0; $i < 60; $i++) $s[] = $f("x$i", 'input_text', "其他$i");
    $L = []; for ($i = 0; $i < $rows; $i++) $L[] = ['a' => $i % 9 + 1, 'b' => $i % 7 + .5, 'k' => $i % 2 ? '甲' : '乙'];
    $ck = fn () => new FormulaChecker($s, 'Asia/Shanghai', microtime(true) * 1000, 60);
    $good = $ck()->create(['q' => 2, 'p' => 3], ['s' => $L]);
    foreach (['一致' => $good->root, '改假' => ['sum' => 1] + $good->root] as $n => $root) { $t = hrtime(true); $r = $ck()->create($root, $good->subforms); $ms = (hrtime(true) - $t) / 1e6; $t = hrtime(true); $u = $ck()->update($good->root, $good->subforms, $root, $good->subforms); printf("%5d 行 %d 列 %s 新增 %.1fms 编辑 %.1fms 内存 %dMB 问题 %d/%d\n", $rows, $cols, $n, $ms, (hrtime(true) - $t) / 1e6, memory_get_peak_usage() / 1e6, count($r->problems), count($u->problems)); }
}
