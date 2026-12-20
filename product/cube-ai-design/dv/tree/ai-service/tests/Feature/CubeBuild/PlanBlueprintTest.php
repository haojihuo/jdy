<?php

namespace Tests\Feature\CubeBuild;

use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Plan\FieldSupport;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Rules\GenerationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CubeBlueprints as B;
use Tests\Support\CubeDesigner;
use Tests\Support\RunsCubeBuild;
use Tests\TestCase;

/** 蓝图 → 鼠标步骤：整套搭得完、顺序对、两次一样、坏图纸也不出错 */
class PlanBlueprintTest extends TestCase
{
    use RefreshDatabase, RunsCubeBuild;

    private function planner(): CubePlanner
    {
        return $this->app->make(CubePlanner::class);
    }

    private function preview(): array
    {
        return $this->planner()->preview($this->session, $this->world->catalog(7, 42, CubeDesigner::APP, true));
    }

    /** @return list<string> 领到的批的标题 */
    private function titles(string $kind): array
    {
        return array_column(array_filter($this->seen, static fn (array $b): bool => $b['kind'] === $kind), 'title');
    }

    /** @return list<array<string, mixed>> */
    private function steps(string $action): array
    {
        $out = [];
        foreach ($this->seen as $b) {
            foreach ($b['steps'] as $s) {
                if ($s['action'] === $action) {
                    $out[] = (array) $s['params'];
                }
            }
        }

        return $out;
    }

    private function one(array $fields, array $more = []): array
    {
        return $more + ['columns' => [B::form('frm_a', '表单甲')], 'forms' => ['frm_a' => ['fieldSchema' => $fields]]];
    }

    public static function sizes(): array
    {
        return ['3 张' => [3], '10 张' => [10], '40 张' => [40]];
    }

    #[DataProvider('sizes')]
    public function test_a_whole_system_gets_built_in_dependency_order(int $count): void
    {
        $blueprint = $count === 3 ? B::three() : B::many($count);
        $this->world($blueprint);
        $list = $this->preview();
        $this->assertSame($list, $this->preview(), '同一份图纸两次的清单不一样');
        $this->begin();
        $wait = $this->build();

        $this->assertSame('done', $wait['reason']);
        $this->assertNothingParked();
        $this->assertCount($count, $list['forms']);
        $this->assertCount($count, $this->titles('form'), '一张表单只搭一次');
        $this->assertSame(array_column($list['forms'], 'name'), array_values(array_intersect(array_column($list['forms'], 'name'), $this->titles('form'))));

        // 先分组，再被引用的，最后审批流
        $kinds = array_column($this->seen, 'kind');
        $this->assertSame('structure', $kinds[0]);
        $at = array_flip($this->titles('form'));
        foreach ($blueprint['forms'] as $key => $form) {
            $name = array_column($blueprint['columns'], 'name', 'key')[$key];
            foreach ($form['fieldSchema'] as $f) {
                if ($f['type'] === 'select_data') {
                    $source = array_column($blueprint['columns'], 'name', 'key')[$f['specialSettings']['__targetFormKey']];
                    $this->assertLessThan($at[$name], $at[$source], "{$name} 排在 {$source} 前面了");
                    $this->assertSame($this->world->column($source), $this->world->savedField($name, $f['label'])['source']['column_id']);
                }
            }
            $this->assertEqualsCanonicalizing(array_column($form['fieldSchema'], 'label'), $this->world->labels($name));
        }
        $this->assertCount(count($blueprint['approval_flows']), $this->world->flows);
        foreach ($this->seen as $b) {
            foreach ($b['steps'] as $s) {
                $this->assertNotSame('', $s['say']);
                $this->assertDoesNotMatchRegularExpression('/[a-z]{4,}_|frm_|fld_/', $s['say'], '说明里露出了代号');
                $this->assertLessThanOrEqual(60, mb_strlen($s['say']));
            }
        }
        $this->assertSame(['slow', 'normal', 'normal'], array_slice(array_column(array_values(array_filter($this->seen, static fn (array $b): bool => $b['kind'] === 'form')), 'pace'), 0, 3));
        $this->assertGreaterThan($list['seconds']['fast'], $list['seconds']['normal']);
        $this->assertGreaterThan($list['seconds']['normal'], $list['seconds']['slow']);
        $this->assertSame(['min' => 0, 'max' => 0], array_intersect_key($list['points'], ['min' => 1, 'max' => 1]), '图纸都画好了，搭建本身不花点数');
        $this->assertLessThanOrEqual([3 => 90, 10 => 180, 40 => 420][$count], $list['seconds']['normal'], '标准档超过了约定的时间');
    }

    public function test_the_same_input_gives_the_same_steps(): void
    {
        $shape = function (): array {
            $this->world(B::many(10));
            $this->begin();
            $this->build();

            return array_map(static fn (array $b): array => [$b['kind'], $b['title'], $b['pace'], array_map(static fn (array $s): array => [$s['action'], $s['say'], $s['why'] ?? null, json_encode(array_diff_key((array) $s['params'], ['column_id' => 1, 'field_id' => 1]), JSON_UNESCAPED_UNICODE)], $b['steps'])], $this->seen);
        };
        $first = $shape();
        CubeRun::query()->update(['status' => 'stopped']);
        $this->assertSame(json_encode($first), json_encode($shape()));
    }

    public function test_a_form_is_handed_out_as_soon_as_its_drawing_is_ready(): void
    {
        $all = B::three();
        $part = ['forms' => ['frm_device' => $all['forms']['frm_device']], 'approval_flows' => []] + $all;
        $this->world($part, false);
        $points = $this->preview()['points'];
        $this->assertGreaterThan(0, $points['min']);
        $this->assertGreaterThanOrEqual($points['min'], $points['max']);

        $this->begin();
        $wait = $this->build();
        $this->assertSame('drawing', $wait['reason']);
        $this->assertStringContainsString('维修申请', $wait['say']);
        $this->assertSame(['设备档案'], $this->titles('form'));

        // 来源还没画的先等着，不能先搭出一张缺关联的
        $this->draw(['forms' => ['frm_check' => $all['forms']['frm_check']] + $part['forms'], 'approval_flows' => []] + $all, false);
        $this->build();
        $this->assertSame(['设备档案', '巡检记录'], $this->titles('form'));

        $this->draw($all);
        $this->assertSame('done', $this->build()['reason']);
        $this->assertSame(['设备档案', '巡检记录', '维修申请'], $this->titles('form'));
        $this->assertCount(1, $this->world->flows);
        $this->assertNothingParked();
    }

    public function test_all_22_field_types_are_either_built_or_explained(): void
    {
        $this->assertEqualsCanonicalizing(FieldTypeVocabulary::allTypes(), array_keys(FieldSupport::all()));
        $this->assertCount(22, FieldSupport::all());
        $fields = [];
        foreach (array_keys(FieldSupport::all()) as $type) {
            $extra = match (true) {
                FieldTypeVocabulary::supportsOptions($type) => B::options(['甲', '乙']),
                $type === 'select_data' => B::link('frm_b'),
                $type === 'tabs' => ['specialSettings' => ['tabs' => [['id' => 't1', 'label' => '基本'], ['id' => 't2', 'label' => '更多']]]],
                default => [],
            };
            $fields[] = B::field('x_'.$type, 'c_'.$type, '字段'.FieldSupport::label($type), $type, $extra);
        }
        $fields[] = B::field('s1', 'sub1', '列一', 'input_text', ['parentId' => 'x_subform']);
        $fields[] = B::field('s2', 'sub2', '列二', 'rich_text', ['parentId' => 'x_subform']);
        $fields[] = B::field('s3', 'sub3', '列三', 'divider', ['parentId' => 'x_subform']);
        $fields[] = B::field('t1', 'tab1', '页内一', 'input_text', ['parentId' => 'x_tabs', 'tabId' => 't1']);
        $fields[] = B::field('t2', 'tab2', '页内二', 'number', ['parentId' => 'x_tabs', 'tabId' => 't2']);
        $this->world(['columns' => [B::form('frm_a', '全都有'), B::form('frm_b', '来源')], 'forms' => ['frm_a' => ['fieldSchema' => $fields], 'frm_b' => ['fieldSchema' => [B::field('b1', 'name', '名称', 'input_text')]]]]);

        $notes = implode("\n", $this->preview()['notes']);
        $this->assertStringContainsString('查询', $notes);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();

        $saved = $this->world->saved[$this->world->column('全都有')]['fields'];
        foreach (FieldSupport::all() as $type => $row) {
            $row['mouse'] === 'no' ? $this->assertNotContains($type, array_column($saved, 'type')) : $this->assertContains($type, array_column($saved, 'type'), $type.' 没搭出来');
        }
        $this->assertSame('textarea', $this->world->savedField('全都有', '列二')['type']);
        $this->assertNull($this->world->savedField('全都有', '页内二')['parent']);
        $this->assertContains('更多', array_column($saved, 'label'), '标签页没有换成分割线');
        $this->assertNotContains('列三', array_column($saved, 'label'));
    }

    public function test_duplicate_and_overlong_names_are_fixed_before_building(): void
    {
        $long = str_repeat('特别长的名字', 20);
        $this->world([
            'columns' => [B::group('g1', $long), B::form('frm_a', $long.'一', 'g1'), B::form('frm_b', $long.'二', 'g1')],
            'forms' => [
                'frm_a' => ['fieldSchema' => [
                    B::field('1', 'a', '金额', 'number'), B::field('2', 'b', '金额', 'number'), B::field('3', 'c', '金额（2）', 'number'), B::field('4', 'a', '金额', 'number'),
                    B::field('5', 'e', $long.'甲', 'input_text'), B::field('6', 'f', $long.'乙', 'input_text'),
                    B::field('7', 'g', "带[括号]\n换行", 'select', B::options(['同', '同', '', str_repeat('长', 90)])),
                    B::field('8', 'h', $long.'丙', 'input_text', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '['.$long.'甲]']]),
                    B::field('9', 'no', '单号', 'serial_number'), B::field('10', 'no2', '单号2', 'serial_number'),
                ]],
                'frm_b' => ['fieldSchema' => [B::field('b1', 'x', '名称', 'input_text')]],
            ],
        ]);
        $this->assertStringContainsString('重名', implode('', $this->preview()['notes']));
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $names = array_column(array_filter($this->world->columns, static fn (array $c): bool => $c['node_type'] === 'form'), 'name');
        $this->assertCount(2, array_unique($names), '两张表单缩短以后重名了');
        $this->assertContains('金额（3）', $this->world->labels($names[0]));
    }

    public function test_a_broken_drawing_never_breaks_the_build(): void
    {
        $this->world([
            'columns' => [B::form('frm_a', ''), B::form('frm_b', '没画成的'), B::form('frm_c', '表单丙'), ['key' => 'dash', 'name' => '看板', 'node_type' => 'dashboard']],
            'forms' => [
                'frm_a' => ['fieldSchema' => [
                    ['type' => 'input_text'], ['id' => 'z', 'label' => '没有类型'], 'garbage', B::field('1', '坏 代号', '', 'date'),
                    B::field('2', 'l1', '关联不存在的', 'select_data', B::link('frm_nowhere')), B::field('3', 'l2', '关联没画成的', 'select_data', B::link('frm_b')),
                    B::field('4', 'sub', '空子表', 'subform'), B::field('5', 'sel', '没选项', 'select'), B::field('6', 'orphan', '父字段没了', 'input_text', ['parentId' => 'nope']),
                    B::field('7', 'f1', '圈一', 'number', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[圈二]+1']]),
                    B::field('8', 'f2', '圈二', 'number', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[圈一]+1']]),
                    B::field('9', 'f3', '引用不到', 'number', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[没有这个]*2']]),
                ]],
                'frm_c' => ['fieldSchema' => [B::field('c1', 'q', '只有查询', 'query')]],
            ],
        ]);
        $notes = implode("\n", $this->preview()['notes']);
        foreach (['没画成的', '关联不存在的', '空子表', '没选项', '引用不到', '仪表盘'] as $word) {
            $this->assertStringContainsString($word, $notes);
        }
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $this->assertSame('input_text', $this->world->savedField('未命名表单', '关联没画成的')['type']);
        $this->assertContains('父字段没了', $this->world->labels('未命名表单'));
        $this->assertNotContains('空子表', $this->world->labels('未命名表单'));
        $this->assertSame(['未命名表单'], $this->titles('form'), '一个字段都放不了的表单不该搭');
    }

    public function test_forms_that_reference_each_other_get_a_second_save(): void
    {
        $this->world([
            'columns' => [B::form('frm_a', '合同'), B::form('frm_b', '发票'), B::form('frm_c', '部门')],
            'forms' => [
                'frm_a' => ['fieldSchema' => [B::field('a1', 'name', '合同名', 'input_text'), B::field('a2', 'inv', '相关发票', 'select_data', B::link('frm_b')), B::field('a3', 'memo', '备注', 'input_text')]],
                'frm_b' => ['fieldSchema' => [B::field('b1', 'no', '发票号', 'input_text'), B::field('b2', 'con', '所属合同', 'select_data', B::link('frm_a'))]],
                'frm_c' => ['fieldSchema' => [B::field('c1', 'name', '部门名', 'input_text'), B::field('c2', 'up', '上级部门', 'select_data', B::link('frm_c', ['部门名']))]],
            ],
        ]);
        $this->assertStringContainsString('多保存一次', implode('', $this->preview()['notes']));
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $this->assertCount(3, $this->steps('tree.newForm'));
        $this->assertCount(2, $this->steps('tree.openForm'));
        $this->assertSame(['合同名', '相关发票', '备注'], $this->world->labels('合同'), '补上的字段没放回原来的位置');
        $this->assertSame($this->world->column('部门'), $this->world->savedField('部门', '上级部门')['source']['column_id']);
    }

    public function test_a_huge_form_is_saved_in_two_rounds(): void
    {
        $fields = [];
        for ($i = 1; $i <= 150; $i++) {
            $fields[] = B::field('f'.$i, 'c'.$i, '字段'.$i, 'input_text', ['required' => true, 'description' => '说明'.$i]);
        }
        $this->world($this->one($fields));
        $this->preview();
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $this->assertSame(array_column($fields, 'label'), $this->world->labels('表单甲'));
        $this->assertSame('说明150', $this->world->savedField('表单甲', '字段150')['description']);
        $this->assertCount(1, $this->steps('tree.newForm'));
    }

    public static function approvals(): array
    {
        $leader = static fn (string $n): array => B::approve($n);
        $big = [B::rule('f1', 'gte', '100')];
        $condition = static fn (array $branches): array => [['id' => 'c', 'type' => 'condition', 'branches' => $branches]];

        return [
            '没有兜底就补一条' => [$condition([B::branch('大额', $big, [$leader('甲')])]), 2, 2, '没有照顾到所有情况'],
            '兜底写在最前面也排到最后' => [$condition([B::branch('其余', null, [], 1), B::branch('大额', $big, [$leader('甲')], 2)]), 2, 1, '没人审批'],
            '条件套条件' => [$condition([B::branch('大额', $big, [$leader('甲'), ...$condition([B::branch('更大', [B::rule('f1', 'gte', '900')], [$leader('乙')]), B::branch('其余', null, [], 2)])]), B::branch('其余', null, [$leader('丙')], 2)]), 2, 3, '条件套着条件'],
            '七条路' => [$condition([...array_map(static fn (int $i): array => B::branch('档'.$i, [B::rule('f1', 'eq', (string) $i)], array_fill(0, min($i, 3), $leader('级')), $i), range(1, 6)), B::branch('其余', null, [], 9)]), 0, 3, '最多搭 6 条'],
            '比较方式不支持' => [$condition([B::branch('大额', [B::rule('f1', 'contains', '1')], [$leader('甲')]), B::branch('其余', null, [], 2)]), 0, 1, '鼠标设不了'],
            '条件字段不存在' => [$condition([B::branch('大额', [B::rule('gone', 'gte', '1')], [$leader('甲')]), B::branch('其余', null, [], 2)]), 0, 1, '鼠标设不了'],
            '拿子表的列当条件' => [$condition([B::branch('大额', [B::rule('f4', 'gte', '1')], [$leader('甲')]), B::branch('其余', null, [], 2)]), 0, 1, '鼠标设不了'],
            '分支没写条件' => [$condition([B::branch('空', [], [$leader('甲')]), B::branch('大额', $big, [$leader('乙')], 2), B::branch('其余', null, [], 3)]), 2, 1, '没有写条件'],
            '按角色审批' => [[B::approve('甲', ['mode' => 'role', 'roleId' => 3])], 0, 1, '没有说清由谁审批'],
            '指定成员但没有人' => [[B::approve('甲', ['mode' => 'member', 'members' => []])], 0, 1, '没有说清由谁审批'],
        ];
    }

    #[DataProvider('approvals')]
    public function test_approval_conditions_always_cover_every_case(array $nodes, int $branches, int $approvers, string $note): void
    {
        $this->world(['columns' => [B::form('frm_a', '申请', '', true)], 'approval_flows' => [B::flow('frm_a', $nodes)], 'forms' => ['frm_a' => ['fieldSchema' => [
            B::field('f1', 'fee', '费用', 'number'), B::field('f2', 'who', '经办人', 'member_picker'), B::field('f3', 'lines', '明细', 'subform'), B::field('f4', 'n', '数量', 'number', ['parentId' => 'f3']),
        ]]]]);
        $notes = implode("\n", $this->preview()['notes']);
        $this->assertStringContainsString($note, $notes);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $flow = $this->world->flows[$this->world->column('申请')];
        $this->assertCount($branches, $flow['branches']);
        $this->assertCount($approvers, $flow['nodes']);
        if ($branches > 0) {
            $this->assertTrue(end($flow['branches'])['fallback'] ?? false);
            $this->assertCount(1, array_filter($flow['branches'], static fn (array $b): bool => $b['fallback'] ?? false));
        }
    }

    public function test_company_rules_are_cited_only_when_they_were_checked(): void
    {
        GenerationRule::query()->create(['company_id' => 7, 'type' => 'required_field', 'title' => '每张表都要有备注', 'content' => '备注', 'params' => ['label' => '备注'], 'enabled' => true, 'mandatory' => false, 'sort' => 1]);
        GenerationRule::query()->create(['company_id' => 7, 'type' => 'other', 'title' => '尽量简洁', 'content' => '尽量简洁', 'params' => [], 'enabled' => true, 'mandatory' => false, 'sort' => 2]);
        $this->world(['columns' => [B::form('frm_a', '有备注'), B::form('frm_b', '没备注')], 'forms' => [
            'frm_a' => ['fieldSchema' => [B::field('1', 'memo', '备注', 'textarea')]], 'frm_b' => ['fieldSchema' => [B::field('2', 'name', '名称', 'input_text')]],
        ]]);
        $this->assertStringContainsString('每张表都要有备注', implode('', $this->preview()['notes']));
        $this->begin();
        $this->build();
        $cited = [];
        foreach ($this->seen as $b) {
            foreach ($b['steps'] as $s) {
                if (isset($s['rule'])) {
                    $cited[] = [$b['title'], $s['action'], $s['rule']['label'], $s['rule']['check']];
                }
            }
        }
        $this->assertSame([['有备注', 'field.add', '每张表都要有备注', 'checked']], $cited);
    }

    /** 点数只够几张：先搭够数就算完，剩下的下次接着搭，不重复建 */
    public function test_only_the_first_few_forms_are_built_when_asked(): void
    {
        foreach ([1, 3, 7] as $cap) {
            $this->world(B::many(10));
            $this->begin();
            $this->run->update(['checklist_json' => ['max_forms' => $cap] + ($this->run->checklist_json ?? [])]);
            $this->assertSame('done', $this->build()['reason']);
            $this->assertCount($cap, $this->world->saved);
            $this->assertNothingParked();

            $this->runs()->stop($this->run);
            $left = $this->app->make(\App\Domain\CubeBuild\Contracts\CubePlanner::class)->preview($this->session, $this->runs()->snapshot(7, 42, CubeDesigner::APP, $this->session->id));
            $this->assertGreaterThanOrEqual(10 - $cap, count($left['forms']));
            $this->assertSame(count($left['forms']), $left['points']['affordable_forms']);

            $this->begin();
            $this->assertSame('done', $this->build()['reason']);
            $this->assertCount(10, $this->world->saved);
            $this->assertCount(10, array_filter($this->world->columns, static fn (array $c): bool => $c['node_type'] !== 'group'));
            $this->assertNothingParked();
            \App\Domain\CubeBuild\Models\CubeObject::query()->delete();
        }
    }

    /** 图纸只画好两张：够数就停，不等、不再花点数画后面的 */
    public function test_a_small_order_does_not_wait_for_the_remaining_drawings(): void
    {
        $all = B::many(10);
        $two = $all;
        $two['forms'] = array_slice($all['forms'], 0, 2, true);
        $two['flows'] = [];
        $this->world($two, false);
        $this->begin();
        $this->run->update(['checklist_json' => ['max_forms' => 2] + ($this->run->checklist_json ?? [])]);
        $this->assertSame('done', $this->build()['reason']);
        $this->assertCount(2, $this->world->saved);
        $this->assertTrue($this->run->refresh()->plan_complete);

        $this->draw($all);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertCount(10, $this->world->saved);
        $this->assertNothingParked();
    }

    public function test_the_list_says_how_many_forms_the_balance_allows(): void
    {
        $all = B::many(10);
        $some = ['forms' => array_slice($all['forms'], 0, 4, true), 'flows' => []] + $all;
        $said = [];
        $left = 0;
        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => 'http://company.stub']);
        \Illuminate\Support\Facades\Http::fake(function () use (&$left) {
            return \Illuminate\Support\Facades\Http::response(['plan_id' => 10, 'limits' => ['ai_traffic_quota' => $left], 'unlimited' => false]);
        });
        foreach ([1, 30, 100000] as $left) {
            $this->world($some, false);
\App\Billing\PlanLimitClient::forget(7);
            $list = $this->app->make(\App\Domain\CubeBuild\Contracts\CubePlanner::class)->preview($this->session, $this->runs()->snapshot(7, 42, CubeDesigner::APP, $this->session->id));
            $said[] = $list['points']['affordable_forms'];
            $this->assertSame($left >= $list['points']['max'], $list['points']['enough']);
        }
        // 画好的 4 张不再花点数，一直能搭
        $this->assertSame([4, 10], [$said[0], $said[2]]);
        $this->assertGreaterThan(4, $said[1]);
        $this->assertLessThan(10, $said[1]);
    }
}
