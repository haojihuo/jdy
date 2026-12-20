<?php

namespace Tests\Unit;

use App\Services\Flow\FilterSqlBuilder;
use PHPUnit\Framework\TestCase;

/**
 * {@see FilterSqlBuilder}：嵌套 AND/OR、LIKE 变体、IN、NULL。
 */
class FilterSqlBuilderTest extends TestCase
{
    public function test_single_condition(): void
    {
        $b = new FilterSqlBuilder;
        $sql = $b->build([
            'logic' => 'AND',
            'children' => [
                ['type' => 'condition', 'field' => 'a', 'operator' => '=', 'value' => '1'],
            ],
        ]);
        $this->assertSame("`a` = '1'", $sql);
    }

    public function test_and_with_nested_or(): void
    {
        $b = new FilterSqlBuilder;
        $sql = $b->build([
            'logic' => 'AND',
            'children' => [
                ['type' => 'condition', 'field' => 'a', 'operator' => '=', 'value' => '1'],
                [
                    'type' => 'group',
                    'logic' => 'OR',
                    'children' => [
                        ['type' => 'condition', 'field' => 'b', 'operator' => '=', 'value' => '2'],
                        ['type' => 'condition', 'field' => 'c', 'operator' => '=', 'value' => '3'],
                    ],
                ],
            ],
        ]);
        $this->assertSame("(`a` = '1' AND (`b` = '2' OR `c` = '3'))", $sql);
    }

    public function test_like_variants_and_in_and_null(): void
    {
        $b = new FilterSqlBuilder;
        $sql = $b->build([
            'logic' => 'AND',
            'children' => [
                ['type' => 'condition', 'field' => 'x', 'operator' => 'LIKE', 'value' => 'foo'],
                ['type' => 'condition', 'field' => 'y', 'operator' => 'LEFT_LIKE', 'value' => 'bar'],
                ['type' => 'condition', 'field' => 'z', 'operator' => 'RIGHT_LIKE', 'value' => 'baz'],
                ['type' => 'condition', 'field' => 'p', 'operator' => 'IN', 'value' => '1,2'],
                ['type' => 'condition', 'field' => 'q', 'operator' => 'IS NULL', 'value' => ''],
            ],
        ]);
        $this->assertStringContainsString("`x` LIKE '%foo%'", $sql);
        $this->assertStringContainsString("`y` LIKE '%bar'", $sql);
        $this->assertStringContainsString("`z` LIKE 'baz%'", $sql);
        $this->assertStringContainsString("`p` IN ('1', '2')", $sql);
        $this->assertStringContainsString("`q` IS NULL", $sql);
    }

    public function test_equals_zero_is_literal_not_null(): void
    {
        $b = new FilterSqlBuilder;
        $sql = $b->build([
            'logic' => 'AND',
            'children' => [
                ['type' => 'condition', 'field' => 'qty', 'operator' => '=', 'value' => '0'],
            ],
        ]);
        $this->assertSame("`qty` = '0'", $sql);
        $this->assertStringNotContainsString('IS NULL', $sql);
    }
}
