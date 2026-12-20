<?php

namespace Tests\Unit\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\Plan\PlanReconciler;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Models\AiGenProposal;
use Tests\Fixtures\plan\InspectionFixture;
use Tests\TestCase;

/**
 * T-A11：和原型对账——全对上、少了一项、多了一项；audit.plan 的结构；文字插在「撤回」提示前。
 */
class PlanReconcilerTest extends TestCase
{
    private function preview(Blueprint $base, Blueprint $cand): array
    {
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);

        return PlanPreview::build(PlanDiff::compute($base, $cand, $before, $after, false), $before, $after, false, new AiGenProposal(['analysis_json' => []]));
    }

    public function test_all_matched(): void
    {
        $base = InspectionFixture::base();
        $cand = InspectionFixture::candidate(true);
        $r = PlanReconciler::reconcile(5, $this->preview($base, $cand), $base, $cand, false);

        $this->assertSame(5, $r['audit']['plan_id']);
        $this->assertSame($r['audit']['expected'], $r['audit']['matched']);
        $this->assertGreaterThan(0, $r['audit']['expected']);
        $this->assertSame([], $r['audit']['extra']);
        foreach (['plan_id', 'expected', 'matched', 'by_form', 'extra', 'estimated_forms'] as $key) {
            $this->assertArrayHasKey($key, $r['audit']);
        }
        $this->assertContains('col_recheck', $r['audit']['estimated_forms']);
        foreach ($r['audit']['by_form'] as $f) {
            $this->assertSame(['form', 'name', 'expected', 'matched', 'missing', 'extra'], array_keys($f));
        }
        $this->assertStringContainsString('都改好了', $r['text']);
    }

    public function test_one_missing_and_one_extra(): void
    {
        $base = InspectionFixture::base();
        $cand = InspectionFixture::candidate(true);
        $preview = $this->preview($base, $cand);

        // 实际：巡检单的「备注」没删（少一项）；门店档案多了一项（原型里没有）
        $arr = $cand->toArray();
        $arr['forms']['col_inspect']['fieldSchema'][] = InspectionFixture::f('fld_ins_remark', 'remark', '备注', 'textarea');
        $arr['forms']['col_store']['fieldSchema'][] = InspectionFixture::f('fld_st_phone', 'phone', '门店电话', 'input_text');
        $r = PlanReconciler::reconcile(5, $preview, $base, Blueprint::fromArray($arr), false);

        $this->assertLessThan($r['audit']['expected'], $r['audit']['matched']);
        $inspect = array_values(array_filter($r['audit']['by_form'], static fn (array $f): bool => $f['form'] === 'col_inspect'))[0];
        $this->assertContains('col_inspect:fld_ins_remark', array_column($inspect['missing'], 'item'));
        $this->assertContains('col_store:fld_st_phone', array_column($r['audit']['extra'], 'item'));
        $this->assertStringContainsString('这次改好了', $r['text']);
        $this->assertStringContainsString('「备注」这次没', $r['text']);
        $this->assertStringContainsString('另外多改了原型里没有的：', $r['text']);
        $this->assertStringContainsString('门店档案的「门店电话」也', $r['text']);
        $this->assertDoesNotMatchRegularExpression('/fld_|col_/', $r['text']);

        $reply = '已按方案改好。'.ExecutionReport::UNDO_HINT;
        $merged = PlanReconciler::insertInto($reply, $r['text']);
        $this->assertStringEndsWith(ExecutionReport::UNDO_HINT, $merged);
        $this->assertStringContainsString('和原型对账', $merged);
    }
}
