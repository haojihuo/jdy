<?php

namespace Tests\Unit;

use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormulaNormalizer;
use App\Domain\Generation\Prompt\FieldsPrompt;
use App\Domain\Generation\Prompt\PlatformPrimer;
use PHPUnit\Framework\TestCase;

/**
 * 计算公式从「模型按 key 写」到「运行时按标题求值」的翻译。
 *
 * 这里一律走 FieldNormalizer 的完整出口而不是直接调 FormulaNormalizer，因为
 * 真正要保证的是整条链路的结果：翻译依赖 code 生成和子表摊平的产物，单独测
 * 翻译器会把这两步的假设测丢。
 */
class FormulaNormalizerTest extends TestCase
{
    /**
     * @param  array<int, array>  $aiFields
     * @return array{fields: array<int, array>, notes: array<int, array>}
     */
    private function normalize(array $aiFields): array
    {
        return (new FieldNormalizer)->normalize($aiFields);
    }

    /** @param array<int, array> $fields */
    private function byLabel(array $fields, string $label): array
    {
        foreach ($fields as $field) {
            if (($field['label'] ?? '') === $label) {
                return $field;
            }
        }

        $this->fail("没有找到标题是「{$label}」的字段");
    }

    /** @param array<int, array> $notes */
    private function noteCodes(array $notes): array
    {
        return array_column($notes, 'code');
    }

    // ---------- 翻译 ----------

    public function test_a_formula_written_with_field_keys_becomes_one_written_with_labels(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'price', 'label' => '单价', 'type' => 'number', 'semantic' => 'money'],
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'semantic' => 'money',
                'formula' => '[qty] * [price]'],
        ]);

        $amount = $this->byLabel($result['fields'], '金额');

        $this->assertSame('[数量] * [单价]', $amount['specialSettings']['defaultFormulaText']);
        $this->assertSame('formula', $amount['specialSettings']['defaultMode']);
    }

    public function test_a_computed_field_is_made_read_only(): void
    {
        // 算出来的值让人能改，改完下一轮重算又被覆盖，用户会以为输入被吃了
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'price', 'label' => '单价', 'type' => 'number'],
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'formula' => '[qty] * [price]'],
        ]);

        $this->assertTrue($this->byLabel($result['fields'], '金额')['readonly']);
        $this->assertFalse($this->byLabel($result['fields'], '数量')['readonly']);
    }

    public function test_a_field_without_a_formula_keeps_the_plain_default_mode(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
        ]);

        $qty = $this->byLabel($result['fields'], '数量');

        $this->assertSame('custom', $qty['specialSettings']['defaultMode']);
        $this->assertSame('', $qty['specialSettings']['defaultFormulaText']);
    }

    public function test_a_formula_may_reference_a_field_defined_after_it(): void
    {
        // 「合计」写在明细前面是很自然的排版，不能因此翻译失败
        $result = $this->normalize([
            ['key' => 'total', 'label' => '合计', 'type' => 'number', 'formula' => '[subtotal] + [tax]'],
            ['key' => 'subtotal', 'label' => '小计', 'type' => 'number'],
            ['key' => 'tax', 'label' => '税额', 'type' => 'number'],
        ]);

        $this->assertSame('[小计] + [税额]',
            $this->byLabel($result['fields'], '合计')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_formula_may_also_reference_fields_by_their_label(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'formula' => '[数量] * 10'],
        ]);

        $this->assertSame('[数量] * 10',
            $this->byLabel($result['fields'], '金额')['specialSettings']['defaultFormulaText']);
    }

    // ---------- 子表 ----------

    public function test_a_subform_column_formula_resolves_within_its_own_row(): void
    {
        $result = $this->normalize([
            ['key' => 'items', 'label' => '报价明细', 'type' => 'subform', 'children' => [
                ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
                ['key' => 'price', 'label' => '单价', 'type' => 'number'],
                ['key' => 'line_amount', 'label' => '小计', 'type' => 'number',
                    'formula' => '[qty] * [price]'],
            ]],
        ]);

        // 子表的列要带上子表名，否则主表同名字段会先被匹配走
        $this->assertSame('[报价明细-数量] * [报价明细-单价]',
            $this->byLabel($result['fields'], '小计')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_main_form_total_aggregates_a_subform_column(): void
    {
        // 这是用户最初提的那个例子：销售报价单的报价总额
        $result = $this->normalize([
            ['key' => 'items', 'label' => '报价明细', 'type' => 'subform', 'children' => [
                ['key' => 'line_amount', 'label' => '小计', 'type' => 'number'],
            ]],
            ['key' => 'total', 'label' => '报价总额', 'type' => 'number', 'semantic' => 'money',
                'formula' => 'SUM([line_amount])'],
        ]);

        $total = $this->byLabel($result['fields'], '报价总额');

        $this->assertSame('SUM([报价明细-小计])', $total['specialSettings']['defaultFormulaText']);
        $this->assertTrue($total['readonly']);
    }

    public function test_a_main_form_field_cannot_reference_a_subform_column_without_aggregating(): void
    {
        $result = $this->normalize([
            ['key' => 'items', 'label' => '明细', 'type' => 'subform', 'children' => [
                ['key' => 'line_amount', 'label' => '小计', 'type' => 'number'],
            ]],
            ['key' => 'total', 'label' => '总额', 'type' => 'number', 'formula' => '[line_amount] * 2'],
        ]);

        $this->assertContains('field.formula.subform_needs_aggregate', $this->noteCodes($result['notes']));
        $this->assertSame('', $this->byLabel($result['fields'], '总额')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_subform_column_cannot_reference_another_subform(): void
    {
        $result = $this->normalize([
            ['key' => 'a', 'label' => '收货明细', 'type' => 'subform', 'children' => [
                ['key' => 'recv_qty', 'label' => '收货数量', 'type' => 'number'],
            ]],
            ['key' => 'b', 'label' => '退货明细', 'type' => 'subform', 'children' => [
                ['key' => 'back_qty', 'label' => '退货数量', 'type' => 'number', 'formula' => '[recv_qty] - 1'],
            ]],
        ]);

        $this->assertContains('field.formula.cross_subform', $this->noteCodes($result['notes']));
    }

    public function test_a_subform_column_may_reference_a_main_form_field(): void
    {
        $result = $this->normalize([
            ['key' => 'rate', 'label' => '税率', 'type' => 'number'],
            ['key' => 'items', 'label' => '明细', 'type' => 'subform', 'children' => [
                ['key' => 'net', 'label' => '不含税金额', 'type' => 'number'],
                ['key' => 'tax', 'label' => '税额', 'type' => 'number', 'formula' => '[net] * [rate]'],
            ]],
        ]);

        $this->assertSame('[明细-不含税金额] * [税率]',
            $this->byLabel($result['fields'], '税额')['specialSettings']['defaultFormulaText']);
    }

    // ---------- 拦截 ----------

    public function test_a_formula_referencing_a_field_that_does_not_exist_is_dropped(): void
    {
        $result = $this->normalize([
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'formula' => '[qty] * [price]'],
        ]);

        $this->assertContains('field.formula.unknown_reference', $this->noteCodes($result['notes']));
        $this->assertSame('', $this->byLabel($result['fields'], '金额')['specialSettings']['defaultFormulaText']);
        $this->assertFalse($this->byLabel($result['fields'], '金额')['readonly']);
    }

    public function test_a_formula_using_a_function_the_runtime_does_not_have_is_dropped(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'formula' => 'VLOOKUP([qty], 1, 2)'],
        ]);

        $this->assertContains('field.formula.unknown_function', $this->noteCodes($result['notes']));
    }

    public function test_a_chinese_label_is_not_mistaken_for_a_function_call(): void
    {
        // 抠掉字段引用再找函数名，否则「[本月用量](」这种写法会误报
        $result = $this->normalize([
            ['key' => 'used', 'label' => '本月用量', 'type' => 'number'],
            ['key' => 'base', 'label' => '基数', 'type' => 'number'],
            ['key' => 'r', 'label' => '占比', 'type' => 'number', 'formula' => 'ROUND([used] / [base], 2)'],
        ]);

        $this->assertSame('ROUND([本月用量] / [基数], 2)',
            $this->byLabel($result['fields'], '占比')['specialSettings']['defaultFormulaText']);
    }

    public function test_an_aggregate_with_nested_parentheses_is_dropped(): void
    {
        // 运行时用 SUM\(([^()]*)\) 找聚合调用，括号里再有括号会匹配到错位置，
        // 算出来的数是错的 —— 那比报错更糟
        $result = $this->normalize([
            ['key' => 'items', 'label' => '明细', 'type' => 'subform', 'children' => [
                ['key' => 'amt', 'label' => '金额', 'type' => 'number'],
            ]],
            ['key' => 'total', 'label' => '合计', 'type' => 'number',
                'formula' => 'SUM(ROUND([amt], 2))'],
        ]);

        $this->assertContains('field.formula.nested_aggregate', $this->noteCodes($result['notes']));
    }

    public function test_an_aggregate_wrapped_in_another_function_is_allowed(): void
    {
        // ROUND(SUM(...), 2) 的括号层次对运行时是安全的，不能误杀
        $result = $this->normalize([
            ['key' => 'items', 'label' => '明细', 'type' => 'subform', 'children' => [
                ['key' => 'amt', 'label' => '金额', 'type' => 'number'],
            ]],
            ['key' => 'total', 'label' => '合计', 'type' => 'number',
                'formula' => 'ROUND(SUM([amt]), 2)'],
        ]);

        $this->assertSame('ROUND(SUM([明细-金额]), 2)',
            $this->byLabel($result['fields'], '合计')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_formula_referencing_itself_is_dropped(): void
    {
        $result = $this->normalize([
            ['key' => 'amount', 'label' => '金额', 'type' => 'number', 'formula' => '[amount] + 1'],
        ]);

        $this->assertContains('field.formula.self_reference', $this->noteCodes($result['notes']));
    }

    public function test_two_formulas_referencing_each_other_are_both_dropped(): void
    {
        $result = $this->normalize([
            ['key' => 'a', 'label' => '甲', 'type' => 'number', 'formula' => '[b] + 1'],
            ['key' => 'b', 'label' => '乙', 'type' => 'number', 'formula' => '[a] + 1'],
        ]);

        $this->assertContains('field.formula.circular', $this->noteCodes($result['notes']));
        $this->assertSame('', $this->byLabel($result['fields'], '甲')['specialSettings']['defaultFormulaText']);
        $this->assertSame('', $this->byLabel($result['fields'], '乙')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_long_dependency_chain_is_not_mistaken_for_a_cycle(): void
    {
        $result = $this->normalize([
            ['key' => 'a', 'label' => '甲', 'type' => 'number'],
            ['key' => 'b', 'label' => '乙', 'type' => 'number', 'formula' => '[a] + 1'],
            ['key' => 'c', 'label' => '丙', 'type' => 'number', 'formula' => '[b] + 1'],
            ['key' => 'd', 'label' => '丁', 'type' => 'number', 'formula' => '[c] + 1'],
        ]);

        $this->assertNotContains('field.formula.circular', $this->noteCodes($result['notes']));
        $this->assertSame('[丙] + 1',
            $this->byLabel($result['fields'], '丁')['specialSettings']['defaultFormulaText']);
    }

    public function test_a_formula_on_a_field_type_that_cannot_compute_is_dropped(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'who', 'label' => '负责人', 'type' => 'member_picker', 'formula' => '[qty] + 1'],
        ]);

        $this->assertContains('field.formula.unsupported_type', $this->noteCodes($result['notes']));
    }

    public function test_a_formula_that_references_nothing_is_dropped(): void
    {
        // 纯常量公式没有业务意义，多半是模型在凑数
        $result = $this->normalize([
            ['key' => 'x', 'label' => '某值', 'type' => 'number', 'formula' => '1 + 1'],
        ]);

        $this->assertContains('field.formula.no_reference', $this->noteCodes($result['notes']));
    }

    public function test_a_reference_that_matches_two_fields_is_dropped(): void
    {
        // 两个字段同名时运行时取到的是先登记的那个，与其算错不如不算
        $result = $this->normalize([
            ['key' => 'a1', 'label' => '金额', 'type' => 'number'],
            ['key' => 'a2', 'label' => '金额', 'type' => 'number'],
            ['key' => 'total', 'label' => '合计', 'type' => 'number', 'formula' => '[金额] * 2'],
        ]);

        $this->assertContains('field.formula.ambiguous_reference', $this->noteCodes($result['notes']));
    }

    public function test_dropping_one_bad_formula_does_not_affect_the_good_ones(): void
    {
        $result = $this->normalize([
            ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ['key' => 'price', 'label' => '单价', 'type' => 'number'],
            ['key' => 'good', 'label' => '金额', 'type' => 'number', 'formula' => '[qty] * [price]'],
            ['key' => 'bad', 'label' => '乱算', 'type' => 'number', 'formula' => '[不存在的字段] + 1'],
        ]);

        $this->assertSame('[数量] * [单价]',
            $this->byLabel($result['fields'], '金额')['specialSettings']['defaultFormulaText']);
        $this->assertSame('', $this->byLabel($result['fields'], '乱算')['specialSettings']['defaultFormulaText']);
    }

    // ---------- 与前端求值器的格式约定 ----------

    public function test_subform_column_references_use_the_separator_the_runtime_expects(): void
    {
        // 这条约定跨着两个仓库，谁也测不到对方：
        //   生成侧 FormulaNormalizer::buildIndex() 拼出「子表名-列名」
        //   求值侧 vueweb-master/src/views/form-designer/utils/default-value-formula-runtime.ts
        //          的 buildSubformColumnRefLabel() 按同样的格式去登记列值
        // 分隔符一旦不一致，公式在界面上永远算不出值，而且两边的测试都是绿的。
        // 改这里之前先去改那边。
        $result = $this->normalize([
            ['key' => 'items', 'label' => '报价明细', 'type' => 'subform', 'children' => [
                ['key' => 'amt', 'label' => '金额', 'type' => 'number'],
            ]],
            ['key' => 'total', 'label' => '报价总额', 'type' => 'number', 'formula' => 'SUM([amt])'],
        ]);

        $text = $this->byLabel($result['fields'], '报价总额')['specialSettings']['defaultFormulaText'];

        $this->assertSame('SUM([报价明细-金额])', $text);
        $this->assertStringContainsString('-', $text, '子表列必须用短横线连接子表名与列名');
        $this->assertStringNotContainsString('.', $text, '点号是求值器的历史兼容写法，新生成的不要用');
    }

    // ---------- 提示词与校验器必须说同一套规则 ----------

    public function test_the_prompt_lists_exactly_the_functions_the_validator_accepts(): void
    {
        // 两处各写一份清单，迟早会有一处漏改，于是模型用了一个会被当场丢掉的函数
        $prompt = (new FieldsPrompt)->system([]);

        foreach (FormulaNormalizer::ALLOWED_FUNCTIONS as $name) {
            $this->assertStringContainsString($name, $prompt, "提示词里应该列出函数 {$name}");
        }
    }

    public function test_the_prompt_explains_how_to_total_a_subform(): void
    {
        $prompt = (new FieldsPrompt)->system([]);

        $this->assertStringContainsString('SUM(', $prompt);
        $this->assertStringContainsString('子表', $prompt);
        // 用户最初抱怨的就是单据总额没算，这条得点名说
        $this->assertStringContainsString('总额', $prompt);
    }

    public function test_the_platform_primer_no_longer_claims_formulas_are_impossible(): void
    {
        $primer = PlatformPrimer::capabilities();

        $this->assertStringContainsString('计算公式', $primer);

        $forbidden = mb_substr($primer, (int) mb_strpos($primer, '【平台不能做的'));
        $this->assertStringNotContainsString('复杂公式联动', $forbidden,
            '既然要模型写公式，就不能同时在禁止清单里说平台做不了公式');
    }
}
