<?php

namespace Tests\Unit;

use App\Domain\Forms\FormInstanceQueryService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * 算子 → Mongo 条件的翻译语义。
 *
 * 这层是取数器从「前端逐条判定」改成「服务端筛选」后正确性的落点，
 * 直接用反射测纯函数部分，不需要 Mongo 实例。
 */
class FormInstanceQueryConditionTest extends TestCase
{
    private function invoke(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(FormInstanceQueryService::class, $method);
        $ref->setAccessible(true);

        // 这些方法不触碰任何依赖，免去构造真实的租户连接与 Mongo writer
        $instance = (new \ReflectionClass(FormInstanceQueryService::class))->newInstanceWithoutConstructor();

        return $ref->invokeArgs($instance, $args);
    }

    private function condition(string $operator, mixed $value, string $fieldType = 'text'): array
    {
        return $this->invoke('buildSingleCondition', ['root_values.f', $operator, $value, $fieldType]);
    }

    public function test_normalizes_legacy_backend_operator_names(): void
    {
        $this->assertSame('ne', $this->invoke('normalizeOperator', ['neq']));
        $this->assertSame('range', $this->invoke('normalizeOperator', ['between']));
        $this->assertSame('empty', $this->invoke('normalizeOperator', ['is_empty']));
        $this->assertSame('not_empty', $this->invoke('normalizeOperator', ['is_not_empty']));
        // 前端命名原样透传
        $this->assertSame('contains_any', $this->invoke('normalizeOperator', ['contains_any']));
    }

    public function test_empty_covers_missing_null_blank_and_empty_array(): void
    {
        $condition = $this->condition('empty', null);

        $this->assertSame([
            ['root_values.f' => ['$exists' => false]],
            ['root_values.f' => null],
            ['root_values.f' => ''],
            ['root_values.f' => []],
        ], $condition['$or']);
    }

    /**
     * 前端把「字段为空」也算作「不等于某值」为真，服务端必须同口径，
     * 所以用 $nor 对整条 in 条件取反，而不是 $ne（后者会漏掉字段缺失的文档）。
     */
    public function test_ne_negates_whole_in_condition_so_missing_fields_still_match(): void
    {
        $condition = $this->condition('ne', ['A']);

        $this->assertArrayHasKey('$nor', $condition);
        $this->assertCount(1, $condition['$nor']);
        $this->assertArrayHasKey('$or', $condition['$nor'][0]);
    }

    public function test_ne_without_value_yields_no_condition(): void
    {
        $this->assertSame([], $this->condition('ne', []));
    }

    public function test_department_identity_matches_stringified_id_and_keeps_name_as_fallback(): void
    {
        $condition = $this->condition('in', ['42', 7], 'department');

        $this->assertSame(
            ['42', '7'],
            $condition['$expr']['$gt'][0]['$size']['$setIntersection'][1],
        );
        $this->assertSame(0, $condition['$expr']['$gt'][1]);

        $one = $this->invoke('identityKeysOfOneExpr', ['$$raw']);
        $objectKeys = $one['$let']['in']['$filter']['input']['$cond'][1];
        $this->assertSame('$$one.id', $objectKeys[0]['$convert']['input']);
        $this->assertSame('$$one.name', $objectKeys[1]['$convert']['input']);
        $this->assertSame('string', $objectKeys[0]['$convert']['to']);
    }

    public function test_department_contains_all_requires_every_identity_token(): void
    {
        $condition = $this->condition('contains_all', ['1', '2'], 'department');

        $this->assertSame(['1', '2'], $condition['$expr']['$setIsSubset'][0]);
        $this->assertSame([], $this->condition('contains_any', ['', '  '], 'member'));
    }

    public function test_department_ne_negates_the_identity_condition(): void
    {
        $condition = $this->condition('ne', ['9'], 'department');

        $this->assertArrayHasKey('$expr', $condition['$nor'][0]);
        $this->assertArrayNotHasKey('$or', $condition['$nor'][0]);
    }

    public function test_eq_matches_scalar_array_element_and_normalized_string(): void
    {
        $condition = $this->condition('eq', ['A']);

        $branches = $condition['$or'];
        $this->assertSame(['root_values.f' => ['$in' => ['A']]], $branches[0]);
        $this->assertSame(['root_values.f' => ['$elemMatch' => ['$in' => ['A']]]], $branches[1]);
        $this->assertArrayHasKey('$expr', $branches[2]);
    }

    public function test_contains_all_requires_every_value_but_contains_any_requires_one(): void
    {
        $all = $this->condition('contains_all', ['x', 'y']);
        $any = $this->condition('contains_any', ['x', 'y']);

        $this->assertArrayHasKey('$and', $all);
        $this->assertCount(2, $all['$and']);
        $this->assertArrayHasKey('$or', $any);
        $this->assertCount(2, $any['$or']);
    }

    public function test_set_operators_drop_blank_values(): void
    {
        $this->assertSame([], $this->condition('contains_any', ['', '  ']));
    }

    /**
     * 逗号串形态的多值字段要按整段 token 比：前端 contains_any 是 token 相等，
     * 裸子串会让「包含 a」误命中 abc。
     */
    public function test_set_operator_matches_whole_token_in_comma_joined_values(): void
    {
        $condition = $this->condition('contains_any', ['a']);

        $regex = $condition['$or'][2]['$expr']['$regexMatch']['regex'];
        $this->assertSame('(^|,\s*)a(\s*,|$)', $regex);
    }

    /**
     * 数组归一化的分隔符必须与前端 normalizeCompareValue 的 join(', ') 一致，
     * 否则同一多值字段在服务端与客户端求值时 contains / eq 结果会不同。
     */
    public function test_array_normalization_uses_same_separator_as_frontend(): void
    {
        $expr = $this->invoke('normalizedFieldExpr', ['root_values.f']);

        $this->assertSame(', ', $expr['$let']['in']['$cond'][1]['$reduce']['in']['$cond'][2]['$concat'][1]);
    }

    /**
     * 转字符串一律走 $convert 并带 onError。
     *
     * 用 $toString 的话，成员、部门、附件这类存对象的字段一旦进入比较或关键词搜索，
     * Mongo 会抛「Unsupported conversion from object to string」，整条聚合失败成 500，
     * 而不是「这列匹配不上」。关键词搜索的列范围就包含这些字段，所以必须兜住。
     */
    public function test_string_conversion_never_throws_on_object_values(): void
    {
        $expr = $this->invoke('toStringExpr', ['$$raw']);

        $branches = $expr['$let']['in']['$cond'];
        // 对象取 name，其余原样转换；两条都带 onError/onNull，转不动即空串
        $this->assertSame('$$one.name', $branches[1]['$convert']['input']);
        $this->assertSame('', $branches[1]['$convert']['onError']);
        $this->assertSame('', $branches[1]['$convert']['onNull']);
        $this->assertSame('$$one', $branches[2]['$convert']['input']);
        $this->assertSame('', $branches[2]['$convert']['onError']);
        $this->assertSame('', $branches[2]['$convert']['onNull']);

        // 归一化表达式里不允许残留裸 $toString
        $normalized = $this->invoke('normalizedFieldExpr', ['root_values.f']);
        $this->assertStringNotContainsString('$toString', json_encode($normalized, JSON_UNESCAPED_SLASHES));
    }

    /**
     * 成员与部门列在列表里展示的是 name，搜索取的必须是同一个值，
     * 否则「页面上看到小王、搜小王搜不到」。
     */
    public function test_object_values_compare_by_name_like_the_table_cell(): void
    {
        $expr = $this->invoke('toStringExpr', ['$$this']);

        $this->assertSame(['$type' => '$$one'], $expr['$let']['in']['$cond'][0]['$eq'][0]);
        $this->assertSame('object', $expr['$let']['in']['$cond'][0]['$eq'][1]);
        $this->assertSame('$$this', $expr['$let']['vars']['one']);
    }

    public function test_numeric_compare_uses_native_number_not_string(): void
    {
        $condition = $this->condition('gt', ['9'], 'number');

        $this->assertSame(['root_values.f' => ['$gt' => 9.0]], $condition);
    }

    /**
     * 数字算子必须走数值比较，否则 '10' > '9' 按字符串是假。
     */
    public function test_numeric_range_produces_two_sided_numeric_bounds(): void
    {
        $condition = $this->condition('range', ['1', '10'], 'number');

        $this->assertSame([
            ['root_values.f' => ['$gte' => 1.0]],
            ['root_values.f' => ['$lte' => 10.0]],
        ], $condition['$and']);
    }

    public function test_range_with_single_bound_keeps_that_side_only(): void
    {
        $condition = $this->condition('range', ['5', ''], 'number');

        $this->assertSame(['root_values.f' => ['$gte' => 5.0]], $condition);
    }

    public function test_range_without_any_bound_yields_no_condition(): void
    {
        $this->assertSame([], $this->condition('range', ['', ''], 'number'));
    }

    public function test_date_range_field_matches_when_intervals_overlap(): void
    {
        $condition = $this->condition('range', ['2028-02-29', '2028-02-29'], 'date_range');

        $parts = $condition['$expr']['$and'];
        $this->assertCount(2, $parts);

        // 记录结束 >= 搜索开始：取数组最后一个值
        $startBound = $parts[0]['$and'];
        $this->assertSame(
            ['$arrayElemAt' => ['$root_values.f', -1]],
            $startBound[0]['$ne'][0]['$convert']['input']['$cond'][1]
        );
        $this->assertNull($startBound[0]['$ne'][1]);
        $this->assertArrayHasKey('$gte', $startBound[1]);
        $this->assertSame(strtotime('2028-02-29') * 1000, $startBound[1]['$gte'][1]['$toDate']);

        // 记录开始 <= 搜索结束：取数组第一个值
        $endBound = $parts[1]['$and'];
        $this->assertSame(
            ['$arrayElemAt' => ['$root_values.f', 0]],
            $endBound[1]['$lte'][0]['$convert']['input']['$cond'][1]
        );
        $this->assertNull($endBound[1]['$lte'][0]['$convert']['onError']);
    }

    public function test_date_range_field_with_single_bound_keeps_that_side_only(): void
    {
        $onlyEnd = $this->condition('range', ['', '2028-02-27'], 'date_range');

        $bound = $onlyEnd['$expr']['$and'];
        // 只填结束：必须先排除转不动的开始值，否则 null <= 日期 会把它放进来
        $this->assertArrayHasKey('$ne', $bound[0]);
        $this->assertArrayHasKey('$lte', $bound[1]);
        $this->assertSame(
            ['$arrayElemAt' => ['$root_values.f', 0]],
            $bound[1]['$lte'][0]['$convert']['input']['$cond'][1]
        );
    }

    public function test_date_range_field_rejects_unparseable_bound(): void
    {
        $this->assertSame(
            ['$expr' => ['$literal' => false]],
            $this->condition('range', ['不是日期', ''], 'date_range')
        );
        $this->assertSame([], $this->condition('range', ['', ''], 'date_range'));
    }

    public function test_date_compare_converts_both_sides_to_date(): void
    {
        $condition = $this->condition('gte', ['2026-01-01'], 'date_time');

        $expr = $condition['$expr']['$gte'];
        $this->assertSame('date', $expr[0]['$convert']['to']);
        $this->assertArrayHasKey('$toDate', $expr[1]);
    }

    /**
     * 文本字段不该被硬塞进日期转换：前端算子矩阵不给文本比较算子，
     * 但脏配置若送进来，应退化成字符串比较而不是得出莫名其妙的日期结果。
     */
    public function test_text_compare_stays_string_and_avoids_date_conversion(): void
    {
        $condition = $this->condition('gte', ['abc'], 'text');

        $expr = $condition['$expr']['$gte'];
        $this->assertArrayNotHasKey('$convert', $expr[0]);
        $this->assertSame('abc', $expr[1]);
    }

    public function test_contains_and_not_contains_are_regex_negations_of_each_other(): void
    {
        $contains = $this->condition('contains', ['a']);
        $notContains = $this->condition('not_contains', ['a']);

        $this->assertArrayHasKey('$regexMatch', $contains['$expr']);
        $this->assertArrayHasKey('$not', $notContains['$expr']);
    }

    public function test_regex_input_is_escaped_so_metacharacters_are_literal(): void
    {
        $condition = $this->condition('contains', ['a.b*c']);

        $this->assertSame('a\.b\*c', $condition['$expr']['$regexMatch']['regex']);
    }

    public function test_over_long_regex_input_is_dropped_instead_of_built(): void
    {
        $this->assertSame([], $this->condition('contains', [str_repeat('x', 129)]));
    }

    public function test_unknown_operator_yields_no_condition(): void
    {
        $this->assertSame([], $this->condition('sideways', ['a']));
    }

    /**
     * 权限映射必须与 FormInstanceService::applyCreatedByAccessFilter 一一对应。
     */
    public function test_access_match_mirrors_created_by_filter_semantics(): void
    {
        // 未强制 / 无该键：不限制
        $this->assertSame([], $this->invoke('buildAccessMatch', [null]));
        $this->assertSame([], $this->invoke('buildAccessMatch', [['can_read' => true]]));

        // manage_all（null）：不限制
        $this->assertSame([], $this->invoke('buildAccessMatch', [['created_by_user_ids' => null]]));

        // 空集合：强制空结果
        $this->assertFalse($this->invoke('buildAccessMatch', [['created_by_user_ids' => []]]));

        // 全是非法 id 也等于空集合，不能退化成不限制
        $this->assertFalse($this->invoke('buildAccessMatch', [['created_by_user_ids' => [0, -3]]]));

        // 有效集合：按 $in 限制并去重
        $this->assertSame(
            ['created_by' => ['$in' => [7, 9]]],
            $this->invoke('buildAccessMatch', [['created_by_user_ids' => [7, 9, 7]]])
        );
    }

    public function test_keyword_condition_ors_across_fields_and_needs_both_sides(): void
    {
        $this->assertSame([], $this->invoke('buildKeywordCondition', ['', ['a']]));
        $this->assertSame([], $this->invoke('buildKeywordCondition', ['x', []]));

        $single = $this->invoke('buildKeywordCondition', ['x', ['a']]);
        $this->assertArrayHasKey('$expr', $single);

        $multi = $this->invoke('buildKeywordCondition', ['x', ['a', 'b']]);
        $this->assertCount(2, $multi['$or']);
    }

    /**
     * 客户端搜索的是整张展示表（含子表单元格）。改成服务端后子表命中以实例 id 集合
     * 并入同一个 $or，否则子表列会悄悄搜不到。
     */
    public function test_keyword_condition_includes_subform_hits_as_an_or_branch(): void
    {
        $hit = '507f1f77bcf86cd799439011';

        $onlySubform = $this->invoke('buildKeywordCondition', ['x', [], [$hit]]);
        $this->assertArrayHasKey('_id', $onlySubform);

        $both = $this->invoke('buildKeywordCondition', ['x', ['a'], [$hit]]);
        $this->assertCount(2, $both['$or']);
        $this->assertArrayHasKey('_id', $both['$or'][1]);
    }

    public function test_root_keys_reject_dotted_paths_reserved_for_subforms(): void
    {
        $this->assertSame(['a', 'b'], $this->invoke('normalizeRootKeys', [['a', ' b ', 'c.d', '']]));
    }

    public function test_subform_specs_drop_incomplete_and_duplicate_entries(): void
    {
        $specs = $this->invoke('normalizeSubformSpecs', [[
            ['container_code' => 'lines', 'container_field_id' => 'sf1', 'value_keys' => ['price']],
            // 重复容器编码：保留首个
            ['container_code' => 'lines', 'container_field_id' => 'sf2', 'value_keys' => ['qty']],
            // 缺 container_field_id
            ['container_code' => 'other', 'value_keys' => ['x']],
            // value_keys 为空
            ['container_code' => 'third', 'container_field_id' => 'sf3', 'value_keys' => []],
        ]]);

        $this->assertCount(1, $specs);
        $this->assertSame('sf1', $specs[0]['container_field_id']);
    }

    public function test_default_sort_is_newest_first_by_object_id(): void
    {
        $stages = $this->invoke('buildSortStages', ['', 'asc', []]);

        $this->assertSame([['$sort' => ['_id' => -1]]], $stages);
    }

    /**
     * 排序必须带 _id 兜底，否则等值行在分页间顺序不稳定，会出现跨页重复或漏行。
     */
    public function test_field_sort_appends_object_id_tiebreaker(): void
    {
        $numeric = $this->invoke('buildSortStages', ['qty', 'desc', ['qty' => 'number']]);
        $this->assertCount(4, $numeric);
        $this->assertSame(['__sort_empty' => 1, '__sort_key' => -1, '_id' => 1], $numeric[2]['$sort']);

        $text = $this->invoke('buildSortStages', ['name', 'asc', []]);
        $this->assertCount(4, $text);
        $this->assertSame(['__sort_empty' => 1, '__sort_key' => 1, '_id' => 1], $text[2]['$sort']);
        $this->assertSame(['__sort_key' => 0, '__sort_empty' => 0], $text[3]['$project']);
    }

    /**
     * 空值恒排最后：升序和降序都先按「是否为空」升序，空值组固定在后，不随方向翻转。
     */
    public function test_field_sort_keeps_empty_values_last_in_both_directions(): void
    {
        foreach (['asc', 'desc'] as $order) {
            foreach ([['qty', ['qty' => 'number']], ['name', []]] as [$field, $types]) {
                $stages = $this->invoke('buildSortStages', [$field, $order, $types]);

                $this->assertSame([
                    '$cond' => [
                        ['$in' => [['$ifNull' => ['$__sort_key', null]], [null, '']]],
                        1,
                        0,
                    ],
                ], $stages[1]['$addFields']['__sort_empty']);
                $this->assertSame(1, $stages[2]['$sort']['__sort_empty']);
                $this->assertSame('__sort_empty', array_key_first($stages[2]['$sort']));
            }
        }
    }

    /**
     * 数字字段混存数值与数字字符串，必须转 double 再排，否则 "100" 会排在 "20" 前面。
     */
    public function test_numeric_sort_converts_stored_strings_to_double(): void
    {
        $stages = $this->invoke('buildSortStages', ['qty', 'asc', ['qty' => 'number']]);

        $this->assertSame([
            '$convert' => ['input' => '$root_values.qty', 'to' => 'double', 'onError' => null, 'onNull' => null],
        ], $stages[0]['$addFields']['__sort_key']);
        $this->assertSame(['__sort_key' => 0, '__sort_empty' => 0], $stages[3]['$project']);
    }

    public function test_status_counts_are_keyed_by_status_and_cast_to_int(): void
    {
        $counts = $this->invoke('buildStatusCounts', [[
            ['_id' => 'submitted', 'n' => 12],
            ['_id' => 'draft', 'n' => '3'],
            // 状态为空的分桶丢掉：页签按状态取值，空键无处可归
            ['_id' => '', 'n' => 5],
            ['_id' => null, 'n' => 7],
            'not-an-array',
        ]]);

        $this->assertSame(['submitted' => 12, 'draft' => 3], $counts);
    }

    /**
     * index_id / created_at / updated_at 只存在于 MySQL 索引表，本服务在 Mongo 上分页拿不到，
     * 由 attachIndexFields 事后补齐。这里钉住「补齐之前也必须有键」：
     * 索引表尚未建出时调用方拿到的是空值，而不是缺键导致的解析报错。
     */
    public function test_items_carry_index_and_subform_keys_before_enrichment(): void
    {
        [$items, $instanceIds] = $this->invoke('buildItems', [
            [['_id' => '661f2e3d1d4b8b7a3f6d0c11', 'status' => 'draft', 'root_values' => ['code' => 'A1']]],
            ['code'],
            7,
        ]);

        $this->assertCount(1, $items);
        $this->assertSame(0, $items[0]['index_id']);
        $this->assertNull($items[0]['created_at']);
        $this->assertNull($items[0]['updated_at']);
        $this->assertSame([], $items[0]['subforms']);
        $this->assertSame(['code' => 'A1'], $items[0]['root_values']);
        // definition_id 缺失时回落到入参，形状与 listInstances 对齐
        $this->assertSame(7, $items[0]['definition_id']);
        $this->assertSame(['661f2e3d1d4b8b7a3f6d0c11'], $instanceIds);
    }

    public function test_percent_contains_matches_display_text_and_leaves_other_fields_unchanged(): void
    {
        $percent = $this->invoke('buildSingleCondition', [
            'root_values.field_9',
            'contains',
            ['50%'],
            'number',
            ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
        ]);
        $encoded = json_encode($percent, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('"$round"', $encoded);
        $this->assertSame('50%', $percent['$expr']['$regexMatch']['regex']);
        $this->assertStringContainsString('%', $encoded);

        $plainNumber = $this->condition('contains', ['0.5'], 'number');
        $plainEncoded = json_encode($plainNumber, JSON_UNESCAPED_UNICODE);
        $this->assertIsString($plainEncoded);
        $this->assertStringNotContainsString('"$regexFind"', $plainEncoded);
        $this->assertSame('0\.5', $plainNumber['$expr']['$regexMatch']['regex']);

        $compared = $this->invoke('buildSingleCondition', [
            'root_values.field_9',
            'gt',
            ['0.5'],
            'number',
            ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
        ]);
        $this->assertSame(['root_values.field_9' => ['$gt' => 0.5]], $compared);

        $escaped = $this->invoke('buildSingleCondition', [
            'root_values.field_9',
            'contains',
            ['50.00%'],
            'number',
            ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 2],
        ]);
        $this->assertSame('50\.00%', $escaped['$expr']['$regexMatch']['regex']);
    }

    public function test_percent_not_contains_negates_the_same_display_expression(): void
    {
        $condition = $this->invoke('buildSingleCondition', [
            'root_values.field_9',
            'not_contains',
            ['13'],
            'number',
            ['formatType' => 'percent', 'decimalEnabled' => true, 'precision' => 0],
        ]);

        $this->assertArrayHasKey('$not', $condition['$expr']);
        $this->assertSame('13', $condition['$expr']['$not'][0]['$regexMatch']['regex']);
    }

    public function test_percent_contains_is_applied_with_other_filters_before_any_paging_stage(): void
    {
        $match = $this->invoke('buildConditionMatch', [[
            'dbName' => 'unused',
            'systemId' => 1,
            'filters' => [
                ['fieldId' => 'field_9', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['50']],
                ['fieldId' => 'name', 'operator' => 'contains', 'value' => ['张']],
            ],
            'matchMode' => 'all',
            'fieldTypes' => ['field_9' => 'number', 'name' => 'input_text'],
            'subformSpecs' => [],
            'keyword' => '',
            'keywordFieldIds' => [],
            'percentDisplays' => [
                'field_9' => ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
            ],
        ]]);

        $this->assertArrayHasKey('$and', $match);
        $this->assertCount(2, $match['$and']);
        $this->assertSame('50', $match['$and'][0]['$expr']['$regexMatch']['regex']);
        $this->assertSame('张', $match['$and'][1]['$expr']['$regexMatch']['regex']);

        $any = $this->invoke('buildConditionMatch', [[
            'dbName' => 'unused',
            'systemId' => 1,
            'filters' => [
                ['fieldId' => 'field_9', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['5']],
                ['fieldId' => 'name', 'operator' => 'eq', 'value' => ['甲']],
            ],
            'matchMode' => 'any',
            'fieldTypes' => ['field_9' => 'number', 'name' => 'input_text'],
            'subformSpecs' => [],
            'keyword' => '',
            'keywordFieldIds' => [],
            'percentDisplays' => [
                'field_9' => ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
            ],
        ]]);
        $this->assertArrayHasKey('$or', $any);
    }

    public function test_loaded_non_percent_field_stays_on_raw_contains(): void
    {
        $displays = $this->displaysFromSchema([
            'fieldSchema' => [[
                'type' => 'number',
                'code' => 'qty',
                'specialSettings' => ['numberFormat' => 'number'],
            ]],
        ], [['fieldId' => 'qty', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['50']]]);

        $this->assertSame([], $displays);

        $emptySchema = $this->displaysFromSchema([
            'fieldSchema' => [],
        ], [['fieldId' => 'qty', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['50']]]);
        $this->assertSame([], $emptySchema);
    }

    public function test_loaded_percent_field_uses_its_display_settings(): void
    {
        $displays = $this->displaysFromSchema([
            'fieldSchema' => [[
                'type' => 'number',
                'code' => 'field_9',
                'specialSettings' => ['numberFormat' => 'percent'],
            ]],
        ], [['fieldId' => 'field_9', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['50']]]);

        $this->assertSame([
            'field_9' => ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
        ], $displays);
    }

    public function test_comparison_filters_do_not_read_schema(): void
    {
        $writer = new PercentSchemaReader;
        $writer->error = new \RuntimeException('schema must not be read');
        $displays = $this->displaysFromSchema(null, [
            ['fieldId' => 'field_9', 'operator' => 'gt', 'value' => ['1']],
        ], $writer);

        $this->assertSame([], $displays);
        $this->assertSame(0, $writer->reads);
    }

    public function test_schema_read_failure_is_an_explicit_error(): void
    {
        $filters = [['fieldId' => 'field_9', 'match_target' => 'display', 'operator' => 'contains', 'value' => ['50']]];

        $missingId = new \stdClass;
        $missingId->mongo_object_id = '';
        try {
            $this->displaysFromSchema(['fieldSchema' => []], $filters, definition: $missingId);
            $this->fail('missing mongo id returned a result');
        } catch (\RuntimeException $e) {
            $this->assertSame('definition missing mongo_object_id', $e->getMessage());
        }

        try {
            $this->displaysFromSchema(null, $filters);
            $this->fail('missing schema returned a result');
        } catch (\RuntimeException $e) {
            $this->assertSame('schema not found', $e->getMessage());
        }

        try {
            $this->displaysFromSchema(['title' => 'only'], $filters);
            $this->fail('schema without fieldSchema returned a result');
        } catch (\RuntimeException $e) {
            $this->assertSame('schema fieldSchema must be an array', $e->getMessage());
        }

        $writer = new PercentSchemaReader;
        $driverMessage = 'connection refused mongodb://root:secret@mongodb:27017/company_1';
        $writer->error = new \RuntimeException($driverMessage);
        try {
            $this->displaysFromSchema(null, $filters, $writer);
            $this->fail('connection failure returned a result');
        } catch (\RuntimeException $e) {
            $this->assertSame('percent display schema unavailable', $e->getMessage());
            $this->assertNotNull($e->getPrevious());
            $this->assertSame($driverMessage, $e->getPrevious()->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertStringNotContainsString('mongodb://', $e->getMessage());
        }
    }



    public function test_subform_filters_preserve_per_condition_match_target(): void
    {
        $groups = $this->invoke('groupSubformFilters', [[
            ['fieldId' => 'lines.field_9', 'operator' => 'contains', 'value' => ['0.5']],
            ['fieldId' => 'lines.field_9', 'operator' => 'contains', 'value' => ['50'], 'match_target' => 'display'],
        ], [['container_code' => 'lines', 'container_field_id' => 'sf_lines', 'value_keys' => ['field_9']]]]);
        $this->assertSame('raw', $groups[0]['filters'][0]['match_target']);
        $this->assertSame('display', $groups[0]['filters'][1]['match_target']);
    }

    public function test_legacy_and_explicit_raw_contains_do_not_read_schema(): void
    {
        $writer = new PercentSchemaReader;
        $writer->error = new \RuntimeException('schema must not be read');
        foreach (['contains', 'not_contains'] as $operator) {
            foreach ([null, 'raw'] as $target) {
                $filter = ['fieldId' => 'field_9', 'operator' => $operator, 'value' => ['0.5']];
                if ($target !== null) {
                    $filter['match_target'] = $target;
                }
                $this->assertSame([], $this->displaysFromSchema(null, [$filter], $writer));
            }
        }
        $this->assertSame(0, $writer->reads);
    }

    public function test_raw_and_display_filters_on_same_percent_field_keep_separate_semantics(): void
    {
        $base = [
            'dbName' => 'unused', 'systemId' => 1, 'matchMode' => 'all',
            'fieldTypes' => ['field_9' => 'number'], 'subformSpecs' => [],
            'keyword' => '', 'keywordFieldIds' => [],
            'percentDisplays' => [
                'field_9' => ['formatType' => 'percent', 'decimalEnabled' => false, 'precision' => 0],
            ],
        ];
        foreach (['contains', 'not_contains'] as $operator) {
            $match = $this->invoke('buildConditionMatch', [array_merge($base, [
                'filters' => [
                    ['fieldId' => 'field_9', 'operator' => $operator, 'value' => ['0.5']],
                    ['fieldId' => 'field_9', 'operator' => $operator, 'value' => ['50'], 'match_target' => 'display'],
                ],
            ])]);
            $raw = json_encode($match['$and'][0]);
            $display = json_encode($match['$and'][1]);
            $this->assertStringNotContainsString('"$regexFind"', $raw);
            $this->assertStringContainsString('"$regexFind"', $display);
        }
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @param  list<array<string, mixed>>  $filters
     * @return array<string, array{formatType: string, decimalEnabled: bool, precision: int}>
     */
    private function displaysFromSchema(?array $schema, array $filters, ?PercentSchemaReader $writer = null, ?object $definition = null): array
    {
        $writer ??= new PercentSchemaReader;
        if ($schema !== null) {
            $writer->document = ['schema' => $schema];
        }
        $definition ??= (object) ['mongo_object_id' => '661f2e3d1d4b8b7a3f6d0c11'];

        $service = (new \ReflectionClass(FormInstanceQueryService::class))->newInstanceWithoutConstructor();
        $writerProp = new ReflectionProperty(FormInstanceQueryService::class, 'mongoWriter');
        $writerProp->setValue($service, $writer);
        $namesProp = new ReflectionProperty(FormInstanceQueryService::class, 'appObjectNames');
        $namesProp->setValue($service, new PercentSchemaNames);

        return $this->invokeOn($service, 'percentDisplaysForFilters', ['tenant_db', 9, $definition, $filters]);
    }

    private function invokeOn(object $instance, string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(FormInstanceQueryService::class, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($instance, $args);
    }
}

class PercentSchemaReader extends TenantMongoWriter
{
    public int $reads = 0;

    public ?array $document = null;

    public ?\Throwable $error = null;

    public function __construct() {}

    public function findOneById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        $this->reads++;
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->document;
    }
}

class PercentSchemaNames extends AppObjectNames
{
    public function mongoFormSchemas(int $appId): string
    {
        return 'form_designer_schemas';
    }
}
