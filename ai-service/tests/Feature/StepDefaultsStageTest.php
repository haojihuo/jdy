<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Followthrough\ApprovalWish;
use App\Domain\Generation\Followthrough\StepDefaults;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksStepSystems;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/** 三套带审批的系统从头生成：审批步骤出厂就能填、找不到人先停住、能退回；以前的系统和不带审批的系统不受影响 */
class StepDefaultsStageTest extends TestCase
{
    use RefreshDatabase, WalksStepSystems;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, list<string>> 步骤名 => 能填的项名 */
    private function given(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->approvalFlows() as $flow) {
            $labels = array_column($bp->fields($flow['__columnKey']), 'label', 'id');
            foreach (ApprovalWish::approvalNodes($flow['flow']['nodes']) as $n) {
                $this->assertTrue(StepDefaults::canRollback($n), $n['name']);
                $this->assertFalse(StepDefaults::skips($n), $n['name']);
                $out[$n['id'].$n['name']] = array_map(static fn (string $id): string => $labels[$id], StepDefaults::editable($n));
            }
        }

        return $out;
    }

    private function requiredOf(Blueprint $bp, string $form): array
    {
        return array_values(array_column(array_filter($bp->fields($form), static fn (array $f): bool => ($f['required'] ?? false) === true), 'label'));
    }

    public function test_expense(): void
    {
        $bp = $this->blueprintOf($this->generateStepSystem('expense'));
        $given = $this->given($bp);

        $all = array_merge(...array_values($given));
        $this->assertContains('审批意见', $all);
        $this->assertSame([], array_diff($all, ['审批意见', '总经理意见']), '金额、评分、申请人填的都不能放开');
        $this->assertNotContains('审批意见', $this->requiredOf($bp, 'frm_expense'));
        $this->assertContains('报销事由', $this->requiredOf($bp, 'frm_expense'));
        $this->assertContains('approval.dept_head_needed', array_column($bp->get('artifact_notes'), 'code'));
    }

    public function test_hazard(): void
    {
        $bp = $this->blueprintOf($this->generateStepSystem('hazard'));

        $this->assertSame([['整改结果', '整改后照片'], ['验收结论', '验收说明']], array_values($this->given($bp)));
        $this->assertSame(['隐患描述', '整改要求', '整改责任人', '验收人'], $this->requiredOf($bp, 'frm_hazard'));
    }

    public function test_purchase(): void
    {
        $bp = $this->blueprintOf($this->generateStepSystem('purchase'));

        $this->assertSame([[], ['部门负责人意见', '审批意见']], array_values($this->given($bp)));
    }

    public function test_a_system_without_approval_only_gains_the_internal_mark(): void
    {
        $bp = $this->blueprintOf($this->generateStepSystem('plain'));

        $this->assertSame(1, $bp->get(StepDefaults::MARK));
        $this->assertSame(['审批意见', '客户名称'], collect($this->requiredOf($bp, 'frm_customer'))->sort()->values()->all());
        $this->assertSame([], array_filter((array) $bp->get('artifact_notes', []), static fn (array $n): bool => str_starts_with((string) $n['code'], 'approval.step')));
    }

    public function test_reexpand_keeps_it_and_does_not_report_a_change(): void
    {
        $session = $this->generateStepSystem('hazard');
        $first = $this->blueprintOf($session);
        $this->app->make(ArtifactsService::class)->reexpand($session, 42);
        $again = $this->blueprintOf($session->refresh());

        $this->assertSame($first->approvalFlows(), $again->approvalFlows());
        $this->assertSame($first->forms(), $again->forms());

        // 节点还没展开时的改动预览，不能说成「不再能退回」
        $flows = $first->approvalFlows();
        $flows[0]['flow']['nodes'] = [];
        $nodes = ChangeDiff::nodesOf($flows[0], $first->with('approval_flows', $flows), 'frm_hazard', $this->app->make(PatternCatalog::class));
        $this->assertSame(ApprovalWish::approvalNodes($first->approvalFlows()[0]['flow']['nodes']), $nodes);
    }

    /** 对话里新加一步按上级审的：老写法给的是「跳过」、没有退回，要一样补上；换审批人不会把「停住」改回去 */
    public function test_a_step_added_later_gets_the_same_defaults(): void
    {
        $before = $this->blueprintOf($this->generateStepSystem('purchase'));
        $flows = $before->approvalFlows();
        $new = $flows[0]['flow']['nodes'][0];
        $new['id'] = 'appr_9';
        $new['name'] = '总经理审批';
        $new['approver']['deptLeaderLevel'] = 3;
        $new['advanced']['emptyPolicy'] = 'skip';
        $new['buttons'] = array_values(array_filter($new['buttons'], static fn (array $b): bool => $b['key'] !== 'rollback'));
        $flows[0]['flow']['nodes'][] = $new;
        $r = StepDefaults::apply($before->with('approval_flows', $flows), $before);
        $nodes = $r['blueprint']->approvalFlows()[0]['flow']['nodes'];

        $this->assertFalse(StepDefaults::skips($nodes[2]));
        $this->assertTrue(StepDefaults::canRollback($nodes[2]));
        $this->assertSame(array_slice($before->approvalFlows()[0]['flow']['nodes'], 0, 2), array_slice($nodes, 0, 2), '原来的步骤不动');
        $this->assertContains('approval.dept_head_needed', array_column($r['notes'], 'code'));
    }

    /** 以前生成的系统（没有标记）重新展开、人工改审批，都和原来一样 */
    public function test_an_old_system_stays_exactly_as_it_was(): void
    {
        $session = $this->generateStepSystem('hazard');
        $old = $this->asOld($session);

        $service = $this->app->make(ArtifactsService::class);
        $service->reexpand($session->refresh(), 42);
        $after = $this->blueprintOf($session->refresh());
        $this->assertSame($old->approvalFlows(), $after->approvalFlows());
        $this->assertSame($old->forms(), $after->forms());
        $this->assertNull($after->get(StepDefaults::MARK));

        $session->update(['stage' => Stage::Artifacts]);
        $service->update($session->refresh(), self::stepSystems()['hazard']['flows'], [], false, 42);
        $this->assertSame($old->approvalFlows()[0]['flow'], $this->blueprintOf($session->refresh())->approvalFlows()[0]['flow']);
    }

    /** 把刚生成的还原成 2026-12-25 以前的样子 */
    private function asOld(AiGenSession $session): Blueprint
    {
        $raw = $this->blueprintOf($session)->toArray();
        unset($raw[StepDefaults::MARK]);
        foreach ($raw['approval_flows'] as &$flow) {
            $flow['flow']['nodes'] = StepDefaults::walk($flow['flow']['nodes'], static function (array $n): array {
                $n['fields'] = [];
                $n['buttons'] = array_values(array_filter($n['buttons'], static fn (array $b): bool => $b['key'] !== 'rollback'));

                return $n;
            });
        }
        unset($flow);
        foreach ($raw['forms']['frm_hazard']['fieldSchema'] as &$f) {
            $f['required'] = $f['required'] || in_array($f['label'], ['整改结果', '验收结论'], true);
        }
        unset($f);
        $old = Blueprint::fromArray($raw);
        $this->app->make(BlueprintRepository::class)->save($session, Stage::Artifacts, $old, 'ai', 42);

        return $this->blueprintOf($session->refresh());
    }
}
