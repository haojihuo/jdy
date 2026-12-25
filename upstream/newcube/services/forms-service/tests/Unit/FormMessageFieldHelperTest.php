<?php

namespace Tests\Unit;

use App\Domain\Forms\MessagePush\FormMessageFieldHelper;
use PHPUnit\Framework\TestCase;

class FormMessageFieldHelperTest extends TestCase
{
    private FormMessageFieldHelper $helper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->helper = new FormMessageFieldHelper;
    }

    public function test_fixed_submitter_matches_only_exact_platform_user_id(): void
    {
        $fields = $this->helper->withFixedFilterFieldValues([], ['created_by' => 216]);
        $condition = ['fieldKey' => '__fixed:created_by', 'memberIds' => ['216'], 'value' => ''];
        $this->assertTrue($this->helper->matchCondition($condition + ['operator' => 'eq'], $fields));
        $this->assertTrue($this->helper->matchCondition($condition + ['operator' => 'in'], $fields));
        $this->assertFalse($this->helper->matchCondition(
            ['fieldKey' => '__fixed:created_by', 'memberIds' => ['21'], 'operator' => 'eq'], $fields
        ));
        $this->assertTrue($this->helper->matchCondition(
            ['fieldKey' => '__fixed:created_by', 'memberIds' => ['21'], 'operator' => 'ne'], $fields
        ));
        $this->assertFalse($this->helper->matchCondition($condition + ['operator' => 'not_in'], $fields));
    }

    public function test_fixed_submitter_does_not_override_other_filter_conditions(): void
    {
        $task = [
            'conditiontype' => 'condition',
            'condition' => ['conditions' => [
                ['fieldKey' => '__fixed:created_by', 'operator' => 'eq', 'memberIds' => ['216']],
                ['fieldKey' => '__fixed:updated_at', 'operator' => 'eq', 'value' => '2026-11-07'],
            ]],
        ];
        $matching = $this->helper->withFixedFilterFieldValues([], [
            'created_by' => 216, 'updated_at' => '2026-11-07 15:00:00',
        ]);
        $otherDay = $this->helper->withFixedFilterFieldValues([], [
            'created_by' => 216, 'updated_at' => '2026-11-08 09:00:00',
        ]);

        $this->assertTrue($this->helper->conditionsMatched($task, $matching));
        $this->assertFalse($this->helper->conditionsMatched($task, $otherDay));
    }

    public function test_stringify_member_object_uses_user_id(): void
    {
        $this->assertSame('12', $this->helper->stringify(['user_id' => 12, 'name' => '张三']));
        $this->assertSame('12,15', $this->helper->stringify([
            ['id' => 12],
            ['user_id' => 15, 'name' => '李四'],
        ]));
    }

    public function test_replace_content_uses_field_id_not_label(): void
    {
        $out = $this->helper->replaceContent(
            '出库日：{{fld_date}}，系统：{{系统名称}}',
            ['fld_date' => '2026-09-20', '出库日期' => '不该用这个'],
            ['system' => '仓储', 'form' => '出库单']
        );

        $this->assertSame('出库日：2026-09-20，系统：仓储', $out);
    }

    public function test_replace_content_formats_only_date_range_as_start_and_end(): void
    {
        $fields = $this->helper->withFieldAliases([
            'range_code' => ['2026-11-06', '2026-11-13'],
            'choices' => ['甲', '乙'],
        ], [
            ['id' => 'field_range', 'code' => 'range_code', 'label' => '日期范围', 'type' => 'date_range'],
            ['id' => 'field_choices', 'code' => 'choices', 'type' => 'checkbox'],
        ]);

        $this->assertSame(
            '日期范围：2026-11-06 - 2026-11-13，其他：甲、乙',
            $this->helper->replaceContent(
                '日期范围：{{field_range}}，其他：{{field_choices}}',
                $fields,
                [],
                [
                    ['id' => 'field_range', 'code' => 'range_code', 'type' => 'date_range'],
                    ['id' => 'field_choices', 'code' => 'choices', 'type' => 'checkbox'],
                ]
            )
        );
        // 算人和筛选仍使用原值，不改变数组字段的通用序列化。
        $this->assertSame('2026-11-06,2026-11-13', $this->helper->fieldRaw($fields, 'field_range'));
    }

    public function test_date_changed_compares_configured_field(): void
    {
        $task = ['datefield' => 'fld_date'];
        $this->assertTrue($this->helper->dateChanged(
            $task,
            ['fld_date' => '2026-09-01'],
            ['fld_date' => '2026-09-20']
        ));
        $this->assertFalse($this->helper->dateChanged(
            $task,
            ['fld_date' => '2026-09-20'],
            ['fld_date' => '2026-09-20']
        ));
    }

    public function test_compute_fire_date_value_uses_current_before_after(): void
    {
        $fields = ['fld_date' => '2026-09-21 10:00:00'];
        $this->assertSame(
            '2026-09-21 10:00:00',
            $this->helper->computeFireDateValue(
                ['datefield' => 'fld_date', 'compare' => 'current'],
                $fields
            )
        );
        $this->assertSame(
            '2026-09-21 09:55:00',
            $this->helper->computeFireDateValue(
                ['datefield' => 'fld_date', 'compare' => 'before', 'comparenum' => '5', 'comparerate' => 'minute'],
                $fields
            )
        );
        $this->assertSame(
            '2026-09-22 10:00:00',
            $this->helper->computeFireDateValue(
                ['datefield' => 'fld_date', 'compare' => 'after', 'comparenum' => '1', 'comparerate' => 'day'],
                $fields
            )
        );
    }

    public function test_date_value_resolves_field_id_when_root_keyed_by_code(): void
    {
        $schema = [[
            'id' => 'field_abc',
            'code' => 'task_time',
            'label' => '任务时间时分',
            'type' => 'date_time',
        ]];
        $this->assertSame(
            '2026-09-21 15:25:00',
            $this->helper->dateValue(
                ['datefield' => 'field_abc'],
                ['task_time' => '2026-09-21 15:25'],
                [],
                $schema
            )
        );
        $this->assertSame(
            '2026-09-21 15:25:00',
            $this->helper->dateValue(
                [],
                ['task_time' => '2026-09-21 15:25'],
                ['businessTimeFieldKey' => 'field_abc'],
                $schema
            )
        );
    }

    /** jdy2：字段只有日期、没有时分，提醒在当天早上 9 点；公式算的和手工选的一样；带时分的字段不变 */
    public function test_day_only_fields_remind_at_nine_in_the_morning(): void
    {
        $value = fn (string $format, mixed $v): string => $this->helper->dateValue(['datefield' => 'f1'], ['due' => $v], [], [self::dateField($format)]);
        $fire = fn (string $day, string $mode, string $num, string $unit, string $format = 'YYYY-MM-DD'): string => $this->helper->computeFireDateValue(
            ['datefield' => 'f1', 'compare' => $mode, 'comparenum' => $num, 'comparerate' => $unit], ['due' => $day], [], [self::dateField($format)]
        );
        foreach (['Asia/Shanghai', 'UTC', 'America/New_York'] as $tz) {
            $old = date_default_timezone_get();
            date_default_timezone_set($tz);
            try {
                foreach (['YYYY-MM-DD', ''] as $day) {
                    foreach (['2027-01-18', '2027-01-18 08:00:00', '2027-01-18 08:00', ['value' => '2027-01-18']] as $v) {
                        $this->assertSame('2027-01-18 09:00:00', $value($day, $v), $tz);
                    }
                }
                $this->assertSame('2027-01-18 09:00:00', $value('YYYY-MM-DD', '2027-01-18 09:30:00'), $tz);
                $this->assertSame('2027-01-18 09:30:00', $value('', '2027-01-18 09:30:00'), $tz);
                $this->assertSame('2027-01-01 09:00:00', $value('YYYY-MM', '2027-01'), $tz);
                foreach (['YYYY-MM-DD HH:mm', 'YYYY-MM-DD HH:mm:ss'] as $timed) {
                    $this->assertSame('2027-01-18 09:30:00', $value($timed, '2027-01-18 09:30'), $tz);
                    $this->assertSame('2027-01-18 08:00:00', $value($timed, '2027-01-18 08:00:00'), $tz);
                    $this->assertSame('2027-01-18 00:00:00', $value($timed, '2027-01-18 00:00:00'), $tz);
                    $this->assertSame('2027-01-18 00:00:00', $value($timed, '2027-01-18'), $tz);
                }
                $this->assertSame('', $value('YYYY-MM-DD', ''), $tz);
                foreach (['', ' 08:00:00'] as $tail) {
                    // 提前、推后几天的在那天 9 点；跨月、跨年、闰年
                    $this->assertSame('2027-01-15 09:00:00', $fire('2027-01-18'.$tail, 'before', '3', 'day'), $tz);
                    $this->assertSame('2027-02-27 09:00:00', $fire('2027-03-02'.$tail, 'before', '3', 'day'), $tz);
                    $this->assertSame('2028-02-29 09:00:00', $fire('2028-03-02'.$tail, 'before', '2', '天'), $tz);
                    $this->assertSame('2026-12-31 09:00:00', $fire('2027-01-01'.$tail, 'before', '1', 'day'), $tz);
                    $this->assertSame('2027-05-01 09:00:00', $fire('2027-04-30'.$tail, 'after', '1', 'day'), $tz);
                    // 按小时、分钟的照规则来，从 0 点算：随手拍的三条日期提醒都这样落在 9 点
                    $this->assertSame('2027-01-17 09:00:00', $fire('2027-01-18'.$tail, 'before', '15', 'hour'), $tz);
                    $this->assertSame('2027-01-18 09:00:00', $fire('2027-01-18'.$tail, 'after', '9', 'hour'), $tz);
                    $this->assertSame('2027-01-19 09:00:00', $fire('2027-01-18'.$tail, 'after', '33', 'hour'), $tz);
                    $this->assertSame('2027-01-31 23:30:00', $fire('2027-02-01'.$tail, 'before', '30', 'minute'), $tz);
                }
                $this->assertSame('2027-01-18 07:30:00', $fire('2027-01-18 09:30', 'before', '2', 'hour', 'YYYY-MM-DD HH:mm'), $tz);
                $this->assertSame('2027-01-15 09:30:00', $fire('2027-01-18 09:30', 'before', '3', 'day', 'YYYY-MM-DD HH:mm'), $tz);
            } finally {
                date_default_timezone_set($old);
            }
        }
    }

    /** jdy2：老单子的「2027-01-18 08:00:00」存成「2027-01-18」不算改过日期，已经排好的提醒不重排 */
    public function test_same_day_in_two_spellings_is_not_a_date_change(): void
    {
        $changed = fn (string $format, string $a, string $b): bool => $this->helper->dateChanged(['datefield' => 'f1'], ['due' => $a], ['due' => $b], [], [self::dateField($format)]);
        $this->assertFalse($changed('YYYY-MM-DD', '2027-01-18 08:00:00', '2027-01-18'));
        $this->assertFalse($changed('', '2027-01-18 08:00:00', '2027-01-18'));
        $this->assertTrue($changed('YYYY-MM-DD', '2027-01-18 08:00:00', '2027-01-19'));
        $this->assertTrue($changed('YYYY-MM-DD', '2027-01-18', '2027-01-17'));
        $this->assertTrue($changed('YYYY-MM-DD HH:mm', '2027-01-18 08:00', '2027-01-18 09:00'));
    }

    private static function dateField(string $format): array
    {
        return ['id' => 'f1', 'code' => 'due', 'label' => '到期日', 'type' => 'date_time', 'specialSettings' => $format === '' ? [] : ['format' => $format]];
    }

    public function test_stringify_date_normalizes_four_widget_formats(): void
    {
        $this->assertSame('2026-09-01 00:00:00', $this->helper->stringifyDate('2026-09'));
        $this->assertSame('2026-09-21 00:00:00', $this->helper->stringifyDate('2026-09-21'));
        $this->assertSame('2026-09-21 15:25:00', $this->helper->stringifyDate('2026-09-21 15:25'));
        $this->assertSame('2026-09-21 15:25:00', $this->helper->stringifyDate('2026-09-21 15:25:00'));
        $this->assertSame('2026-09-21 15:25:00', $this->helper->stringifyDate(['value' => '2026-09-21T15:25']));
    }

    public function test_compute_fire_date_value_reads_object_and_meta_offset(): void
    {
        $this->assertSame(
            '2026-09-21 09:00:00',
            $this->helper->computeFireDateValue(
                ['compare' => ''],
                ['fld_date' => ['value' => '2026-09-21 10:00:00']],
                [
                    'businessTimeFieldKey' => 'fld_date',
                    'businessTimeOffsetMode' => 'before',
                    'businessTimeOffsetValue' => 1,
                    'businessTimeOffsetUnit' => 'hour',
                ]
            )
        );
    }

    public function test_condition_eq_and_empty(): void
    {
        $fields = ['fld_status' => '已出库'];
        $this->assertTrue($this->helper->matchCondition([
            'fieldKey' => 'fld_status',
            'operator' => 'eq',
            'value' => '已出库',
        ], $fields));
        $this->assertFalse($this->helper->matchCondition([
            'fieldKey' => 'fld_status',
            'operator' => 'eq',
            'value' => '草稿',
        ], $fields));
        $this->assertTrue($this->helper->matchCondition([
            'fieldKey' => 'missing',
            'operator' => 'empty',
        ], $fields));
    }

    public function test_created_at_equals_day_ignores_clock(): void
    {
        $fields = $this->helper->withFixedFilterFieldValues([], [
            'created_at' => '2026-10-26 14:32:08',
        ]);
        $this->assertTrue($this->helper->matchCondition([
            'fieldKey' => '__fixed:created_at',
            'operator' => 'eq',
            'value' => '2026-10-26',
        ], $fields));
        $this->assertFalse($this->helper->matchCondition([
            'fieldKey' => '__fixed:created_at',
            'operator' => 'eq',
            'value' => '2026-10-27',
        ], $fields));
    }

    public function test_fixed_filter_metadata_does_not_overwrite_form_field_codes(): void
    {
        $fields = $this->helper->withFixedFilterFieldValues(
            ['created_at' => '表单原值', 'created_by' => null],
            ['created_at' => '2026-10-26 14:32:08', 'created_by' => 42]
        );

        $this->assertSame('表单原值', $fields['created_at']);
        $this->assertNull($fields['created_by']);
        $this->assertSame('2026-10-26 14:32:08', $fields['__fixed:created_at']);
        $this->assertSame(42, $fields['__fixed:created_by']);
    }

    public function test_year_month_equals_matches_same_month(): void
    {
        $this->assertTrue($this->helper->matchCondition([
            'fieldKey' => 'fld_month',
            'operator' => 'eq',
            'value' => '2026-10',
        ], ['fld_month' => '2026-10-15 00:00:00']));
        $this->assertFalse($this->helper->matchCondition([
            'fieldKey' => 'fld_month',
            'operator' => 'eq',
            'value' => '2026-10',
        ], ['fld_month' => '2026-11-01 00:00:00']));
    }

    public function test_date_between_includes_end_of_day(): void
    {
        $this->assertTrue($this->helper->matchCondition([
            'fieldKey' => '__fixed:created_at',
            'operator' => 'between',
            'value' => '2026-10-26',
            'valueEnd' => '2026-10-26',
        ], ['__fixed:created_at' => '2026-10-26 23:10:00']));
    }

    public function test_matches_scope_requires_system_and_optional_column(): void
    {
        $task = ['systemid' => '8', 'projectid' => '21'];
        $this->assertTrue($this->helper->matchesScope($task, 8, 21));
        $this->assertFalse($this->helper->matchesScope($task, 8, 22));
        $this->assertFalse($this->helper->matchesScope($task, 9, 21));
        $this->assertTrue($this->helper->matchesScope(['systemid' => '8', 'projectid' => ''], 8, 99));
        $this->assertTrue($this->helper->matchesScope(
            ['systemid' => '', 'projectid' => ''], 8, 21, ['systemId' => 8, 'columnId' => 21]
        ));
        $this->assertFalse($this->helper->matchesScope(
            ['systemid' => '', 'projectid' => ''], 8, 22, ['systemId' => 8, 'columnId' => 21]
        ));
    }

    public function test_parse_sendtype_meta_and_scenario_names(): void
    {
        $meta = ['version' => 1, 'systemId' => 8, 'remindConditionMode' => 'match'];
        $sendtype = '仓储 / 出库单::__meta='.rawurlencode(json_encode($meta, JSON_UNESCAPED_UNICODE));
        $parsed = $this->helper->parseSendtypeMeta($sendtype);
        $this->assertSame(8, $parsed['systemId']);
        $this->assertSame('match', $parsed['remindConditionMode']);
        $this->assertSame(
            ['system' => '仓储', 'form' => '出库单'],
            $this->helper->scenarioNames($sendtype, 'fallback')
        );
        // form_key 不再充当表单展示名
        $this->assertSame(
            ['system' => '', 'form' => ''],
            $this->helper->scenarioNames('::__meta=x', '6')
        );
        $this->assertSame(
            ['system' => '测试', 'form' => '成绩表'],
            $this->helper->resolveScenarioNames(
                '::__meta=x',
                [],
                ['system' => '测试', 'form' => '成绩表']
            )
        );
        $this->assertSame(
            ['system' => '测试', 'form' => '成绩表'],
            $this->helper->resolveScenarioNames(
                'custom::__meta=x',
                ['systemName' => '测试', 'formName' => '成绩表']
            )
        );
        $this->assertSame('', $this->helper->usableScenarioName('6'));
        $this->assertSame('', $this->helper->usableScenarioName('custom'));
    }

    public function test_data_task_conditions_come_from_meta_when_match(): void
    {
        $task = ['types' => 'data', 'conditiontype' => '', 'condition' => ''];
        $meta = [
            'remindConditionMode' => 'match',
            'filterConditions' => [
                ['fieldKey' => 'fld_status', 'operator' => 'eq', 'value' => '已出库'],
            ],
        ];
        $this->assertTrue($this->helper->conditionsMatched($task, ['fld_status' => '已出库'], $meta));
        $this->assertFalse($this->helper->conditionsMatched($task, ['fld_status' => '草稿'], $meta));
        $this->assertTrue($this->helper->conditionsMatched($task, ['fld_status' => '草稿'], ['remindConditionMode' => 'any']));
    }

    public function test_conditions_read_from_filter_rules_even_if_conditiontype_anyone(): void
    {
        $task = [
            'types' => 'form',
            'conditiontype' => 'anyone',
            'condition' => '',
            'filter_rules' => json_encode([
                'formMemberFieldKeys' => ['field_x'],
                'conditions' => [
                    ['fieldKey' => 'fld_status', 'operator' => 'eq', 'value' => '待出库'],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ];
        $this->assertTrue($this->helper->requiresCondition($task));
        $this->assertTrue($this->helper->conditionsMatched($task, ['fld_status' => '待出库']));
        $this->assertFalse($this->helper->conditionsMatched($task, ['fld_status' => '已出库']));
    }

    /** B/C 共用 replaceContent：系统/表单名不得再落成 ID */
    public function test_replace_content_for_form_date_and_on_submit_uses_display_names(): void
    {
        $names = $this->helper->resolveScenarioNames(
            '::__meta=x',
            ['systemName' => '测试', 'formName' => '成绩表'],
            ['system' => '', 'form' => '6']
        );
        $this->assertSame(['system' => '测试', 'form' => '成绩表'], $names);

        $out = $this->helper->replaceContent(
            '您好，【{{系统名称}}】「{{表单名称}}」有事项需关注，出分：{{fld_score}}。',
            ['fld_score' => '327'],
            $names
        );
        $this->assertSame('您好，【测试】「成绩表」有事项需关注，出分：327。', $out);
    }

    public function test_replace_content_strips_empty_field_labels(): void
    {
        $out = $this->helper->replaceContent(
            '您好，【{{系统名称}}】「{{表单名称}}」有事项需关注，出库时间：{{fld_time}}，仓库负责人：{{fld_owner}}，出库状态：{{fld_status}}，请及时处理。',
            ['fld_time' => '', 'fld_owner' => '', 'fld_status' => ''],
            ['system' => '测试', 'form' => '物料出库单']
        );
        $this->assertSame('您好，【测试】「物料出库单」有事项需关注，请及时处理。', $out);
    }

    public function test_replace_content_prefers_member_display_name_over_id(): void
    {
        $out = $this->helper->replaceContent(
            '仓库负责人：{{fld_owner}}',
            ['fld_owner' => ['user_id' => 216, 'name' => '张一凡']],
            []
        );
        $this->assertSame('仓库负责人：张一凡', $out);

        $enriched = $this->helper->enrichMemberFieldsForDisplay(
            ['fld_owner' => '216'],
            ['216' => '张一凡'],
            ['fld_owner']
        );
        $this->assertSame(
            '仓库负责人：张一凡',
            $this->helper->replaceContent('仓库负责人：{{fld_owner}}', $enriched, [])
        );
    }

    public function test_numeric_field_does_not_turn_into_member_name_when_its_value_matches_a_member_id(): void
    {
        $schema = [
            ['id' => 'field_number', 'code' => 'score', 'type' => 'number'],
            ['id' => 'field_member', 'code' => 'owner', 'type' => 'member_picker'],
        ];
        $fields = $this->helper->withFieldAliases(['score' => 77, 'owner' => '216'], $schema);
        $displayFields = $this->helper->enrichMemberFieldsForDisplay(
            $fields,
            ['77' => '导入测试061', '216' => '张一凡'],
            $this->helper->memberFieldKeysForDisplay($schema)
        );

        $this->assertSame('77', $this->helper->fieldRawWithMode($displayFields, 'field_number', 'display'));
        $this->assertSame('77', $this->helper->fieldRawWithMode($displayFields, 'score', 'display'));
        $this->assertSame(
            '数字：77，负责人：张一凡',
            $this->helper->replaceContent('数字：{{field_number}}，负责人：{{field_member}}', $displayFields)
        );
    }

    public function test_department_objects_are_not_enriched_as_members(): void
    {
        $schema = [
            ['id' => 'field_department', 'code' => 'department', 'type' => 'department_picker'],
            ['id' => 'field_departments', 'code' => 'departments', 'type' => 'department_multi'],
            ['id' => 'field_member', 'code' => 'member', 'type' => 'member_picker'],
        ];
        $fields = $this->helper->withFieldAliases([
            'department' => ['id' => '01', 'name' => '01'],
            'departments' => [
                ['id' => '01-2', 'name' => '01-2'],
                ['id' => '01-1', 'name' => '01-1'],
            ],
            'member' => ['id' => '216', 'name' => '216'],
        ], $schema);
        $displayFields = $this->helper->enrichMemberFieldsForDisplay(
            $fields,
            ['01' => '超级管理员', '216' => '张一凡'],
            $this->helper->memberFieldKeysForDisplay($schema)
        );

        $this->assertSame(
            '部门单选：01，部门多选：01-2、01-1，成员：张一凡',
            $this->helper->replaceContent(
                '部门单选：{{field_department}}，部门多选：{{field_departments}}，成员：{{field_member}}',
                $displayFields,
                [],
                $schema
            )
        );
    }

    /** enrich 不得用撞号 nameById 盖掉选人组件已带的姓名 */
    public function test_enrich_keeps_existing_member_name_when_id_collides(): void
    {
        $enriched = $this->helper->enrichMemberFieldsForDisplay(
            [
                // user_id=216 在扁平 map 里若被当成董梓涵，也不得覆盖 name=张一凡
                'fld_owner' => ['id' => '100', 'user_id' => '216', 'name' => '张一凡'],
            ],
            ['216' => '董梓涵宇航', '100' => '张一凡'],
            ['fld_owner']
        );
        $this->assertSame(
            '仓库负责人：张一凡',
            $this->helper->replaceContent('仓库负责人：{{fld_owner}}', $enriched, [])
        );
    }

    public function test_push_scope_must_name_the_current_column(): void
    {
        $this->assertFalse($this->helper->hasExplicitColumnScope(['systemid' => 8], 2));
        $this->assertFalse($this->helper->hasExplicitColumnScope(['projectid' => '3'], 2));
        $this->assertTrue($this->helper->hasExplicitColumnScope(['projectid' => '2'], 2));
        $this->assertTrue($this->helper->hasExplicitColumnScope(['projectid' => ''], 2, ['columnId' => 2]));
    }

    public function test_push_references_are_checked_against_current_schema_not_saved_values(): void
    {
        $task = [
            'types' => 'form',
            'content' => '{{系统名称}} {{field_kept}} {{field_deleted}}',
            'datefield' => 'field_date',
            'condition' => [['fieldKey' => 'field_filter', 'operator' => 'empty']],
        ];
        $schema = [
            ['id' => 'field_kept', 'code' => 'kept'],
            ['id' => 'field_date', 'code' => 'date'],
        ];
        $this->assertSame(
            ['field_deleted', 'field_filter', 'field_member'],
            $this->helper->missingPushFieldReferences($task, [], $schema, ['field_member'])
        );
        $this->assertSame(
            [],
            $this->helper->missingPushFieldReferences(
                ['types' => 'data', 'content' => '{{field_kept}}'],
                [], $schema
            )
        );
        $this->assertSame(
            ['field_kept'],
            $this->helper->missingPushFieldReferences(
                ['types' => 'data', 'content' => '{{field_kept}}'],
                [], []
            )
        );
    }
}
