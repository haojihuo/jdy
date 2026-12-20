<?php
date_default_timezone_set('UTC');
spl_autoload_register(function ($c) use ($argv) { $f = $argv[1].'/'.basename(str_replace('\\', '/', $c)).'.php'; if (str_starts_with($c, 'App\\Jdy2Formula\\') && is_file($f)) require $f; });
use App\Jdy2Formula\FormulaChecker;
$in = json_decode(file_get_contents($argv[2]), true); $n = ['create' => 0, 'update' => 0]; $bad = []; $un = []; $notes = []; $caught = 0; $forgeable = 0; $miss = []; $ms = [];
$fx = function ($v) use (&$fx) { if (is_array($v)) { if (isset($v['__num'])) return null; return array_map($fx, $v); } return $v; };
foreach ($in['page'] as $c) {
    $p = $fx($c['payload']); $st = $fx($c['stored'] ?? ['root_values' => [], 'subform_values' => []]); $n[$c['op']]++;
    $mk = fn () => new FormulaChecker($c['schema'], 'Asia/Shanghai', $in['now'], 60);
    $run = fn ($root) => $c['op'] === 'create' ? $mk()->create($root, $p['subform_values']) : $mk()->update($st['root_values'], $st['subform_values'], $root, $p['subform_values']);
    $t = hrtime(true); $r = $run($p['root_values']); $ms[] = (hrtime(true) - $t) / 1e6;
    foreach ($r->notes as $k => $v) $notes[$k] = ($notes[$k] ?? 0) + $v;
    foreach ($r->unverified as $f => $w) $un[$w] = ($un[$w] ?? 0) + 1;
    if ($r->problems) $bad[] = [$c, $r];
    // 改一个假值，应该被发现
    $root = $p['root_values']; if (isset($root['c_z']) && is_numeric($root['c_z']) && ! isset($r->unverified['z']) && ! isset($r->notes['manual'])) { $forgeable++; $root['c_z'] = $root['c_z'] + 12345.5; $q = $run($root); if ($q->problems || $q->notes !== $r->notes) $caught++; else $miss[] = $c; }
}
sort($ms); echo json_encode($n), ' 误报=', count($bad), ' 改假值发现 ', $caught, '/', $forgeable, ' 说明项 ', json_encode($notes), ' 算不准 ', json_encode($un), sprintf(" p50=%.2fms p95=%.2fms max=%.1fms\n", $ms[count($ms) / 2], $ms[(int) (count($ms) * .95)], end($ms));
foreach (array_slice($bad, 0, (int) ($argv[3] ?? 10)) as [$c, $r]) { $z = array_values(array_filter($c['schema'], fn ($f) => in_array($f['id'], ['x', 'y', 'z']))); echo '--- ', $c['op'], ' ', implode(' ; ', array_map(fn ($f) => $f['id'].':'.$f['type'].'='.($f['specialSettings']['defaultFormulaText'] ?? $f['specialSettings']['formulaText']).(empty($f['relationConfig']) ? '' : ' REL'), $z)), "\n   ", json_encode($r->problems, 256), "\n   payload ", mb_substr(json_encode($c['payload'], 256), 0, 500), "\n"; if (isset($c['stored'])) echo '   stored ', mb_substr(json_encode($c['stored'], 256), 0, 400), "\n"; }
foreach (array_slice($miss, 0, 5) as $c) { $z = array_values(array_filter($c['schema'], fn ($f) => $f['id'] === 'z')); echo 'MISS ', $c['op'], ' ', $z[0]['specialSettings']['defaultFormulaText'] ?? $z[0]['specialSettings']['formulaText'], ' ', mb_substr(json_encode($c['payload'], 256), 0, 300), "\n"; }
