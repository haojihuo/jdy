<?php

namespace Tests\Unit\Jdy2Formula;

use App\Jdy2Formula\FieldTree;
use App\Jdy2Formula\FormulaChecker;
use App\Jdy2Formula\FormulaRuntime;
use App\Jdy2Formula\JsDate;
use PHPUnit\Framework\TestCase;

/**
 * jdy2 overlay（XI，S05-02）：服务端公式和电脑端真实程序逐个对照。
 *
 * 期望值由电脑端源码（default-value-formula-runtime、apply-formulas-model、form-runtime-adapter、instance）打包后算出，
 * 存在 tests/Fixtures/formula-pc-cases.json.gz。电脑端改了公式程序时要重新生成，办法见 product/fix-handoff/XI-公式核对.md。
 */
class FormulaParityTest extends TestCase
{
    /** @return array{now: float, cases: list<array<string, mixed>>, page: list<array<string, mixed>>} */
    private static function fixture(): array
    {
        return json_decode((string) gzdecode((string) file_get_contents(__DIR__.'/../../Fixtures/formula-pc-cases.json.gz')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_same_result_as_pc(): void
    {
        $in = self::fixture();
        $this->assertGreaterThan(500, count($in['cases']));
        $unsure = 0;
        foreach ($in['cases'] as $i => $c) {
            $tree = new FieldTree($c['schema']);
            $model = self::floats($c['model']);
            $rt = new FormulaRuntime($tree, new JsDate('Asia/Shanghai'), $in['now'], INF, static fn (): float => 0.4375);
            match ($c['kind']) {
                'default' => $rt->defaults($model),
                'live' => $rt->live($model),
                default => $tree->clearHidden($model),
            };
            if ($rt->unsure !== []) {
                $unsure++;

                continue;
            }
            $want = self::floats($c['out']);
            $this->assertTrue(self::same($model, $want), "第 $i 条 ".json_encode([$c['schema'], $c['model'], '电脑端' => $c['out'], '服务端' => $model], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        $this->assertLessThan(5, $unsure);
    }

    /** 电脑端真实的提交内容，一条都不能误报 */
    public function test_real_pc_payload_is_never_flagged(): void
    {
        $in = self::fixture();
        $this->assertGreaterThan(300, count($in['page']));
        foreach ($in['page'] as $i => $c) {
            $p = self::clean($c['payload']);
            $checker = new FormulaChecker($c['schema'], 'Asia/Shanghai', $in['now'], 60);
            if ($c['op'] === 'create') {
                $r = $checker->create($p['root_values'], $p['subform_values']);
            } else {
                $s = self::clean($c['stored']);
                $r = $checker->update($s['root_values'], $s['subform_values'], $p['root_values'], $p['subform_values']);
            }
            $this->assertSame([], $r->problems, "第 $i 条 ".json_encode([$c, $r->problems], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    private static function floats(mixed $v): mixed
    {
        if (is_array($v)) {
            return $v['__num'] ?? array_map(self::floats(...), $v);
        }

        return is_int($v) ? (float) $v : $v;
    }

    private static function clean(mixed $v): mixed
    {
        return is_array($v) ? (isset($v['__num']) ? null : array_map(self::clean(...), $v)) : $v;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_float($a) && ! is_finite($a)) {
            $a = is_nan($a) ? 'NaN' : ($a > 0 ? 'Infinity' : '-Infinity');
        }
        if (is_float($a) && is_float($b)) {
            return $a === $b || abs($a - $b) <= 1e-13 * max(abs($a), abs($b));
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $k => $v) {
                if (! array_key_exists($k, $b) || ! self::same($v, $b[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }
}
