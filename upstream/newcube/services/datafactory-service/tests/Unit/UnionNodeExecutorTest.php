<?php

namespace Tests\Unit;

use App\Services\Flow\UnionNodeConfigNormalizer;
use App\Services\Flow\UnionNodeExecutor;
use PHPUnit\Framework\TestCase;

class UnionNodeExecutorTest extends TestCase
{
    public function test_build_union_all_sql_with_null_padding(): void
    {
        $ex = new UnionNodeExecutor(new UnionNodeConfigNormalizer);
        $cfg = [
            'union_mode' => 'union_all',
            'result_fields' => [
                ['key' => 'a'],
                ['key' => 'b'],
                ['key' => 'c'],
            ],
            'source_mappings' => [
                ['branch_index' => 0, 'field_map' => ['a' => 'a', 'b' => 'b', 'c' => '']],
                ['branch_index' => 1, 'field_map' => ['a' => 'a', 'b' => 'b', 'c' => 'c']],
            ],
        ];
        $sql = $ex->buildUnionAllSql($cfg, ['t_a', 't_b']);
        self::assertStringContainsString('SELECT `a` AS `a`, `b` AS `b`, NULL AS `c` FROM `t_a`', $sql);
        self::assertStringContainsString('UNION ALL', $sql);
        self::assertStringContainsString('SELECT `a` AS `a`, `b` AS `b`, `c` AS `c` FROM `t_b`', $sql);
    }

    public function test_union_mode_uses_union_not_all(): void
    {
        $ex = new UnionNodeExecutor(new UnionNodeConfigNormalizer);
        $cfg = [
            'union_mode' => 'union',
            'result_fields' => [['key' => 'x']],
            'source_mappings' => [
                ['branch_index' => 0, 'field_map' => ['x' => 'x']],
                ['branch_index' => 1, 'field_map' => ['x' => 'x']],
            ],
        ];
        $sql = $ex->buildUnionAllSql($cfg, ['u1', 'u2']);
        self::assertStringContainsString("\nUNION\n", $sql);
        self::assertStringNotContainsString('UNION ALL', $sql);
    }

    public function test_two_identical_branches_emit_union_all_not_key_merge(): void
    {
        $ex = new UnionNodeExecutor(new UnionNodeConfigNormalizer);
        $cfg = [
            'union_mode' => 'union_all',
            'result_fields' => [['key' => 'wo']],
            'source_mappings' => [
                ['branch_index' => 0, 'field_map' => ['wo' => 'wo']],
                ['branch_index' => 1, 'field_map' => ['wo' => 'wo']],
            ],
        ];
        $sql = $ex->buildUnionAllSql($cfg, ['t_a', 't_b']);
        self::assertSame(1, substr_count($sql, 'UNION ALL'));
        self::assertStringContainsString('SELECT `wo` AS `wo` FROM `t_a`', $sql);
        self::assertStringContainsString('SELECT `wo` AS `wo` FROM `t_b`', $sql);
    }
}
