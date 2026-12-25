<?php

namespace Tests\Unit;

use App\Services\Flow\CleanFormulaEvaluator;
use App\Services\Flow\CleanFormulaReferenceValidator;
use Tests\TestCase;

/** jdy2-g6: 数据工厂公式函数——后端算得了的才放行，算不了的报出来，不再静默按 0 算 */
class CleanFormulaFunctionSupportTest extends TestCase
{
    public function test_unsupported_functions_are_listed_once_in_order(): void
    {
        $this->assertSame([], CleanFormulaEvaluator::unsupportedFunctions('ROUND(SUM([a],[b]),2)+IF([c]>1,1,0)'));
        $this->assertSame(
            ['DATEDELTA', 'NETWORKDAYS'],
            CleanFormulaEvaluator::unsupportedFunctions('datedelta([下单日期],3)+NETWORKDAYS([a],[b])+DATEDELTA([x],1)'),
        );
        // 引号里的字、[字段名] 里的括号不算函数
        $this->assertSame([], CleanFormulaEvaluator::unsupportedFunctions('CONCAT("WEEKNUM(", [TEXT(备注)])'));
    }

    public function test_validator_reports_unsupported_function_instead_of_silent_zero(): void
    {
        $validator = new CleanFormulaReferenceValidator;
        $issues = $validator->issuesForExpression('DAYS([到期日],[开始日])', ['到期日', '开始日'], [], '清洗', '7', '剩余天数');
        $this->assertCount(1, $issues);
        $this->assertSame('DAYS()', $issues[0]['invalid_field']);
        $this->assertStringContainsString('算不了的函数', $issues[0]['message']);

        $this->assertSame([], $validator->issuesForExpression('ROUND([金额]*1.13,2)', ['金额'], [], '清洗', '7', '含税'));
    }

    public function test_supported_list_matches_what_the_evaluator_really_computes(): void
    {
        $e = new CleanFormulaEvaluator;
        $row = ['名称' => ' 铣刀 Mill ', '中间' => ' a  b ', '数量' => 3, '单价' => 2.5, '空' => '', '编码' => 'ab-12345'];
        $this->assertSame('铣刀mill', $e->evaluate('CONCATENATE(LEFT(TRIM([名称]),2),LOWER(RIGHT(TRIM([名称]),4)))', $row));
        $this->assertSame(9, $e->evaluate('LEN([名称])', $row));
        $this->assertSame('a  b', $e->evaluate('TRIM([中间])', $row));
        $this->assertSame('123', $e->evaluate('MID([编码],4,3)', $row));
        $this->assertSame('AB-12345', $e->evaluate('UPPER([编码])', $row));
        $this->assertSame(true, $e->evaluate('ISEMPTY([空])', $row));
        $this->assertSame(false, $e->evaluate('ISEMPTY([名称])', $row));
        $this->assertEqualsWithDelta(1234.5, $e->evaluate('VALUE("1,234.5")', $row, 'decimal'), 1e-9);
        $this->assertEqualsWithDelta(8.0, $e->evaluate('LEN([编码])', $row), 1e-9);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $e->evaluate('TODAY()', $row));
        $this->assertEqualsWithDelta(7.5, $e->evaluate('ROUND([数量]*[单价],2)', $row), 1e-9);
        $this->assertSame('多', $e->evaluate('IF([数量]>2,"多","少")', $row));
        $this->assertEqualsWithDelta(5.5, $e->evaluate('SUM([数量],[单价])', $row), 1e-9);
        // 组合在算式里
        $this->assertEqualsWithDelta(10.0, $e->evaluate('LEN([编码])+2', $row), 1e-9);

        foreach (CleanFormulaEvaluator::SUPPORTED_FUNCTIONS as $fn) {
            $this->assertSame([], CleanFormulaEvaluator::unsupportedFunctions($fn.'(1)'), $fn);
        }
    }
}
