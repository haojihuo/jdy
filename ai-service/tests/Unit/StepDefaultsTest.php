<?php

namespace Tests\Unit;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Followthrough\ApprovalWish;
use App\Domain\Generation\Followthrough\StepDefaults;
use App\Domain\Generation\Review\FlowReview;
use App\Domain\Generation\Review\ReviewFixes;
use Tests\TestCase;

/** 首次生成的审批步骤：该谁填、找不到人先停住、能退回；以及生成后的检查和一键补 */
class StepDefaultsTest extends TestCase
{
    private static function f(string $id, string $label, string $type = 'textarea', array $more = []): array
    {
        return array_replace(['id' => $id, 'code' => $id, 'label' => $label, 'type' => $type, 'parentId' => null, 'required' => false, 'readonly' => false, 'visible' => true], $more);
    }

    private static function step(string $id, string $name, string $member = '', int $level = 1, array $more = []): array
    {
        return array_replace([
            'id' => $id, 'type' => 'approval', 'name' => $name,
            'approver' => $member === '' ? ['mode' => 'deptLeader', 'deptLeaderLevel' => $level] : ['mode' => 'memberField', 'memberFieldId' => $member, 'memberFieldLabel' => $member],
            'fields' => [],
            'buttons' => [['key' => 'approve', 'enabled' => true], ['key' => 'reject', 'enabled' => true], ['key' => 'transfer', 'enabled' => true]],
            'advanced' => ['autoApprove' => $member === '' ? ['initiator'] : [], 'emptyPolicy' => $member === '' ? 'skip' : 'pause', 'emptyPolicyMembers' => []],
        ], $more);
    }

    private static function bp(string $form, array $fields, array $nodes, bool $mark = true): Blueprint
    {
        $bp = Blueprint::fromArray([
            'app' => ['name' => '测试'],
            'columns' => [['key' => 'frm', 'name' => $form, 'node_type' => 'flow_form']],
            'forms' => ['frm' => ['title' => $form, 'fieldSchema' => $fields]],
            'approval_flows' => [['__columnKey' => 'frm', 'pattern_code' => 'two_level', 'flow' => ['nodes' => $nodes]]],
        ]);

        return $mark ? StepDefaults::mark($bp) : $bp;
    }

    /** @return array<string, list<string>> 步骤编号 => 能填的项名 */
    private static function given(Blueprint $bp): array
    {
        $labels = array_column($bp->fields('frm'), 'label', 'id');
        $out = [];
        foreach (self::nodes($bp) as $n) {
            $out[$n['id']] = array_map(static fn (string $id): string => $labels[$id], StepDefaults::editable($n));
        }

        return array_filter($out);
    }

    private static function nodes(Blueprint $bp): array
    {
        return ApprovalWish::approvalNodes($bp->approvalFlows()[0]['flow']['nodes']);
    }

    private static function required(Blueprint $bp): array
    {
        return array_values(array_column(array_filter($bp->fields('frm'), static fn (array $f): bool => ($f['required'] ?? false) === true), 'label'));
    }

    // ---------- 该谁填 ----------

    public function test_opinion_goes_to_the_last_step_and_named_opinion_to_that_person(): void
    {
        $bp = self::bp('费用报销单', [
            self::f('a', '报销事由', 'textarea', ['required' => true]), self::f('b', '审批意见', 'textarea', ['required' => true]),
            self::f('c', '部门负责人意见'), self::f('d', '总经理意见'), self::f('e', '备注'),
        ], [self::step('s1', '直属上级审批'), self::step('s2', '部门负责人审批', '', 2)]);
        $r = StepDefaults::apply($bp);

        $this->assertSame(['s2' => ['审批意见', '部门负责人意见']], self::given($r['blueprint']));
        $this->assertSame(['报销事由'], self::required($r['blueprint']), '申请人自己填的必填不能动，审批意见提单时不再必填');
        $notes = array_column($r['notes'], 'message', 'code');
        $this->assertStringContainsString('没填也能点同意', $notes['approval.step_fields_optional']);
        $this->assertStringContainsString('总经理意见', $notes['approval.step_fields_unsure'], '没有总经理这一步，不猜');
        $this->assertStringContainsString('设好负责人', $notes['approval.dept_head_needed']);
        $this->assertStringContainsString('默认退给发起人', $notes['approval.step_rollback']);
    }

    public function test_every_branch_gets_its_own_last_step(): void
    {
        $bp = self::bp('费用报销单', [self::f('m', '报销金额', 'number'), self::f('b', '审批意见')], [
            ['id' => 'c1', 'type' => 'condition', 'branches' => [
                ['id' => 'b1', 'condition' => ['rules' => [['fieldId' => 'm', 'operator' => 'gt', 'value' => 5000]]], 'children' => [self::step('s1', '直属上级审批'), self::step('s2', '总经理审批', '', 3)]],
                ['id' => 'b2', 'isDefault' => true, 'children' => [self::step('s3', '直属上级审批')]],
            ]],
        ]);

        $this->assertSame(['s2' => ['审批意见'], 's3' => ['审批意见']], self::given(StepDefaults::apply($bp)['blueprint']));
    }

    /** 最常见的分档：小额只到直属上级，大额再往上。「审批意见」两头都要能填，不能因为分不清就让员工代填 */
    public function test_opinion_in_a_tiered_flow_is_open_at_each_possible_last_step(): void
    {
        $bp = self::bp('费用报销单', [self::f('m', '报销金额', 'number'), self::f('b', '审批意见', 'textarea', ['required' => true]), self::f('c', '总经理意见')], [
            self::step('s1', '直属上级审批'),
            ['id' => 'c1', 'type' => 'condition', 'branches' => [
                ['id' => 'b1', 'condition' => ['rules' => [['fieldId' => 'm', 'operator' => 'gte', 'value' => 5000]]], 'children' => [self::step('s2', '部门负责人审批', '', 2), self::step('s3', '总经理审批', '', 3)]],
                ['id' => 'b2', 'isDefault' => true, 'children' => []],
            ]],
        ]);
        $r = StepDefaults::apply($bp);

        $this->assertSame(['s1' => ['审批意见'], 's3' => ['审批意见', '总经理意见']], self::given($r['blueprint']));
        $this->assertSame([], self::required($r['blueprint']));
        $this->assertStringContainsString('不止一步能填', implode('', array_column($r['notes'], 'message')));
        $this->assertSame([], FlowReview::steps($r['blueprint']));
    }

    public function test_fix_and_check_results_go_to_the_people_who_do_them(): void
    {
        $bp = self::bp('隐患整改单', [
            self::f('整改责任人', '整改责任人', 'member_picker', ['required' => true]), self::f('验收人', '验收人', 'member_picker', ['required' => true]),
            self::f('q', '整改要求', 'textarea', ['required' => true]), self::f('a', '整改结果', 'textarea', ['required' => true]), self::f('b', '整改后照片', 'image_upload'),
            self::f('c', '验收结论', 'select', ['required' => true]), self::f('d', '验收人签字', 'image_upload'),
        ], [self::step('s1', '负责人确认', '整改责任人'), self::step('s2', '安全管理员审核', '验收人')]);
        $out = StepDefaults::apply($bp)['blueprint'];

        $this->assertSame(['s1' => ['整改结果', '整改后照片'], 's2' => ['验收结论', '验收人签字']], self::given($out));
        $this->assertSame(['整改责任人', '验收人', '整改要求'], self::required($out));
    }

    public function test_a_record_form_keeps_what_its_submitter_writes(): void
    {
        $bp = self::bp('隐患整改验收记录', [
            self::f('整改责任人', '整改责任人', 'member_picker'), self::f('a', '实际整改情况', 'textarea', ['required' => true]), self::f('b', '验收结论', 'select', ['required' => true]),
        ], [self::step('s1', '负责人确认', '整改责任人'), self::step('s2', '安全管理员审核', '安全管理员')]);
        $r = StepDefaults::apply($bp);

        $this->assertSame([], self::given($r['blueprint']));
        $this->assertSame(['实际整改情况', '验收结论'], self::required($r['blueprint']));
        $this->assertNotContains('approval.step_fields_unsure', array_column($r['notes'], 'code'));
    }

    public function test_what_approvers_must_never_touch(): void
    {
        $bp = self::bp('采购申请单', [
            self::f('a', '核准金额', 'number'), self::f('b', '审批评分', 'number'), self::f('c', '审批费用说明'), self::f('d', '审批日期', 'date_time', ['readonly' => true]),
            self::f('e', '审批结论', 'input_text', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => 'IF([审批说明]="","","有")']]), self::f('g', '审批说明'),
            self::f('h', '审批结果', 'select'), self::f('i', '审批备注', 'textarea', ['parentId' => 'sub']), self::f('j', '审批意见', 'textarea', ['visible' => false]),
            self::f('k', '客户审核意见'), self::f('l', '采购原因'), self::f('n', '审批情况', 'input_text'),
            self::f('o', '关联单', 'select_data', ['specialSettings' => ['mappingRules' => [['targetFieldId' => 'n']]]]),
        ], [
            ['id' => 'c1', 'type' => 'condition', 'branches' => [
                ['id' => 'b1', 'condition' => ['rules' => [['fieldId' => 'h', 'operator' => 'eq', 'value' => '是']]], 'children' => [self::step('s1', '直属上级审批')]],
                ['id' => 'b2', 'isDefault' => true, 'children' => [self::step('s2', '总经理审批')]],
            ]],
        ]);

        $this->assertSame([], self::given(StepDefaults::apply($bp)['blueprint']));
    }

    public function test_when_two_steps_fit_nobody_gets_it(): void
    {
        $bp = self::bp('维修申请单', [self::f('a', '验收结论', 'select', ['required' => true])], [self::step('s1', '车间验收'), self::step('s2', '设备科验收')]);
        $r = StepDefaults::apply($bp);

        $this->assertSame([], self::given($r['blueprint']));
        $this->assertSame(['验收结论'], self::required($r['blueprint']), '没交给审批人的，必填不动');
        $this->assertStringContainsString('好几步都对得上', implode('', array_column($r['notes'], 'message')));
    }

    public function test_manager_does_not_match_general_manager(): void
    {
        $bp = self::bp('采购申请单', [self::f('a', '经理审批意见'), self::f('b', '上级意见')], [self::step('s1', '直属上级审批'), self::step('s2', '总经理审批')]);
        $out = StepDefaults::apply($bp)['blueprint'];

        $this->assertSame(['s1' => ['上级意见']], self::given($out));
    }

    // ---------- 停住、退回 ----------

    public function test_nobody_found_means_pause_and_boss_still_passes_his_own(): void
    {
        $bp = self::bp('费用报销单', [self::f('a', '事由')], [self::step('s1', '直属上级审批'), self::step('s2', '负责人确认', '负责人')]);
        foreach (self::nodes(StepDefaults::apply($bp)['blueprint']) as $n) {
            $this->assertSame('pause', $n['advanced']['emptyPolicy']);
            $back = array_column($n['buttons'], null, 'key')['rollback'];
            $this->assertSame([true, 'all_before', 'restart', true], [$back['enabled'], $back['scope'], $back['resumeMode'], $back['commentRequired']]);
            $this->assertSame(['approve', 'reject', 'transfer', 'rollback'], array_column($n['buttons'], 'key'));
        }
        $this->assertSame(['initiator'], self::nodes(StepDefaults::apply($bp)['blueprint'])[0]['advanced']['autoApprove'], '老板自己提单仍自动通过，不能卡死');
    }

    public function test_a_step_without_buttons_keeps_approve_and_reject(): void
    {
        $bp = self::bp('费用报销单', [], [self::step('s1', '直属上级审批', '', 1, ['buttons' => []])]);

        $this->assertSame(['approve', 'reject', 'rollback'], array_column(self::nodes(StepDefaults::apply($bp)['blueprint'])[0]['buttons'], 'key'));
    }

    public function test_notify_and_handle_steps_are_left_alone(): void
    {
        $nodes = [self::step('s1', '告知确认', '', 1, ['kind' => 'notify']), self::step('s2', '下发办理', '', 1, ['kind' => 'handle'])];
        $bp = self::bp('通知单', [self::f('a', '处理结果')], $nodes);

        $this->assertSame($bp->toArray(), StepDefaults::apply($bp)['blueprint']->toArray());
    }

    // ---------- 只管新生成的、不改客户改过的 ----------

    public function test_unmarked_blueprints_come_back_untouched(): void
    {
        $bp = self::bp('费用报销单', [self::f('b', '审批意见', 'textarea', ['required' => true])], [self::step('s1', '直属上级审批')], false);

        $this->assertSame($bp->toArray(), StepDefaults::applyWithNotes($bp)->toArray());
        $this->assertSame([], FlowReview::steps($bp));
        $this->assertSame([self::step('s1', 'x')], StepDefaults::preview($bp, 'frm', [self::step('s1', 'x')]));
    }

    public function test_running_twice_changes_nothing_and_customer_choices_stay(): void
    {
        $once = StepDefaults::applyWithNotes(self::bp('费用报销单', [self::f('b', '审批意见')], [self::step('s1', '直属上级审批')]));
        $this->assertSame($once->toArray(), StepDefaults::applyWithNotes($once)->toArray());

        $flows = $once->approvalFlows();
        $flows[0]['flow']['nodes'][0]['buttons'][3]['enabled'] = false;
        $flows[0]['flow']['nodes'][0]['advanced']['emptyPolicy'] = 'skip';
        $flows[0]['flow']['nodes'][0]['fields'] = [];
        $changed = $once->with('approval_flows', $flows);
        $this->assertSame($changed->toArray(), StepDefaults::applyWithNotes($changed)->toArray(), '客户关掉的退回、改掉的设置不能给改回来');
    }

    public function test_a_field_the_customer_made_required_again_stays_required(): void
    {
        $bp = self::bp('费用报销单', [self::f('b', '审批意见', 'textarea', ['required' => true])], [self::step('s1', '直属上级审批')]);
        $before = StepDefaults::apply(self::bp('费用报销单', [self::f('b', '审批意见')], [self::step('s1', '直属上级审批')]))['blueprint'];

        $this->assertSame(['审批意见'], self::required(StepDefaults::apply($bp, $before)['blueprint']));
        $this->assertSame([], self::required(StepDefaults::apply($bp)['blueprint']));
    }

    // ---------- 检查和一键补 ----------

    public function test_review_finds_the_three_defects_and_fixes_them(): void
    {
        $bp = self::bp('隐患整改单', [self::f('验收人', '验收人', 'member_picker', ['required' => true]), self::f('c', '验收结论', 'select', ['required' => true])],
            [self::step('s1', '直属上级审批'), self::step('s2', '安全管理员审核', '验收人')]);
        $rules = static fn (Blueprint $b): array => array_column(array_filter(FlowReview::check($b), static fn (array $f): bool => in_array($f['rule'], ['step_skip', 'step_unfilled', 'step_unsure', 'no_rollback'], true)), 'fix', 'rule');

        $this->assertSame(['step_skip', 'step_unfilled', 'no_rollback'], array_keys($rules($bp)));
        foreach (['step_skip', 'step_unfilled', 'no_rollback'] as $rule) {
            $finding = array_column(FlowReview::check($bp), null, 'rule')[$rule];
            $this->assertSame('program', $finding['fix']['type']);
            $bp = ReviewFixes::apply($bp, $finding);
            $this->assertArrayNotHasKey($rule, $rules($bp));
        }
        $this->assertSame(['s2' => ['验收结论']], self::given($bp));
        $this->assertSame(['验收人'], self::required($bp));
        $this->assertTrue($bp->approvalFlows()[0]['__frozen'], '补过的以后重新展开不能冲掉');
    }

    public function test_review_is_quiet_after_defaults_and_only_asks_when_unsure(): void
    {
        $bp = StepDefaults::apply(self::bp('检维修作业单', [self::f('c', '验收结论', 'select')], [self::step('s1', '直属上级审批')]))['blueprint'];
        $found = FlowReview::steps($bp);

        $this->assertSame(['step_unsure'], array_column($found, 'rule'));
        $this->assertSame('ask', $found[0]['fix']['type']);
    }

    /** 以前的系统：检查默认不提；打开后点了才改，而且只动流程设置和那几项的必填 */
    public function test_old_systems_can_be_fixed_one_form_at_a_time(): void
    {
        $bp = self::bp('费用报销单', [self::f('a', '事由', 'textarea', ['required' => true]), self::f('b', '审批意见', 'textarea', ['required' => true])], [self::step('s1', '直属上级审批')], false);
        $this->assertSame([], FlowReview::steps($bp));
        $found = FlowReview::steps($bp, true);
        $this->assertSame(['step_skip', 'step_unfilled', 'no_rollback'], array_column($found, 'rule'));
        foreach ($found as $f) {
            $bp = ReviewFixes::apply($bp, $f);
        }
        $this->assertSame([], FlowReview::steps($bp, true));
        $this->assertSame(['事由'], self::required($bp));
        $this->assertFalse(StepDefaults::on($bp));
    }
}
