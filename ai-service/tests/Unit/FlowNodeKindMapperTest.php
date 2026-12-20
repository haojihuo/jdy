<?php

namespace Tests\Unit;

use App\Publish\Sync\FlowNodeKindMapper;
use PHPUnit\Framework\TestCase;

/** 需求 4：蓝图里的告知确认 / 下发办理 / 向下来源补成平台流程 JSON */
class FlowNodeKindMapperTest extends TestCase
{
    private function buttons(array $node): array
    {
        $out = [];
        foreach ($node['buttons'] as $b) {
            $out[$b['key']] = [$b['label'], $b['enabled']];
        }

        return $out;
    }

    public function test_notify_type_becomes_approval_with_kind_and_buttons(): void
    {
        $r = FlowNodeKindMapper::normalize(['nodes' => [
            ['id' => 'n1', 'type' => 'notify', 'name' => '店长确认', 'approver' => ['mode' => 'member', 'members' => [['id' => '7', 'name' => 'A']], 'strategy' => 'any'],
                'notify' => ['commentRequired' => true, 'deadlineHours' => 99999, 'onTimeout' => 'autoPass']],
        ]]);
        $n = $r['flow']['nodes'][0];
        $this->assertSame('approval', $n['type']);
        $this->assertSame('notify', $n['kind']);
        $this->assertSame('any', $n['approver']['strategy']);
        $this->assertSame(['确认收到', true], $this->buttons($n)['approve']);
        $this->assertFalse($this->buttons($n)['reject'][1]);
        $this->assertFalse($this->buttons($n)['transfer'][1]);
        $this->assertSame(['commentRequired' => true, 'deadlineHours' => 8760, 'onTimeout' => 'autoPass', 'escalateMembers' => []], $n['notify']);
        $this->assertSame('pause', $n['advanced']['emptyPolicy']);
        $this->assertCount(1, $r['flow']['nodes']);
        $this->assertSame([], $r['notes']);
    }

    public function test_handle_adds_back_to_initiator_once(): void
    {
        $r = FlowNodeKindMapper::normalize(['flow' => ['nodes' => [
            ['id' => 'h1', 'type' => 'approval', 'kind' => 'handle', 'approver' => ['mode' => 'subordinates']],
        ]]]);
        $nodes = $r['flow']['flow']['nodes'];
        $this->assertCount(2, $nodes);
        $this->assertSame('handle', $nodes[0]['kind']);
        $this->assertSame('childLeaders', $nodes[0]['approver']['subordinateScope']);
        $this->assertFalse($nodes[0]['approver']['includeChildDepts']);
        $this->assertSame(['退回给发起人', true], $this->buttons($nodes[0])['rollback']);
        $this->assertSame('initiator', $nodes[1]['approver']['mode']);
        $this->assertSame('发起人验收', $nodes[1]['name']);

        // 再跑一遍不会再加一个验收节点
        $again = FlowNodeKindMapper::normalize($r['flow']);
        $this->assertCount(2, $again['flow']['flow']['nodes']);
        $this->assertSame($r['flow'], $again['flow']);
    }

    public function test_handle_without_back_and_nested_branch(): void
    {
        $r = FlowNodeKindMapper::normalize(['nodes' => [
            ['id' => 'c1', 'type' => 'condition', 'branches' => [
                ['id' => 'b1', 'children' => [['id' => 'h2', 'type' => 'handle', 'backToInitiator' => false, 'approver' => ['mode' => 'initiator']]]],
            ]],
        ]]);
        $children = $r['flow']['nodes'][0]['branches'][0]['children'];
        $this->assertCount(1, $children);
        $this->assertSame('handle', $children[0]['kind']);
        $this->assertArrayNotHasKey('backToInitiator', $children[0]);
    }

    public function test_dept_names_resolved_and_missing_reported(): void
    {
        $lookup = static fn (string $name): ?array => $name === '门店A' ? ['id' => 3, 'name' => '门店A'] : null;
        $r = FlowNodeKindMapper::normalize(['nodes' => [
            ['id' => 'n1', 'type' => 'notify', 'approver' => ['mode' => 'deptMembers', 'deptNames' => ['门店A', '火星分部'], 'deptPick' => 'leaders']],
        ]], $lookup);
        $a = $r['flow']['nodes'][0]['approver'];
        $this->assertSame([['id' => '3', 'name' => '门店A']], $a['depts']);
        $this->assertSame('leaders', $a['deptPick']);
        $this->assertArrayNotHasKey('deptNames', $a);
        $this->assertSame('flow.dept_not_found', $r['notes'][0]['code']);
        $this->assertStringContainsString('火星分部', $r['notes'][0]['message']);
    }

    public function test_escalate_without_members_falls_back_to_remind(): void
    {
        $r = FlowNodeKindMapper::normalize(['nodes' => [
            ['id' => 'n1', 'type' => 'notify', 'notify' => ['onTimeout' => 'escalate', 'deadlineHours' => 24]],
        ]]);
        $this->assertSame('remind', $r['flow']['nodes'][0]['notify']['onTimeout']);
        $this->assertSame('flow.escalate_without_members', $r['notes'][0]['code']);
    }

    public function test_plain_approval_untouched_and_uses_kinds(): void
    {
        $plain = ['nodes' => [['id' => 'a1', 'type' => 'approval', 'name' => '主管审批',
            'approver' => ['mode' => 'deptLeader', 'deptLeaderLevel' => 2, 'strategy' => 'all'],
            'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]]]]];
        $r = FlowNodeKindMapper::normalize($plain);
        $n = $r['flow']['nodes'][0];
        $this->assertArrayNotHasKey('kind', $n);
        $this->assertArrayNotHasKey('notify', $n);
        $this->assertSame(2, $n['approver']['deptLeaderLevel']);
        $this->assertCount(1, $n['buttons']);
        $this->assertFalse(FlowNodeKindMapper::usesKinds($plain));
        $this->assertTrue(FlowNodeKindMapper::usesKinds(['nodes' => [['type' => 'approval', 'approver' => ['mode' => 'subordinates']]]]));
    }
}
