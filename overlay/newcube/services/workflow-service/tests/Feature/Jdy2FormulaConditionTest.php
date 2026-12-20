<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ConditionEvaluator;
use Tests\TestCase;

/** jdy2 overlay（XI，S05-02）：审批条件用表单服务核对过的公式值 */
class Jdy2FormulaConditionTest extends TestCase
{
    private function branch(array $formula, array $data, string $field = 'amt', bool $sub = false): string
    {
        $map = ['codes' => ['amt' => 'k_amt', 'sub' => 'k_sub'], 'subforms' => ['sub' => 'lines']] + ($formula ? ['formula' => $formula] : []);
        $node = ['id' => 'c', 'type' => 'condition', 'branches' => [
            ['id' => 'gm', 'priority' => 1, 'condition' => ['logic' => 'all', 'rules' => [['fieldId' => $field, 'isSubfield' => $sub, 'operator' => 'gt', 'value' => '1000']]]],
            ['id' => 'other', 'priority' => 9, 'isDefault' => true],
        ]];

        return (new ConditionEvaluator)->matchBranch($node, ApprovalFormValues::of($data, (string) json_encode($map)))['branch']['id'];
    }

    public function test_forged_total_does_not_change_the_route(): void
    {
        $this->assertSame('other', $this->branch([], ['k_amt' => 1]), '表单服务没有核对时按原来的办法');
        $this->assertSame('gm', $this->branch(['v' => 1, 'values' => ['amt' => 10000]], ['k_amt' => 1]));
        $this->assertSame('gm', $this->branch(['v' => 1, 'rows' => ['lines' => [1 => ['sub' => 5000]]]], ['_subforms' => ['lines' => [['k_sub' => 1], ['k_sub' => 2]]]], 'sub', true));
    }

    public function test_unverified_field_never_passes_silently(): void
    {
        $this->expectException(\App\Jdy2\NoBranchMatched::class);
        $this->branch(['v' => 1, 'unverified' => ['amt']], ['k_amt' => 1]);
    }

    public function test_unrelated_unverified_field_is_ignored(): void
    {
        $this->assertSame('gm', $this->branch(['v' => 1, 'unverified' => ['zzz']], ['k_amt' => 2000]));
    }
}
