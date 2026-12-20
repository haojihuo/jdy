<?php

namespace Tests\Feature\CubeBuild;

use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CubeBlueprints as B;
use Tests\Support\CubeDesigner;
use Tests\Support\RunsCubeBuild;
use Tests\TestCase;

/** 人中途插手以后怎么接着搭：人改的留着，删的不加回，加的一个不动，重来也不重复建 */
class PlanHumanChangesTest extends TestCase
{
    use RefreshDatabase, RunsCubeBuild;

    /** 走到「$form 表单的 $action（第几次）」之前，让人改一改再重排，然后搭完 @return list<string> 大白话 */
    private function interrupt(string $form, string $action, ?string $field, callable $human, string $reason = 'takeover'): array
    {
        $changes = null;
        $wait = $this->build(function (array $batch, array $step) use ($form, $action, $field, $human, $reason, &$changes): ?array {
            $p = (array) $step['params'];
            if ($changes !== null || $batch['title'] !== $form || $step['action'] !== $action || ($field !== null && ($p['field'] ?? null) !== $field)) {
                return null;
            }
            $human($this->world);
            $got = $this->replan($batch, $reason);
            $changes = $got['changes'];

            return $got['batch'] ?? null;
        });
        $this->assertSame('done', $wait['reason'], json_encode($wait, JSON_UNESCAPED_UNICODE));
        $this->assertNotNull($changes, '没走到要打断的地方');

        return $changes;
    }

    private function three(): void
    {
        $this->world(B::three());
        $this->begin();
    }

    public function test_1_a_renamed_field_keeps_the_human_name_everywhere(): void
    {
        $this->three();
        $changes = $this->interrupt('设备档案', 'form.save', null, fn (CubeDesigner $w) => $w->edit('设备名称', ['label' => '资产名称']));
        $this->assertStringContainsString('资产名称', implode('', $changes));
        $this->assertContains('资产名称', $this->world->labels('设备档案'));
        // 别的表单选它的时候，显示字段跟着用新名字
        $this->assertContains('资产名称', $this->world->savedField('维修申请', '维修设备')['source']['display']);
        $this->assertNothingParked();
    }

    public function test_2_a_deleted_field_is_not_added_back_and_what_depends_on_it_is_dropped(): void
    {
        $this->three();
        $changes = $this->interrupt('维修申请', 'field.add', 'part_sum', fn (CubeDesigner $w) => $w->erase('单价'));
        $this->assertNotContains('单价', $this->world->labels('维修申请'));
        $this->assertSame('', $this->world->savedField('维修申请', '小计')['formula']);
        $this->assertStringContainsString('不再加回来', implode('', $changes));
        $this->assertStringContainsString('公式用到了删掉的字段', implode('', $changes));
        $this->assertNothingParked();
    }

    public function test_3_a_field_the_human_added_is_kept_untouched(): void
    {
        $this->three();
        $id = null;
        $this->interrupt('维修申请', 'field.add', 'detail', function (CubeDesigner $w) use (&$id): void {
            $id = $w->drag('客户自己加的', 'number');
        });
        $saved = $this->world->savedField('维修申请', '客户自己加的');
        $this->assertSame($id, $saved['id']);
        $this->assertSame(['only' => 'human'], $saved['secret'], '看不懂的设置丢了');
        $row = collect(CubeObject::query()->where('kind', 'form')->where('obj_key', 'frm_repair')->firstOrFail()->fields_json)->firstWhere('id', $id);
        $this->assertSame('客户自己加的', $row['label'], '字段表整体替换时把人加的弄丢了');
        $this->assertTrue($row['human']);
        $this->assertNothingParked();
    }

    public function test_4_a_planned_field_the_human_already_added_is_not_added_twice(): void
    {
        $this->three();
        $changes = $this->interrupt('维修申请', 'field.add', 'detail', fn (CubeDesigner $w) => $w->drag('故障描述', 'textarea'));
        $this->assertCount(1, array_keys($this->world->labels('维修申请'), '故障描述', true));
        $this->assertStringContainsString('不再重复加', implode('', $changes));
        $this->assertNothingParked();
    }

    public function test_5_settings_the_human_changed_win(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'form.save', null, function (CubeDesigner $w): void {
            $w->edit('设备名称', ['required' => false]);
            $w->edit('设备类型', ['options' => ['车床', '铣床']]);
            $w->edit('存放位置', ['span' => 'full', 'description' => '写到几号楼']);
        });
        $this->assertFalse($this->world->savedField('设备档案', '设备名称')['required']);
        $this->assertSame(['车床', '铣床'], $this->world->savedField('设备档案', '设备类型')['options']);
        $this->assertSame('full', $this->world->savedField('设备档案', '存放位置')['span']);
        $this->assertNothingParked();
    }

    public function test_6_the_form_name_the_human_chose_is_used_by_later_forms(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'field.add', 'place', function (CubeDesigner $w): void {
            $w->title = $w->columns[$w->open]['name'] = '资产台账';
        });
        $this->assertContains('资产台账', array_column($this->world->columns, 'name'));
        $this->assertNotContains('设备档案', array_column($this->world->columns, 'name'));
        $this->assertNothingParked();
        $this->assertCount(3, $this->world->saved);
    }

    public function test_7_a_form_the_human_deleted_is_not_rebuilt(): void
    {
        $this->three();
        $this->build(function (array $batch, array $step): ?string {
            return $batch['title'] === '维修申请' && $step['action'] === 'form.save' ? 'halt' : null;
        });
        $column = $this->world->column('设备档案');
        unset($this->world->columns[$column], $this->world->saved[$column]);
        $this->runs()->stop($this->run);

        // 重新开始一次：删掉的不建，引用它的改成文字框
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNotContains('设备档案', array_column($this->world->columns, 'name'));
        $this->assertSame('input_text', $this->world->savedField('维修申请', '维修设备')['type'] ?? null);
        $this->assertNothingParked();
    }

    public function test_8_an_existing_human_form_is_referenced_but_never_changed(): void
    {
        $this->world(B::three());
        $group = $this->world->human('设备管理', 'group');
        $column = $this->world->human('设备档案', 'form', [['设备名称', 'input_text'], ['老编号', 'input_text']], $group);
        $before = $this->world->saved[$column];
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $this->assertSame($before, $this->world->saved[$column], '人建的表单被改了');
        $this->assertCount(1, array_keys(array_column($this->world->columns, 'name'), '设备档案', true));
        $this->assertCount(1, array_keys(array_column($this->world->columns, 'name'), '设备管理', true));
        $this->assertSame($column, $this->world->savedField('维修申请', '维修设备')['source']['column_id']);
        $this->assertSame('human', CubeObject::query()->where('obj_key', 'frm_device')->value('origin'));
        $this->assertNotContains('frm_device', CubeBatch::query()->get()->map(static fn ($b) => $b->target_json['key'])->all());
    }

    public function test_9_undone_steps_are_not_done_again(): void
    {
        $this->three();
        $this->interrupt('维修申请', 'field.add', 'part_qty', function (CubeDesigner $w): void {
            foreach (end($this->seen)['steps'] as $s) {
                if ($s['action'] === 'field.add' && $s['params']->field === 'detail') {
                    $this->receipt($s, 'undone');
                }
            }
            $w->erase('故障描述');
        });
        $this->assertNotContains('故障描述', $this->world->labels('维修申请'));
        $this->assertNothingParked();
    }

    public function test_10_a_human_save_in_between_is_the_new_starting_point(): void
    {
        // 甲、乙互相关联：甲要补存第二次；两次之间人打开甲改过并保存了
        $this->world([
            'columns' => [B::form('frm_a', '合同'), B::form('frm_b', '发票')],
            'forms' => [
                'frm_a' => ['fieldSchema' => [B::field('a1', 'name', '合同名', 'input_text', ['required' => true]), B::field('a2', 'memo', '备注', 'input_text'), B::field('a3', 'inv', '相关发票', 'select_data', B::link('frm_b'))]],
                'frm_b' => ['fieldSchema' => [B::field('b1', 'no', '发票号', 'input_text'), B::field('b2', 'con', '所属合同', 'select_data', B::link('frm_a'))]],
            ],
        ]);
        $this->begin();
        // 引擎按旧标题找不到字段，报失败，重排
        $this->interrupt('发票', 'field.setSource', 'con', fn (CubeDesigner $w) => $w->outside($w->column('合同'), function (CubeDesigner $w): void {
            $w->edit('合同名', ['label' => '协议名称', 'required' => false]);
            $w->erase('备注');
            $w->drag('人加的日期', 'date_time');
        }), 'failed');
        $this->assertNothingParked();
        $this->assertEqualsCanonicalizing(['协议名称', '人加的日期', '相关发票'], $this->world->labels('合同'));
        $this->assertFalse($this->world->savedField('合同', '协议名称')['required']);
        $this->assertSame(['only' => 'human'], $this->world->savedField('合同', '人加的日期')['secret']);
        $this->assertContains('协议名称', $this->world->savedField('发票', '所属合同')['source']['display']);
    }

    public function test_11_deleting_the_condition_field_turns_the_flow_into_a_plain_chain(): void
    {
        $this->three();
        $this->interrupt('维修申请', 'form.save', null, fn (CubeDesigner $w) => $w->erase('预计费用'));
        $flow = $this->world->flows[$this->world->column('维修申请')];
        $this->assertSame([], $flow['branches']);
        $this->assertCount(2, $flow['nodes'], '条件没了要按最严的一条审批，不能漏审');
        $this->assertNothingParked();
    }

    public function test_12_a_conflict_without_the_canvas_asks_the_human(): void
    {
        $this->three();
        $question = null;
        $this->build(function (array $batch, array $step) use (&$question): ?string {
            if ($batch['title'] !== '设备档案' || $step['action'] !== 'form.save') {
                return null;
            }
            $question = $this->replan($batch, 'conflict', false)['question'] ?? null;

            return 'halt';
        });
        $this->assertStringContainsString('被别人改过了', (string) $question);
    }

    public function test_13_a_failed_step_is_planned_again_from_the_opened_form(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'field.setSpan', null, fn () => null, 'failed');
        $this->assertSame(['设备名称', '设备编号', '存放位置', '设备类型'], $this->world->labels('设备档案'));
        $this->assertCount(1, array_keys(array_column($this->world->columns, 'name'), '设备档案', true));
        $this->assertNothingParked();
    }

    public function test_human_edits_survive_when_the_form_has_to_be_reopened(): void
    {
        $this->three();
        $stage = 0;
        $wait = $this->build(function (array $batch, array $step) use (&$stage): ?array {
            if ($batch['title'] !== '设备档案' || $step['action'] !== 'form.save' || $stage > 1) {
                return null;
            }
            $this->world->edit(...($stage === 0 ? ['设备名称', ['label' => '资产名称', 'required' => false]] : ['设备类型', ['options' => ['车床']]]));
            if ($stage === 1) {
                $this->world->erase('存放位置');
            }

            return $this->replan($batch, $stage++ === 0 ? 'takeover' : 'failed')['batch'];
        });
        $this->assertSame('done', $wait['reason']);
        $this->assertSame(['资产名称', '设备编号', '设备类型'], $this->world->labels('设备档案'));
        $this->assertFalse($this->world->savedField('设备档案', '资产名称')['required']);
        $this->assertSame(['车床'], $this->world->savedField('设备档案', '设备类型')['options']);
        $this->assertNothingParked();
    }

    public function test_after_a_conflict_unsaved_work_is_redone_on_the_latest_version(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'form.save', null, function (CubeDesigner $w): void {
            // 别人先存了一版，引擎重新打开后把看到的报上来
            $w->saved[$w->open] = ['id' => 9999, 'title' => '设备档案', 'fields' => []];
            $w->canvas = [];
            $w->drag('别人加的', 'input_text');
            $w->saved[$w->open]['fields'] = $w->canvas;
        }, 'conflict');
        $this->assertEqualsCanonicalizing(['别人加的', '设备名称', '设备编号', '存放位置', '设备类型'], $this->world->labels('设备档案'));
        $this->assertNothingParked();
    }

    public function test_15_the_order_the_human_chose_is_kept(): void
    {
        foreach (['takeover', 'failed'] as $reason) {
            $this->three();
            $this->interrupt('设备档案', 'form.save', null, function (CubeDesigner $w): void {
                $w->canvas = array_reverse($w->canvas);
            }, $reason);
            $this->assertSame(['设备类型', '存放位置', '设备编号', '设备名称'], $this->world->labels('设备档案'), $reason);
            $this->assertNothingParked();
            CubeObject::query()->delete();
        }
    }

    public function test_15b_the_order_is_remembered_when_redoing_fails_too(): void
    {
        $this->three();
        $stage = 0;
        $this->build(function (array $batch, array $step) use (&$stage): ?array {
            if ($batch['title'] !== '设备档案' || $step['action'] !== ['form.save', 'field.setLabel', ''][$stage]) {
                return null;
            }
            if ($stage++ === 0) {
                $this->world->canvas = array_reverse($this->world->canvas);
            }

            return $this->replan($batch, 'failed')['batch'];
        });
        $this->assertSame(2, $stage);
        $this->assertSame(['设备类型', '存放位置', '设备编号', '设备名称'], $this->world->labels('设备档案'));
        $this->assertNothingParked();
    }

    public function test_16_reordering_halfway_still_places_the_rest(): void
    {
        $this->three();
        $this->interrupt('维修申请', 'field.add', 'part_qty', function (CubeDesigner $w): void {
            // 把「故障描述」拖到最前面，人再加一个字段夹在中间
            $f = $w->byLabel('故障描述');
            $w->erase('故障描述');
            array_unshift($w->canvas, $f);
            $w->drag('夹在中间的', 'input_text');
        });
        $labels = $this->world->labels('维修申请');
        $this->assertSame('故障描述', $labels[0]);
        $this->assertContains('夹在中间的', $labels);
        $this->assertCount(12, $labels);
        $this->assertSame($this->world->savedField('维修申请', '更换配件')['id'], $this->world->savedField('维修申请', '小计')['parent']);
        $this->assertNothingParked();
    }

    /** 领到审批流的某一步时停下，把这一步交给 $do */
    private function inFlow(string $action, callable $do): void
    {
        $hit = false;
        $this->build(function (array $batch, array $step) use ($action, $do, &$hit): ?string {
            if ($hit || $batch['kind'] !== 'approval' || $step['action'] !== $action) {
                return null;
            }
            $hit = true;

            return $do($batch, $step);
        });
        $this->assertTrue($hit);
    }

    public function test_17_an_approver_the_human_changed_is_never_overwritten(): void
    {
        $this->three();
        $keys = [];
        $this->inFlow('approval.set_approver', function (array $batch, array $step) use (&$keys): string {
            // 人自己选了审批人：引擎把这一步记成「以人为准」，接着要重排
            $this->assertSame('accepted', $this->receipt($step, 'taken_over')['results'][0]['result']);
            $got = $this->replan($batch, 'takeover');
            $keys['takeover'] = $got['batch'] ?? null;
            // 后来又有一步失败：从头再搭会盖掉人选的，所以停下来问
            $got = $this->replan($batch, 'failed');
            $keys['question'] = $got['question'] ?? null;

            return 'halt';
        });
        $this->assertNull($keys['takeover'], '接手以后应该照原来的步骤往下做');
        $this->assertStringContainsString('会盖掉改好的', (string) $keys['question']);
        $this->assertSame([], $this->world->flows);
    }

    public function test_17b_a_flow_somebody_else_saved_is_not_rebuilt(): void
    {
        $this->three();
        $this->inFlow('approval.save_draft', function (array $batch): string {
            $got = $this->replan($batch, 'conflict');
            $this->assertNull($got['batch']);
            $this->assertStringContainsString('会盖掉改好的', $got['question']);

            return 'halt';
        });
    }

    public function test_18_a_failed_flow_nobody_touched_is_built_again_from_the_start(): void
    {
        $this->three();
        $done = false;
        $wait = $this->build(function (array $batch, array $step) use (&$done): ?array {
            if ($done || $step['action'] !== 'approval.set_branch') {
                return null;
            }
            $done = true;

            return $this->replan($batch, 'failed')['batch'];
        });
        $this->assertSame('done', $wait['reason']);
        $flow = $this->world->flows[$this->world->column('维修申请')];
        $this->assertCount(2, $flow['nodes']);
        $this->assertCount(2, $flow['branches']);
        $this->assertNothingParked();
    }

    public function test_19_an_undone_setting_stays_undone(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'field.add', 'kind', function (CubeDesigner $w): void {
            foreach (end($this->seen)['steps'] as $s) {
                if ($s['action'] === 'field.setSwitch' && $s['params']->field === 'device_name') {
                    $this->receipt($s, 'undone');
                }
            }
            $w->edit('设备名称', ['required' => false]);
        });
        $this->assertFalse($this->world->savedField('设备档案', '设备名称')['required']);
        $this->assertNothingParked();
    }

    public function test_20_a_retracted_form_does_not_come_back(): void
    {
        $this->three();
        $this->build(function (array $batch, array $step): ?string {
            if ($batch['title'] !== '巡检记录' || $step['action'] !== 'field.add') {
                return null;
            }
            $this->runs()->retract($this->run, $this->runs()->batch($this->run, $batch['id']), 42, $this->lease);

            return 'halt';
        });
        $this->assertSame('done', $this->build()['reason']);
        $this->runs()->stop($this->run);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNotContains('巡检记录', array_column($this->seen, 'title'));
        $this->assertCount(2, $this->world->saved);
        $list = $this->app->make(CubePlanner::class)->preview($this->session, $this->runs()->snapshot(7, 42, CubeDesigner::APP, $this->session->id));
        $this->assertSame([], $list['forms'], '搭好的、撤回的都不该再列出来');
        $this->assertSame([], $list['flows']);
        $this->assertStringContainsString('您删掉或撤回过', implode('', $list['notes']));
    }

    public function test_21_a_source_form_deleted_in_the_middle_is_replaced_by_a_text_box(): void
    {
        $this->three();
        $gone = false;
        $this->build(function (array $batch, array $step) use (&$gone): ?string {
            if (! $gone && $batch['title'] === '设备档案' && $step['action'] === 'form.save') {
                $this->step($step);
                $column = $this->world->column('设备档案');
                unset($this->world->columns[$column], $this->world->saved[$column]);
                $gone = true;

                return 'skip';
            }

            return null;
        });
        $this->assertTrue($gone);
        $this->assertNotContains('设备档案', array_column($this->world->columns, 'name'));
        $this->assertSame('input_text', $this->world->savedField('维修申请', '维修设备')['type']);
        $this->assertNothingParked();
    }

    /** 人的改动要经得起反复失败：第一次重开补到一半又失败，再重开 */
    public function test_human_values_survive_repeated_failures_halfway_through(): void
    {
        foreach ([null, 'field.setLabel', 'field.setOptions'] as $at) {
            $this->three();
            $stage = 0;
            $wait = $this->build(function (array $batch, array $step) use (&$stage, $at): ?array {
                if ($batch['title'] !== '设备档案') {
                    return null;
                }
                if ($stage === 0 && $step['action'] === 'form.save') {
                    $stage = 1;
                    $this->world->edit('设备名称', ['label' => '资产名称', 'required' => false]);
                    $this->world->edit('设备类型', ['options' => ['车床']]);

                    return $this->replan($batch, 'failed')['batch'];
                }
                if ($stage === 1 && $at !== null && $step['action'] === $at) {
                    $stage = 2;

                    // 字段刚放回去、标题还没改：不能把「单行文本」当成人改的名字
                    return $this->replan($batch, $at === 'field.setLabel' ? 'takeover' : 'failed')['batch'];
                }

                return null;
            });
            $this->assertSame('done', $wait['reason']);
            $this->assertSame($at === null ? 1 : 2, $stage);
            $this->assertEqualsCanonicalizing(['资产名称', '设备编号', '存放位置', '设备类型'], $this->world->labels('设备档案'), (string) $at);
            $this->assertFalse($this->world->savedField('设备档案', '资产名称')['required']);
            $this->assertSame(['车床'], $this->world->savedField('设备档案', '设备类型')['options']);
            $this->assertNothingParked();
            CubeObject::query()->delete();
        }
    }

    public function test_a_form_that_was_set_aside_shows_up_in_the_next_list(): void
    {
        $this->three();
        $this->build(function (array $batch, array $step): ?string {
            if ($batch['title'] !== '巡检记录' || $step['action'] !== 'field.add') {
                return null;
            }
            CubeBatch::query()->where('run_id', $this->run->id)->where('title', '巡检记录')->update(['status' => 'parked', 'error' => '先放着']);

            return 'skip';
        });
        $this->runs()->stop($this->run);
        $list = $this->app->make(CubePlanner::class)->preview($this->session, $this->runs()->snapshot(7, 42, CubeDesigner::APP, $this->session->id));
        $this->assertSame(['巡检记录'], array_column($list['forms'], 'name'));
        $this->assertSame([], $list['flows']);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertCount(3, $this->world->saved);
        $this->assertCount(4, $this->world->columns, '多建了栏目');
    }

    public function test_14_a_deleted_source_field_is_left_out_of_fill_rules(): void
    {
        $this->three();
        $this->interrupt('设备档案', 'form.save', null, fn (CubeDesigner $w) => $w->erase('存放位置'));
        $this->assertSame([], $this->world->savedField('维修申请', '维修设备')['fill']);
        $this->assertContains('存放位置', $this->world->labels('维修申请'));
        $this->assertNothingParked();
    }

    public function test_refreshing_the_page_resumes_without_building_twice(): void
    {
        $this->three();
        $this->build(fn (array $batch, array $step): ?string => $batch['title'] === '维修申请' && $step['action'] === 'field.add' && $step['params']->field === 'detail' ? 'halt' : null);
        $this->assertSame('done', $this->build(null, true)['reason']);
        $this->assertNothingParked();
        $this->assertCount(4, $this->world->columns, '多建了栏目');
        $this->assertCount(11, $this->world->labels('维修申请'));
    }

    public function test_starting_over_after_a_stop_only_does_what_is_left(): void
    {
        $this->three();
        $this->build(fn (array $batch, array $step): ?string => $batch['title'] === '维修申请' && $step['action'] === 'field.add' && $step['params']->field === 'detail' ? 'halt' : null);
        $this->runs()->stop($this->run);
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertNothingParked();
        $this->assertSame(['设备管理', '设备档案', '维修申请', '巡检记录'], array_values(array_unique(array_column($this->world->columns, 'name'))));
        $this->assertCount(4, $this->world->columns, '多建了栏目');
        $this->assertCount(1, $this->world->flows);

        // 全都搭完了再开一次：什么都不用做
        $this->begin();
        $this->assertSame('done', $this->build()['reason']);
        $this->assertSame([], $this->seen);
    }
}
