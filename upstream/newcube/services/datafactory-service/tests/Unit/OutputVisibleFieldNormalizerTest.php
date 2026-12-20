<?php

namespace Tests\Unit;

use App\Services\Flow\OutputVisibleFieldNormalizer;
use PHPUnit\Framework\TestCase;

final class OutputVisibleFieldNormalizerTest extends TestCase
{
    public function test_stale_third_column_is_removed_and_order_is_kept(): void
    {
        $once = OutputVisibleFieldNormalizer::normalize(
            ['field_1', 'field_2', 'field_3'],
            ['field_1', 'field_2'],
        );
        $twice = OutputVisibleFieldNormalizer::normalize(
            ['field_1', 'field_2', 'field_3'],
            ['field_1', 'field_2'],
        );

        $this->assertSame('kept', $once['status']);
        $this->assertSame(['field_1', 'field_2'], $once['columns']);
        $this->assertSame($once, $twice);
        $this->assertNotContains('field_3', $once['columns']);
    }

    public function test_partial_selection_is_not_expanded(): void
    {
        $result = OutputVisibleFieldNormalizer::normalize(['field_1'], ['field_1', 'field_2', 'field_3']);

        $this->assertSame('kept', $result['status']);
        $this->assertSame(['field_1'], $result['columns']);
    }

    public function test_three_columns_stay_three_columns(): void
    {
        $columns = ['field_1', 'field_2', 'field_3'];
        $result = OutputVisibleFieldNormalizer::normalize($columns, $columns);

        $this->assertSame('kept', $result['status']);
        $this->assertSame($columns, $result['columns']);
    }

    public function test_no_overlap_is_none_matched_and_not_all_upstream_columns(): void
    {
        $upstream = ['field_1', 'field_2'];
        $result = OutputVisibleFieldNormalizer::normalize(['field_3'], $upstream);

        $this->assertSame('none_matched', $result['status']);
        $this->assertSame([], $result['columns']);
        $this->assertNotSame($upstream, $result['columns']);
        $this->assertNotContains('field_3', $result['columns']);
    }

    public function test_null_and_explicit_empty_stay_distinct_from_none_matched(): void
    {
        $this->assertSame(
            ['status' => 'unchanged', 'columns' => []],
            OutputVisibleFieldNormalizer::normalize(null, ['field_1', 'field_2']),
        );
        $this->assertSame(
            ['status' => 'explicit_empty', 'columns' => []],
            OutputVisibleFieldNormalizer::normalize([], ['field_1', 'field_2']),
        );
    }
}
