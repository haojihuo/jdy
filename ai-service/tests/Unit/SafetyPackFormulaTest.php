<?php

namespace Tests\Unit;

use App\Domain\Generation\Contract\FieldNormalizer;
use PHPUnit\Framework\TestCase;

/** 安全生产专家包里带公式的到期日：原样走一遍字段规范化，公式不能被丢，引用要全部翻成字段标题 */
class SafetyPackFormulaTest extends TestCase
{
    public function test_every_pack_formula_survives_normalization(): void
    {
        $pack = json_decode((string) file_get_contents(__DIR__.'/../../resources/experts/safety_production.json'), true, 512, JSON_THROW_ON_ERROR);
        $count = 0;

        foreach (array_merge(...array_column($pack['modules'], 'forms')) as $form) {
            $formulas = array_column(array_filter($form['fields'], static fn (array $f): bool => isset($f['formula'])), 'formula', 'label');
            if ($formulas === []) {
                continue;
            }

            $labels = array_column($form['fields'], 'label', 'code');
            $rows = array_map(static fn (array $f): array => ['key' => $f['code']] + $f, $form['fields']);
            $result = (new FieldNormalizer)->normalize($rows);
            $byLabel = array_column($result['fields'], null, 'label');

            foreach ($formulas as $label => $formula) {
                $expected = preg_replace_callback('/\[(\w+)\]/', static fn (array $m): string => '['.$labels[$m[1]].']', $formula);
                $settings = $byLabel[$label]['specialSettings'];
                $this->assertSame('formula', $settings['defaultMode'], $form['name'].' '.$label.' '.json_encode($result['notes'], JSON_UNESCAPED_UNICODE));
                $this->assertSame($expected, $settings['defaultFormulaText']);
                $this->assertTrue($byLabel[$label]['readonly']);
                $count++;
            }
            foreach ($form['fields'] as $field) {
                if (isset($field['default'])) {
                    $this->assertSame($field['default'], (string) $byLabel[$field['label']]['specialSettings']['defaultValue']);
                }
            }
        }

        $this->assertGreaterThanOrEqual(12, $count);
    }

    /** 特种作业已取消定期复审，改为到期换证（应急管理部令第 19 号，2026-06-01 起施行） */
    public function test_special_work_wording_follows_the_current_rule(): void
    {
        $raw = (string) file_get_contents(__DIR__.'/../../resources/experts/safety_production.json');
        // 只剩数据流里给老系统字段留的别名
        $this->assertSame(1, substr_count($raw, '复审'));
    }
}
