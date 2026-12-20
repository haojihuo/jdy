<?php

namespace Tests\Unit;

use App\Services\Flow\UnionResultBuilder;
use PHPUnit\Framework\TestCase;

class UnionResultBuilderStdClassRowsTest extends TestCase
{
    public function test_build_reads_values_when_branch_rows_are_std_class(): void
    {
        $b = new UnionResultBuilder;
        $left = (object) ['学号' => '001', '姓名' => '张三'];
        $right = (object) ['学号' => '002', '姓名' => '李四'];
        $shapes = [
            ['columns' => ['学号', '姓名'], 'rows' => [$left]],
            ['columns' => ['学号', '姓名'], 'rows' => [$right]],
        ];
        $maps = [
            ['output_key' => '学号', 'branch_fields' => ['学号', '学号']],
            ['output_key' => '姓名', 'branch_fields' => ['姓名', '姓名']],
        ];
        $out = $b->build($shapes, $maps);
        self::assertSame(['学号', '姓名'], $out['columns']);
        self::assertCount(2, $out['rows']);
        self::assertSame('001', $out['rows'][0]['学号']);
        self::assertSame('张三', $out['rows'][0]['姓名']);
        self::assertSame('002', $out['rows'][1]['学号']);
        self::assertSame('李四', $out['rows'][1]['姓名']);
    }
}
