<?php

namespace Tests\Unit;

use App\Services\Flow\JoinResultBuilder;
use PHPUnit\Framework\TestCase;

final class JoinResultBuilderTest extends TestCase
{
    public function test_left_join_keeps_unmatched_left_row_with_null_right(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['k', 'amt'],
            [
                ['k' => 'A', 'amt' => 12.5],
                ['k' => 'B', 'amt' => 0],
            ],
            ['k', 'qty'],
            [
                ['k' => 'A', 'qty' => 1],
            ],
            'left',
            [['leftField' => 'k', 'rightField' => 'k']],
            null,
        );
        self::assertSame(['k', 'amt', 'k_right', 'qty'], $out['columns']);
        self::assertCount(2, $out['rows']);
        self::assertSame(12.5, $out['rows'][0]['amt']);
        self::assertSame(1, $out['rows'][0]['qty']);
        self::assertSame(0, $out['rows'][1]['amt']);
        self::assertNull($out['rows'][1]['qty']);
    }

    public function test_inner_join_drops_unmatched(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['k'],
            [['k' => 'A'], ['k' => 'B']],
            ['k'],
            [['k' => 'A']],
            'inner',
            [['leftField' => 'k', 'rightField' => 'k']],
            [],
        );
        self::assertCount(1, $out['rows']);
        self::assertSame('A', $out['rows'][0]['k']);
    }

    public function test_duplicate_join_keys_cartesian_current_behavior(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['k', 'tag'],
            [
                ['k' => 'A', 'tag' => 'l1'],
                ['k' => 'A', 'tag' => 'l2'],
            ],
            ['k', 'tag'],
            [
                ['k' => 'A', 'tag' => 'r1'],
                ['k' => 'A', 'tag' => 'r2'],
            ],
            'inner',
            [['leftField' => 'k', 'rightField' => 'k']],
            null,
        );
        self::assertCount(4, $out['rows']);
        self::assertSame('tag_right', $out['columns'][3] ?? null);
    }

    public function test_empty_visible_keeps_all_columns(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['k', 'a'],
            [['k' => 'A', 'a' => 1]],
            ['k', 'b'],
            [['k' => 'A', 'b' => 2]],
            'inner',
            [['leftField' => 'k', 'rightField' => 'k']],
            [],
        );
        self::assertSame(['k', 'a', 'k_right', 'b'], $out['columns']);
    }

    public function test_null_and_empty_join_keys_do_not_match_df003(): void
    {
        $out = $this->innerK(
            [['k' => null], ['k' => '']],
            [['k' => '']],
        );
        self::assertCount(1, $out['rows']);
        self::assertSame('', $out['rows'][0]['k']);
    }

    public function test_df003_null_does_not_match_empty_string(): void
    {
        $out = $this->innerK([['k' => null]], [['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_null_does_not_match_null(): void
    {
        $out = $this->innerK([['k' => null]], [['k' => null]]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_empty_string_matches_empty_string(): void
    {
        $out = $this->innerK([['k' => '']], [['k' => '']]);
        self::assertCount(1, $out['rows']);
    }

    public function test_df003_zero_matches_string_zero(): void
    {
        $out = $this->innerK([['k' => 0]], [['k' => '0']]);
        self::assertCount(1, $out['rows']);
    }

    public function test_df003_zero_does_not_match_empty_string(): void
    {
        $out = $this->innerK([['k' => 0]], [['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_string_zero_does_not_match_null(): void
    {
        $out = $this->innerK([['k' => '0']], [['k' => null]]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_false_does_not_match_empty_string(): void
    {
        $out = $this->innerK([['k' => false]], [['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_false_matches_string_false(): void
    {
        $out = $this->innerK([['k' => false]], [['k' => 'false']]);
        self::assertCount(1, $out['rows']);
    }

    public function test_df003_true_matches_string_true(): void
    {
        $out = $this->innerK([['k' => true]], [['k' => 'true']]);
        self::assertCount(1, $out['rows']);
    }

    public function test_df003_true_does_not_match_string_one(): void
    {
        $out = $this->innerK([['k' => true]], [['k' => '1']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_space_does_not_match_empty_string(): void
    {
        $out = $this->innerK([['k' => ' ']], [['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_multi_field_null_vs_empty_is_non_matchable(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['a', 'b'],
            [['a' => 'A', 'b' => null]],
            ['a', 'b'],
            [['a' => 'A', 'b' => '']],
            'inner',
            [
                ['leftField' => 'a', 'rightField' => 'a'],
                ['leftField' => 'b', 'rightField' => 'b'],
            ],
            null,
        );
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_left_join_null_key_keeps_left_row(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['k', 'amt'],
            [['k' => null, 'amt' => 7]],
            ['k', 'qty'],
            [['k' => '', 'qty' => 1], ['k' => null, 'qty' => 2]],
            'left',
            [['leftField' => 'k', 'rightField' => 'k']],
            null,
        );
        self::assertCount(1, $out['rows']);
        self::assertNull($out['rows'][0]['k']);
        self::assertSame(7, $out['rows'][0]['amt']);
        self::assertNull($out['rows'][0]['qty']);
        self::assertNull($out['rows'][0]['k_right']);
    }

    public function test_df003_inner_join_null_key_produces_no_row(): void
    {
        $out = $this->innerK([['k' => null]], [['k' => 'A'], ['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_missing_key_does_not_match_empty_string(): void
    {
        $out = $this->innerK([[]], [['k' => '']]);
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_pipe_values_do_not_collide_across_fields(): void
    {
        $b = new JoinResultBuilder;
        $out = $b->build(
            ['a', 'b'],
            [['a' => 'A||B', 'b' => 'C']],
            ['a', 'b'],
            [['a' => 'A', 'b' => 'B||C']],
            'inner',
            [
                ['leftField' => 'a', 'rightField' => 'a'],
                ['leftField' => 'b', 'rightField' => 'b'],
            ],
            null,
        );
        self::assertCount(0, $out['rows']);
    }

    public function test_df003_chinese_string_matches(): void
    {
        $out = $this->innerK([['k' => '中文']], [['k' => '中文']]);
        self::assertCount(1, $out['rows']);
        self::assertSame('中文', $out['rows'][0]['k']);
    }

    /**
     * @param  list<array<string, mixed>>  $left
     * @param  list<array<string, mixed>>  $right
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function innerK(array $left, array $right): array
    {
        return (new JoinResultBuilder)->build(
            ['k'],
            $left,
            ['k'],
            $right,
            'inner',
            [['leftField' => 'k', 'rightField' => 'k']],
            null,
        );
    }
}
