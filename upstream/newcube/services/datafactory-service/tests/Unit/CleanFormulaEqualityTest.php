<?php

namespace Tests\Unit;

use App\Services\Flow\CleanFormulaEvaluator;
use PHPUnit\Framework\TestCase;

class CleanFormulaEqualityTest extends TestCase
{
    public function test_double_equals_compares_both_sides_instead_of_zero(): void
    {
        $evaluator = new CleanFormulaEvaluator;

        $this->assertSame('相等', $evaluator->evaluate('IF(100==100,"相等","不等")', []));
        $this->assertSame('上限', $evaluator->evaluate('IF([补贴]==100,"上限","超限")', ['补贴' => 100]));
        $this->assertSame('零值', $evaluator->evaluate('IF([补贴]==0,"零值","其他")', ['补贴' => 0]));
        $this->assertSame('相等', $evaluator->evaluate('IF(100=100,"相等","不等")', []));
        $this->assertSame('相等', $evaluator->evaluate('IF(100!=100,"不等","相等")', []));
    }
}
