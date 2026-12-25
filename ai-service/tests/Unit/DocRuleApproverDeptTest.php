<?php

namespace Tests\Unit;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleCheck;
use App\Domain\Generation\DocRules\DocRulePayload;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Review\FlowReview;
use App\Domain\Generation\Review\ReviewFixes;
use PHPUnit\Framework\TestCase;

/**
 * 2026-12-24：「隐患排查记录」办完生成不出「隐患整改通知单」。
 * 责任人是通知单的审批人，不给带值；靠他推的「受领部门」却留着，平台查不到部门、又是必填，整张单就没了。
 */
class DocRuleApproverDeptTest extends TestCase
{
    private const IDS = ['columns' => ['check' => 11, 'notice' => 12]];

    private function field(string $id, string $label, string $type, bool $required = true): array
    {
        return ['id' => $id, 'code' => $id, 'label' => $label, 'type' => $type, 'required' => $required, 'parentId' => null, 'specialSettings' => []];
    }

    /** @param list<array<string, mixed>> $mappings */
    private function bp(array $mappings, string $mode = 'draft', string $dept = '受领部门', bool $approver = true, bool $autoMap = true): Blueprint
    {
        $node = static fn (array $a): array => ['nodes' => [['id' => 'n1', 'type' => 'approval', 'name' => '审批', 'approver' => $a, 'advanced' => ['emptyPolicy' => 'pause', 'autoApprove' => []]]]];

        return Blueprint::fromArray([
            'columns' => [['key' => 'check', 'name' => '隐患排查记录', 'node_type' => 'flow_form'], ['key' => 'notice', 'name' => '隐患整改通知单', 'node_type' => 'flow_form']],
            'forms' => [
                'check' => ['fieldSchema' => [$this->field('s1', '申请人', 'member_picker'), $this->field('s2', '问题描述', 'input_text')]],
                'notice' => ['fieldSchema' => [
                    $this->field('t1', '问题描述', 'input_text'), $this->field('t2', $dept, 'department_picker'),
                    $this->field('t3', '整改责任人', 'member_picker'), $this->field('t4', '申请人', 'member_picker'),
                ]],
            ],
            'approval_flows' => [
                ['__columnKey' => 'check', 'flow' => $node(['mode' => 'deptLeader'])],
                ['__columnKey' => 'notice', 'flow' => $node($approver ? ['mode' => 'memberField', 'memberFieldId' => 't3'] : ['mode' => 'deptLeader'])],
            ],
            'doc_rules' => [['key' => DocRules::keyFor('check', 'notice'), 'name' => '生成通知单', 'source' => 'check', 'target' => 'notice', 'trigger' => 'approved', 'submit_mode' => $mode, 'auto_map' => $autoMap, 'mappings' => $mappings, 'missing' => []]],
        ]);
    }

    private function map(string $target, array $source, string $by = 'auto'): array
    {
        return ['target' => $target, 'source' => $source, 'by' => $by];
    }

    /** 出事的那条规则：责任人带来源的申请人，部门照责任人填 */
    private function broken(string $by = 'auto'): array
    {
        return [
            $this->map('t1', ['kind' => 'root', 'field' => 's2']), $this->map('t4', ['kind' => 'root', 'field' => 's1']),
            $this->map('t3', ['kind' => 'root', 'field' => 's1'], $by), $this->map('t2', ['kind' => 'member_dept', 'of' => 't3'], $by),
        ];
    }

    /** @return array<string, array<string, mixed>> 目标 => 来源 */
    private function published(Blueprint $bp): array
    {
        return array_column(DocRulePayload::build($bp, DocRules::all($bp)[0], 1, self::IDS)['config']['mappings'], 'source', 'target');
    }

    public function test_the_department_goes_together_with_the_approver(): void
    {
        foreach (['auto', 'chat'] as $by) {
            $bp = $this->bp($this->broken($by));
            $this->assertSame(['t1', 't4'], array_keys($this->published($bp)), $by);
            // 只是生成时空着，表单上照样必填：收到草稿的人不填就提交不了
            $this->assertSame([true, true], array_column(array_slice($bp->fields('notice'), 1, 2), 'required'));
        }
    }

    public function test_settling_leaves_it_empty_and_never_borrows_the_applicants_department(): void
    {
        [$once] = DocRules::settle($this->bp($this->broken()));
        [$twice] = DocRules::settle($once);
        foreach ([$once, $twice] as $bp) {
            $this->assertSame(['t1', 't4'], array_values(array_intersect(['t1', 't2', 't3', 't4'], array_keys($this->published($bp)))));
            $this->assertSame(['受领部门', '整改责任人'], DocRules::fillLater($bp, DocRules::all($bp)[0]));
        }
        // 从头自动对应（新生成的系统）也一样
        [$fresh] = DocRules::settle($this->bp([]));
        $this->assertSame(['t1', 't4'], array_keys($this->published($fresh)));
        // 自动对应关着的规则：推出来的那一条也去掉，下一次不会又补回来
        [$fixed] = DocRules::settle($this->bp($this->broken(), autoMap: false));
        [$fixed] = DocRules::settle($fixed);
        $this->assertArrayNotHasKey('t2', $this->published($fixed));
    }

    public function test_the_card_says_which_ones_the_receiver_fills(): void
    {
        $bp = $this->bp($this->broken());
        $text = DocRules::describe($bp, DocRules::normalize($bp, DocRules::all($bp)[0]));
        $this->assertStringContainsString('「受领部门」「整改责任人」由他补齐了才提交得了', $text);
        $this->assertStringNotContainsString('「受领部门」填「整改责任人」的部门', $text);
    }

    public function test_a_direct_submit_rule_is_reported_as_not_ready(): void
    {
        $bp = $this->bp($this->broken(), 'submit');
        $this->assertStringContainsString('受领部门、整改责任人', implode('', DocRuleCheck::problems($bp, DocRules::all($bp)[0])));
        [$settled] = DocRules::settle($bp);
        $this->assertSame(['受领部门', '整改责任人'], DocRules::all($settled)[0]['missing']);
        $this->assertSame([], DocRules::ready($settled));
    }

    public function test_an_approver_never_gets_a_value(): void
    {
        foreach (['auto', 'chat'] as $by) {
            $bp = $this->bp($this->broken($by));
            [$settled, $notes] = DocRules::settle($bp);
            foreach ([$bp, $settled] as $b) {
                $this->assertArrayNotHasKey('t3', $this->published($b));
            }
            $this->assertSame($by === 'chat', str_contains(implode('', $notes), '「整改责任人」是隐患整改通知单的审批人'));
        }
    }

    public function test_other_rules_stay_exactly_the_same(): void
    {
        $own = ['kind' => 'member_dept', 'of' => 't4'];
        // 申请部门：照申请人填，和谁审批没关系
        [$bp] = DocRules::settle($this->bp([], 'draft', '申请部门'));
        $this->assertSame($own, $this->published($bp)['t2']);
        // 责任人不是审批人：责任人照带，部门照他填
        [$bp] = DocRules::settle($this->bp($this->broken('chat'), 'draft', '受领部门', false));
        $this->assertSame(['kind' => 'member_dept', 'of' => 't3'], $this->published($bp)['t2']);
        $this->assertSame(['kind' => 'root', 'field' => 's1'], $this->published($bp)['t3']);
        $this->assertSame([], array_filter(FlowReview::check($bp), static fn (array $f): bool => $f['rule'] === 'guessed_empty'));
    }

    public function test_the_review_reports_a_guess_with_nothing_to_guess_from(): void
    {
        // 责任人不是审批人，但没有来源；部门还照他填
        foreach (['draft', 'submit'] as $mode) {
            $bp = $this->bp([$this->map('t1', ['kind' => 'root', 'field' => 's2'], 'chat'), $this->map('t2', ['kind' => 'member_dept', 'of' => 't3'], 'chat')], $mode, '受领部门', false);
            $found = array_values(array_filter(FlowReview::check($bp), static fn (array $f): bool => $f['rule'] === 'guessed_empty'));
            $this->assertCount(1, $found);
            $this->assertStringContainsString('「受领部门」要照「整改责任人」的部门填，但「整改责任人」生成时是空的，这张单会生成不出来', $found[0]['text']);

            $fixed = ReviewFixes::apply($bp, $found[0]);
            $this->assertSame([], array_filter(FlowReview::check($fixed), static fn (array $f): bool => $f['rule'] === 'guessed_empty'));
            $this->assertSame('draft', DocRules::all($fixed)[0]['submit_mode']);
            [$again] = DocRules::settle($fixed);
            $this->assertArrayNotHasKey('t2', $this->published($again));
        }
    }
}
