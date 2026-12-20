<?php

namespace Tests\Unit;

use App\Services\DataFactory\Executors\FilterNodeExecutor;
use PHPUnit\Framework\TestCase;

final class FilterNodeExecutorTest extends TestCase
{
    public function test_build_sql_single_equals(): void
    {
        $ex = new FilterNodeExecutor;
        $sql = $ex->buildSql(
            [
                'row_filter_logic' => 'AND',
                'row_filter_conditions' => [
                    ['fieldCode' => 'class_name', 'operator' => '=', 'value' => '1班'],
                ],
            ],
            'SELECT * FROM t1',
        );
        $this->assertStringContainsString('WHERE', $sql);
        $this->assertStringContainsString('`class_name`', $sql);
        $this->assertStringContainsString("'1班'", $sql);
    }

    public function test_apply_to_shape_filters_rows(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['班级', '姓名'],
            'rows' => [
                ['班级' => '1班', '姓名' => '张三'],
                ['班级' => '2班', '姓名' => '王五'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => '班级', 'operator' => '=', 'value' => '1班'],
            ],
        ]);
        $this->assertCount(1, $out['rows']);
        $this->assertSame('张三', $out['rows'][0]['姓名']);
    }

    public function test_build_sql_is_null_treats_blank_as_empty(): void
    {
        $ex = new FilterNodeExecutor;
        $sql = $ex->buildSql(
            [
                'row_filter_logic' => 'AND',
                'row_filter_conditions' => [
                    ['fieldCode' => '序号', 'operator' => 'IS NULL', 'value' => null],
                ],
            ],
            'SELECT * FROM t1',
        );
        $this->assertStringContainsString('`序号` IS NULL', $sql);
        $this->assertStringContainsString("TRIM(CAST(`序号` AS CHAR)) = ''", $sql);
    }

    public function test_apply_to_shape_is_null_keeps_blank_and_null(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['序号', '姓名'],
            'rows' => [
                ['序号' => null, '姓名' => '空1'],
                ['序号' => '', '姓名' => '空2'],
                ['序号' => '  ', '姓名' => '空3'],
                ['序号' => '1', '姓名' => '有值'],
                ['序号' => 0, '姓名' => '零'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => '序号', 'operator' => 'IS NULL', 'value' => null],
            ],
        ]);
        $names = array_column($out['rows'], '姓名');
        $this->assertSame(['空1', '空2', '空3'], $names);
    }

    public function test_apply_to_shape_is_not_null_drops_blank(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['序号', '姓名'],
            'rows' => [
                ['序号' => null, '姓名' => '空1'],
                ['序号' => '', '姓名' => '空2'],
                ['序号' => '1', '姓名' => '有值'],
                ['序号' => 0, '姓名' => '零'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => '序号', 'operator' => 'IS NOT NULL', 'value' => null],
            ],
        ]);
        $names = array_column($out['rows'], '姓名');
        $this->assertSame(['有值', '零'], $names);
    }

    public function test_apply_to_shape_remaps_chinese_label_to_field_code(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['field_1', 'field_2'],
            'labels' => ['field_1' => '许可证编号', 'field_2' => '姓名'],
            'rows' => [
                ['field_1' => 'A', 'field_2' => '张三'],
                ['field_1' => 'B', 'field_2' => '王五'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => '许可证编号', 'fieldName' => '许可证编号', 'operator' => '=', 'value' => 'A'],
            ],
        ]);
        $this->assertCount(1, $out['rows']);
        $this->assertSame('张三', $out['rows'][0]['field_2']);
    }

    public function test_field_allowed_accepts_label_when_columns_are_field_codes(): void
    {
        $columns = ['field_1', 'field_2'];
        $labels = ['field_1' => '许可证编号', 'field_2' => '姓名'];
        $this->assertTrue(FilterNodeExecutor::fieldAllowed('许可证编号', '许可证编号', $columns, $labels));
        $this->assertTrue(FilterNodeExecutor::fieldAllowed('field_1', '许可证编号', $columns, $labels));
        $this->assertTrue(FilterNodeExecutor::fieldAllowed('许可证编号', '', [], $labels));
        $this->assertFalse(FilterNodeExecutor::fieldAllowed('不存在列', '', $columns, $labels));
    }

    public function test_equals_zero_excludes_null_and_empty_string(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['qty', 'tag'],
            'rows' => [
                ['qty' => 0, 'tag' => 'zero_int'],
                ['qty' => '0', 'tag' => 'zero_str'],
                ['qty' => null, 'tag' => 'nul'],
                ['qty' => '', 'tag' => 'empty'],
                ['qty' => 12.5, 'tag' => 'dec'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'rowFilterLogic' => 'AND',
            'rowFilterConditions' => [
                ['field_code' => 'qty', 'operator' => '=', 'value' => 0],
            ],
        ]);
        $tags = array_column($out['rows'], 'tag');
        $this->assertSame(['zero_int', 'zero_str'], $tags);
    }

    public function test_is_null_keeps_decimal_zero_as_present(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['amt'],
            'rows' => [
                ['amt' => 0.0],
                ['amt' => '0'],
                ['amt' => null],
                ['amt' => ''],
                ['amt' => -3.14],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => 'amt', 'operator' => 'IS NULL', 'value' => null],
            ],
        ]);
        $this->assertCount(2, $out['rows']);
        $this->assertNull($out['rows'][0]['amt']);
        $this->assertSame('', $out['rows'][1]['amt']);
    }

    public function test_missing_field_equals_matches_no_rows(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['field_2'],
            'labels' => ['field_2' => "\u{751f}\u{4ea7}\u{5de5}\u{5355}\u{53f7}"],
            'rows' => [
                ['field_2' => 'WO-1'],
                ['field_2' => 'WO-2'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                ['fieldCode' => 'not_a_column', 'operator' => '=', 'value' => 'WO-1'],
            ],
        ]);
        $this->assertCount(0, $out['rows']);
        $this->assertFalse(FilterNodeExecutor::fieldAllowed('not_a_column', '', $shape['columns'], $shape['labels']));
    }

    public function test_date_range_operators_hit_expected_ids(): void
    {
        $shape = [
            'columns' => ['id', 'field_4'],
            'rows' => [
                ['id' => 'A', 'field_4' => '2028-02-28'],
                ['id' => 'B', 'field_4' => '2028-02-29'],
                ['id' => 'C', 'field_4' => '2028-03-01'],
                ['id' => 'D', 'field_4' => null],
            ],
        ];
        $expected = [
            '=' => ['B'],
            '!=' => ['A', 'C', 'D'],
            '>' => ['C'],
            '>=' => ['B', 'C'],
            '<' => ['A'],
            '<=' => ['A', 'B'],
        ];
        foreach ($expected as $op => $ids) {
            $hit = $this->dateIds($shape, $op, '2028-02-29');
            $this->assertSame($ids, $hit, $op);
            $this->assertCount(count($ids), $hit, $op);
        }
    }

    public function test_invalid_dates_do_not_match_ranges(): void
    {
        $shape = [
            'columns' => ['id', 'field_4'],
            'rows' => [
                ['id' => 'A', 'field_4' => '2028-02-28'],
                ['id' => 'BAD', 'field_4' => '2028-02-30'],
            ],
        ];
        foreach (['2028-02-30', '2028-13-01', '2028-00-01', '2028-02-00'] as $bad) {
            $this->assertSame([], $this->dateIds($shape, '>=', $bad), $bad);
            $this->assertSame([], $this->dateIds([
                'columns' => ['id', 'field_4'],
                'rows' => [['id' => 'X', 'field_4' => $bad]],
            ], '>=', '2028-02-29'), $bad);
        }
        $this->assertSame(['T'], $this->dateIds([
            'columns' => ['id', 'field_4'],
            'rows' => [['id' => 'T', 'field_4' => '2028-02-29 00:00:00']],
        ], '>=', '2028-02-29'));
    }

    public function test_datetime_wall_clock_matches_the_preview_samples(): void
    {
        $shape = [
            'columns' => ['id', 'ordered_at'],
            'rows' => [
                ['id' => 't1', 'ordered_at' => '2026-11-01 09:15:23'],
                ['id' => 't2', 'ordered_at' => '2026-11-01 10:32:08'],
                ['id' => 't3', 'ordered_at' => '2026-11-02 14:06:41'],
                ['id' => 't4', 'ordered_at' => '2026-11-02 16:48:12'],
                ['id' => 't5', 'ordered_at' => '2026-11-03 08:21:55'],
                ['id' => 't6', 'ordered_at' => '2026-11-03 11:09:37'],
                ['id' => 't7', 'ordered_at' => '2026-11-03 13:27:19'],
                ['id' => 't8', 'ordered_at' => '2026-11-03 18:42:03'],
                ['id' => 't9', 'ordered_at' => '2026-11-04 09:03:46'],
                ['id' => 't10', 'ordered_at' => '2026-11-04 10:17:30'],
            ],
        ];
        $ex = new FilterNodeExecutor;
        $this->assertSame(
            ['t2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
            $this->ids($ex, $shape, 'ordered_at', '>', '2026-11-01 09:15:23', 'datetime'),
        );
        $this->assertSame(
            ['t1', 't2', 't3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
            $this->ids($ex, $shape, 'ordered_at', '>=', '2026-11-01 09:15:23', 'datetime'),
        );
        $this->assertSame(['t1', 't2'], $this->ids($ex, $shape, 'ordered_at', '=', '2026-11-01', 'datetime'));
        $this->assertSame(
            ['t3', 't4', 't5', 't6', 't7', 't8', 't9', 't10'],
            $this->ids($ex, $shape, 'ordered_at', '!=', '2026-11-01', 'datetime'),
        );
        $this->assertSame(['t1'], $this->ids($ex, $shape, 'ordered_at', '=', '2026-11-01 09:15:23', 'datetime'));
        foreach (['=', '>', '>=', '<', '<='] as $op) {
            $this->assertSame([], $this->ids($ex, $shape, 'ordered_at', $op, '2026-02-30', 'datetime'), $op);
            $this->assertSame([], $this->ids($ex, $shape, 'ordered_at', $op, '2026-11-01 25:00:00', 'datetime'), $op);
        }
        $this->assertSame([], $this->ids($ex, [
            'columns' => ['id', 'ordered_at'],
            'rows' => [['id' => 'bad', 'ordered_at' => '2026-02-30']],
        ], 'ordered_at', '=', '2026-02-30', 'datetime'));
    }

    public function test_datetime_keeps_string_compare_for_text_and_zoned_values(): void
    {
        $ex = new FilterNodeExecutor;
        $zoned = [
            'columns' => ['id', 'ordered_at'],
            'rows' => [['id' => 'z', 'ordered_at' => '2026-11-01 09:15:23Z']],
        ];
        $this->assertSame(['z'], $this->ids($ex, $zoned, 'ordered_at', '=', '2026-11-01 09:15:23Z', 'datetime'));
        $this->assertSame([], $this->ids($ex, $zoned, 'ordered_at', '>', '2026-11-01', 'datetime'));
        $text = [
            'columns' => ['id', 'note'],
            'rows' => [['id' => 'n', 'note' => '2026-11-01 09:15:23']],
        ];
        $this->assertSame([], $this->ids($ex, $text, 'note', '=', '2026-11-01', 'string'));
        $this->assertSame([], $this->ids($ex, $text, 'note', '>', '2026-11-01 00:00:00', 'string'));
    }

    public function test_build_sql_datetime_day_and_exact_time(): void
    {
        $ex = new FilterNodeExecutor;
        $day = $ex->buildSql([
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [[
                'fieldCode' => 'ordered_at',
                'fieldType' => 'datetime',
                'operator' => '=',
                'value' => '2026-11-01',
            ]],
        ], 'SELECT * FROM t1');
        $this->assertStringContainsString("`ordered_at` = '2026-11-01'", $day);
        $this->assertStringContainsString("`ordered_at` >= '2026-11-01 00:00:00'", $day);
        $this->assertStringContainsString("`ordered_at` < '2026-11-02 00:00:00'", $day);

        $exact = $ex->buildSql([
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [[
                'fieldCode' => 'ordered_at',
                'fieldType' => 'datetime',
                'operator' => '=',
                'value' => '2026-11-01 09:15:23',
            ]],
        ], 'SELECT * FROM t1');
        $this->assertStringContainsString("`ordered_at` = '2026-11-01 09:15:23'", $exact);
        $this->assertStringNotContainsString('00:00:00', $exact);

        $after = $ex->buildSql([
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [[
                'fieldCode' => 'ordered_at',
                'fieldType' => 'datetime',
                'operator' => '>',
                'value' => '2026-11-01 09:15:23',
            ]],
        ], 'SELECT * FROM t1');
        $this->assertStringContainsString("`ordered_at` > '2026-11-01 09:15:23'", $after);
    }

    public function test_blank_values_do_not_match_date_ranges(): void
    {
        $shape = [
            'columns' => ['id', 'field_4'],
            'rows' => [
                ['id' => 'N', 'field_4' => null],
                ['id' => 'E', 'field_4' => ''],
            ],
        ];
        foreach (['>', '>=', '<', '<='] as $op) {
            $this->assertSame([], $this->dateIds($shape, $op, '2028-02-29'), $op);
        }
    }

    public function test_numeric_ranges_and_text_filters_stay_unchanged(): void
    {
        $ex = new FilterNodeExecutor;
        $nums = [
            'columns' => ['id', 'n'],
            'rows' => [
                ['id' => 'a', 'n' => 10],
                ['id' => 'b', 'n' => 2],
                ['id' => 'c', 'n' => 20],
                ['id' => 'z', 'n' => 0],
                ['id' => 'm', 'n' => -1],
            ],
        ];
        $this->assertSame(['a', 'c'], $this->ids($ex, $nums, 'n', '>', 2));
        $this->assertSame(['a', 'c'], $this->ids($ex, $nums, 'n', '>=', 10));
        $this->assertSame(['a', 'b', 'z', 'm'], $this->ids($ex, $nums, 'n', '<', 20));
        $this->assertSame(['z'], $this->ids($ex, $nums, 'n', '=', 0));
        $this->assertSame(['m'], $this->ids($ex, $nums, 'n', '<', 0));

        $text = [
            'columns' => ['id', 'name'],
            'rows' => [
                ['id' => 't1', 'name' => 'alpha'],
                ['id' => 't2', 'name' => 'beta'],
                ['id' => 't3', 'name' => null],
            ],
        ];
        $this->assertSame(['t1'], $this->ids($ex, $text, 'name', '=', 'alpha'));
        $this->assertSame(['t2', 't3'], $this->ids($ex, $text, 'name', '!=', 'alpha'));
        $this->assertSame(['t1'], $this->ids($ex, $text, 'name', 'LIKE', 'lph'));
        $this->assertSame(['t2'], $this->ids($ex, $text, 'name', 'IN', 'beta,gamma'));
        $this->assertSame(['t3'], $this->ids($ex, $text, 'name', 'IS NULL', null));
        $this->assertSame([], $this->ids($ex, $nums, 'n', '>', '2028-02-29'));
    }

    public function test_number_greater_than_abc_throws_and_does_not_build_sql(): void
    {
        $ex = new FilterNodeExecutor;
        $config = [
            'row_filter_conditions' => [[
                'fieldCode' => 'field_3',
                'fieldName' => '数字',
                'fieldType' => 'number',
                'operator' => '>',
                'value' => 'abc',
            ]],
        ];
        $expected = '筛选字段「数字」的「大于」比较值须为数值';
        $this->assertSame($expected, FilterNodeExecutor::numericCompareMessage('数字', '>'));
        try {
            $ex->buildSql($config, 'SELECT 1');
            $this->fail('buildSql must not emit a comparison for abc');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($expected, $e->getMessage());
            $this->assertStringNotContainsString('>', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);
        $ex->applyToShape([
            'columns' => ['id', 'field_3'],
            'rows' => [['id' => 'a', 'field_3' => 4]],
        ], $config);
    }

    public function test_numeric_range_accepts_decimal_zero_and_negative_zero(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['id', 'n'],
            'rows' => [
                ['id' => 'a', 'n' => 12.5],
                ['id' => 'b', 'n' => 0],
                ['id' => 'c', 'n' => -1],
                ['id' => 'd', 'n' => 9],
            ],
        ];
        $this->assertTrue(FilterNodeExecutor::isNumericCompareValue('12.5'));
        $this->assertTrue(FilterNodeExecutor::isNumericCompareValue('-0'));
        $this->assertTrue(FilterNodeExecutor::isNumericCompareValue('0'));
        $this->assertTrue(FilterNodeExecutor::isNumericCompareValue(0));
        $this->assertTrue(FilterNodeExecutor::isNumericCompareValue('9'));
        $this->assertFalse(FilterNodeExecutor::isNumericCompareValue(''));
        $this->assertFalse(FilterNodeExecutor::isNumericCompareValue('   '));
        $this->assertFalse(FilterNodeExecutor::isNumericCompareValue('abc'));
        $this->assertSame(['a'], $this->ids($ex, $shape, 'n', '>=', '12.5', 'number'));
        $this->assertSame(['c'], $this->ids($ex, $shape, 'n', '<', '-0', 'number'));
        $this->assertSame(['b', 'c'], $this->ids($ex, $shape, 'n', '<=', '0', 'integer'));
        $this->assertSame(['a', 'd'], $this->ids($ex, $shape, 'n', '>', '0', 'decimal'));
    }

    public function test_missing_field_type_without_catalog_still_matches_nothing(): void
    {
        $ex = new FilterNodeExecutor;
        $shape = [
            'columns' => ['id', 'n'],
            'rows' => [
                ['id' => 'a', 'n' => 10],
                ['id' => 'b', 'n' => 2],
            ],
        ];
        $this->assertSame([], $this->ids($ex, $shape, 'n', '>', 'abc'));
        $this->assertSame([], $this->ids($ex, $shape, 'n', '>', 'abc', 'string'));
        $this->assertNull(FilterNodeExecutor::numericCompareViolation([
            'fieldCode' => 'n',
            'fieldName' => 'n',
            'operator' => '>',
            'value' => 'abc',
        ], null));
        $this->assertSame([], $this->ids($ex, [
            'columns' => ['id', 'field_4'],
            'rows' => [['id' => 'A', 'field_4' => '2026-11-01']],
        ], 'field_4', '>', 'abc', 'date'));
    }

    public function test_legacy_string_or_missing_type_uses_upstream_number_and_skips_write(): void
    {
        $expected = '筛选字段「数字」的「大于」比较值须为数值';
        $base = [
            'fieldCode' => 'field_3',
            'fieldName' => '数字',
            'operator' => '>',
            'value' => 'abc',
        ];
        foreach ([null, 'string'] as $stored) {
            $condition = $base;
            if ($stored !== null) {
                $condition['fieldType'] = $stored;
            }
            $this->assertSame($expected, FilterNodeExecutor::numericCompareViolation($condition, 'number'));
            $config = ['row_filter_conditions' => [$condition]];
            $provision = new class {
                public int $calls = 0;
                public function ensureForOutputNode(): void
                {
                    $this->calls++;
                }
            };
            $writer = new class {
                public int $calls = 0;
                public function flush(): void
                {
                    $this->calls++;
                }
            };
            try {
                FilterNodeExecutor::rejectOrWrite(
                    $config,
                    static fn (array $row): string => 'number',
                    static function () use ($provision): void {
                        $provision->ensureForOutputNode();
                    },
                    static function () use ($writer): void {
                        $writer->flush();
                    },
                );
                $this->fail('abc must be rejected before provision or flush');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($expected, $e->getMessage());
            }
            $this->assertSame(0, $provision->calls);
            $this->assertSame(0, $writer->calls);
        }
        $this->assertNull(FilterNodeExecutor::numericCompareViolation([
            'fieldCode' => 'field_3',
            'fieldName' => '数字',
            'fieldType' => 'date',
            'operator' => '>',
            'value' => 'abc',
        ], 'number'));

        $materialize = file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowOutputMaterializeService.php');
        $this->assertIsString($materialize);
        $checkAt = strpos($materialize, 'rejectInvalidNumericFilters');
        $buildAt = strpos($materialize, 'buildForOutputNode');
        $ensureAt = strpos($materialize, 'ensureForOutputNode');
        $flushAt = strpos($materialize, 'resultTableWriter->flush');
        $this->assertNotFalse($checkAt);
        $this->assertNotFalse($buildAt);
        $this->assertNotFalse($ensureAt);
        $this->assertNotFalse($flushAt);
        $this->assertLessThan($buildAt, $checkAt);
        $this->assertLessThan($ensureAt, $checkAt);
        $this->assertLessThan($flushAt, $checkAt);
    }

    /**
     * @param  array{columns: list<string>, rows: list<array<string, mixed>>}  $shape
     * @return list<string>
     */
    private function dateIds(array $shape, string $op, string $value): array
    {
        return $this->ids(new FilterNodeExecutor, $shape, 'field_4', $op, $value, 'date');
    }

    /**
     * @param  array{columns: list<string>, rows: list<array<string, mixed>>}  $shape
     * @return list<string>
     */
    private function ids(FilterNodeExecutor $ex, array $shape, string $field, string $op, mixed $value, string $fieldType = ''): array
    {
        $condition = ['fieldCode' => $field, 'operator' => $op, 'value' => $value];
        if ($fieldType !== '') {
            $condition['fieldType'] = $fieldType;
        }
        $out = $ex->applyToShape($shape, [
            'row_filter_logic' => 'AND',
            'row_filter_conditions' => [
                $condition,
            ],
        ]);
        $ids = [];
        foreach ($out['rows'] as $row) {
            $ids[] = (string) $row['id'];
        }

        return $ids;
    }
}
