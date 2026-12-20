<?php
// 用法：php php-run.php <类目录> <cases.json> [-v]
date_default_timezone_set('UTC');
spl_autoload_register(function ($c) use ($argv) { $f = $argv[1].'/'.basename(str_replace('\\', '/', $c)).'.php'; if (str_starts_with($c, 'App\\Jdy2Formula\\') && is_file($f)) require $f; });
use App\Jdy2Formula\{FieldTree, FormulaRuntime, JsDate, Js};
$in = json_decode(file_get_contents($argv[2]), true);
$r8 = function ($v) use (&$r8) { if (is_array($v)) { if (isset($v['__num'])) return $v['__num']; return array_map($r8, $v); } return is_int($v) ? (float) $v : $v; };
$close = function ($a, $b) use (&$close) {
    if (is_float($a) && is_nan($a)) $a = 'NaN'; if (is_float($a) && is_infinite($a)) $a = $a > 0 ? 'Infinity' : '-Infinity';
    if (is_float($a) && is_float($b)) return $a === $b || abs($a - $b) <= 1e-13 * max(abs($a), abs($b));
    if (is_array($a) && is_array($b)) { if (count($a) !== count($b)) return false; foreach ($a as $k => $v) if (! array_key_exists($k, $b) || ! $close($v, $b[$k])) return false; return true; }
    return $a === $b;
};
$ok = 0; $exact = 0; $bad = []; $unsure = []; $t = hrtime(true); $byKind = [];
foreach ($in['cases'] as $c) {
    $tree = new FieldTree($c['schema']);
    $m = $r8($c['model']); $want = $r8($c['out']);
    $rt = new FormulaRuntime($tree, new JsDate('Asia/Shanghai'), $in['now'], INF, fn () => 0.4375);
    try {
        if ($c['kind'] === 'default') $rt->defaults($m); elseif ($c['kind'] === 'live') $rt->live($m); else $tree->clearHidden($m);
    } catch (\Throwable $e) { $bad[] = [$c, get_class($e).$e->getMessage().' '.$e->getFile().':'.$e->getLine()]; continue; }
    if ($rt->unsure) { $unsure[] = [$c, $rt->unsure]; continue; }
    if ($close($m, $want)) { $ok++; $byKind[$c['kind']] = ($byKind[$c['kind']] ?? 0) + 1; if (json_encode($m) === json_encode($want)) $exact++; } else $bad[] = [$c, $m];
}
$ms = (hrtime(true) - $t) / 1e6;
echo count($in['cases']), " cases ok=$ok (identical text=$exact) bad=", count($bad), ' unsure=', count($unsure), ' ', json_encode($byKind), sprintf(" %.0fms\n", $ms);
$show = function ($c) { $o = []; foreach ($c['schema'] as $f) { foreach (['defaultFormulaText', 'formulaText'] as $k) if (! empty($f['specialSettings'][$k]) && $f['id'] !== 's4') $o[] = $f['id'].':'.$f['type'].'='.$f['specialSettings'][$k]; } return implode(' ; ', $o); };
foreach (array_slice($bad, 0, (int) ($argv[3] ?? 25)) as [$c, $got]) {
    echo '--- ', $c['kind'], ' ', $show($c), "\n";
    if (is_string($got)) { echo "   EX $got\n"; continue; }
    foreach ($c['out'] + $got as $k => $_) { $w = $r8($c['out'][$k] ?? 'ABSENT'); $g = $got[$k] ?? 'ABSENT'; if (! $close($g, $w)) echo "   $k want=", json_encode($w, 256), ' got=', is_float($g) && ! is_finite($g) ? $g : json_encode($g, 256), "\n"; }
    echo '   model ', mb_substr(json_encode($c['model'], 256), 0, 420), "\n";
}
$u = []; foreach ($unsure as [$c, $why]) { $k = implode(',', array_unique($why)); $u[$k][] = mb_substr($show($c), 0, 90); }
foreach ($u as $k => $l) echo "unsure $k: ", count($l), "\n   ", implode("\n   ", array_slice(array_unique($l), 0, 12)), "\n";
