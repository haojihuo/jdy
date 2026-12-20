<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\NoApprovalWish;
use App\Domain\Generation\Modify\Ops\DocRuleDiff;
use Tests\TestCase;

/**
 * F2（2026-12-18）狠测修复复测（product/cube-ai-design/狠测修复复测-20261218.md）：
 *  - M2 残留：会话 40 改看板，回复把库里早有的推断规则列成「这次实际改了」；
 *  - M4：会话 40（原话「不要审批流程」）「巡检不合格自动生成整改单」主方案仍是新建要审批的确认单。
 * 夹具 tests/Fixtures/f2s40：会话 40 蓝图 610（方案 60 之前）/ 645（方案 62 之前）、方案 60 的 ops、方案 62 模型原样给的方案。
 */
class Retest18Test extends TestCase
{
    private const INTENT = '我们是连锁餐饮，要一个门店巡检整改的系统，就三张表。不要别的表，不要审批流程，其他都按你推荐的来，直接弄。';

    /** M2：规则内容没变、只是键顺序不同（库里读回 vs 补丁器重建），不算改了 */
    public function test_m2_dashboard_change_does_not_list_the_old_inferred_rule(): void
    {
        $before = $this->bp('blueprint-610');
        $ops = json_decode((string) file_get_contents(base_path('tests/Fixtures/f2s40/proposal-60-ops.json')), true);
        $r = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog, published: true))->apply($before, $ops);
        $after = $r['blueprint'];

        $this->assertSame([], DocRuleDiff::items($before, $after));
        $lines = ChangeDiff::between($before, $after)->lines();
        $this->assertSame([], array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, '自动生成单据'))), implode("\n", $lines));
    }

    /** M2：真改了（条件变了）照样列 */
    public function test_m2_real_rule_change_is_still_listed(): void
    {
        $before = $this->bp('blueprint-610');
        $rules = DocRules::all($before);
        $rules[0]['conditions'] = [];
        $after = DocRules::put($before, $rules);

        $this->assertSame(['changed'], array_column(DocRuleDiff::items($before, $after), 'kind'));
    }

    /** M4：规则已经有了 → 不出新建确认单的方案，照实说已有、列表勾选批量生成，审批只是不推荐的备选 */
    public function test_m4_existing_rule_no_approval_form(): void
    {
        $model = $this->proposal62();
        $out = NoApprovalWish::hold($this->bp('blueprint-645'), self::INTENT, $model['instruction'], [], $model);

        $this->assertTrue($out['nothing_doable'] ?? false);
        $this->assertSame([], $out['ops']);
        $this->assertStringContainsString('不新建要审批的单据', $out['analysis']);
        $this->assertStringContainsString('巡检单 → 整改单', $out['analysis']);
        $this->assertStringContainsString('不推荐', $out['analysis']);
    }

    /** M4：还没有规则 → 主方案换成草稿生成规则（手工勾选生成、存草稿、按「巡检结果」不合格），没有新建的审批单据 */
    public function test_m4_no_rule_yet_becomes_a_draft_rule(): void
    {
        $current = DocRules::put($this->bp('blueprint-645'), []);
        $model = $this->proposal62();
        $out = NoApprovalWish::hold($current, self::INTENT, $model['instruction'], [], $model);

        $this->assertArrayNotHasKey('nothing_doable', $out);
        $this->assertSame(['set_doc_rule'], array_column($out['ops'], 'op'));
        $this->assertSame('frm_node_3', $out['ops'][0]['formKey']);
        $this->assertSame('frm_node_4', $out['ops'][0]['to']);
        $this->assertSame('manual', $out['ops'][0]['when']);
        $this->assertSame('draft', $out['ops'][0]['submit']);
        $this->assertSame('巡检结果', $out['ops'][0]['only_if'][0]['field'] ?? null);
        $this->assertSame([], $out['questions']);
        $this->assertStringNotContainsString('巡检确认单（推荐）', json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertStringStartsWith('您说过不要审批流程', $out['analysis']);

        $r = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog, published: true))->apply($current, $out['ops']);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $rule = DocRules::between($r['blueprint'], 'frm_node_3', 'frm_node_4');
        $this->assertNotNull($rule);
        $this->assertSame('manual', $rule['trigger']);
        $this->assertSame('draft', $rule['submit_mode']);
        $this->assertFalse($r['blueprint']->isFormColumn('frm_inspect_confirm'));
    }

    /** 客户这次自己要审批 / 答题选了要：不动 */
    public function test_m4_customer_asking_for_approval_is_respected(): void
    {
        $model = $this->proposal62();
        $current = $this->bp('blueprint-645');

        $this->assertSame($model, NoApprovalWish::hold($current, self::INTENT, '那就加一张要审批的确认单吧', [], $model));
        $this->assertSame($model, NoApprovalWish::hold($current, self::INTENT, $model['instruction'], ['q1' => '要，新建确认单，上级确认通过后自动出整改单（推荐）'], $model));
        // 从没说过不要审批
        $this->assertSame($model, NoApprovalWish::hold($current, '要一个门店巡检整改的系统', $model['instruction'], [], $model));
    }

    public function test_no_approval_wording(): void
    {
        foreach (['不要审批流程', '不用审批', '别搞审批', '不需要审核'] as $s) {
            $this->assertTrue(NoApprovalWish::said($s), $s);
        }
        foreach (['审批要三个人签', '要审批', '事故报告要总经理审批'] as $s) {
            $this->assertFalse(NoApprovalWish::said($s), $s);
        }
    }

    private function bp(string $name): Blueprint
    {
        return Blueprint::fromArray(json_decode((string) file_get_contents(base_path('tests/Fixtures/f2s40/'.$name.'.json')), true));
    }

    private function proposal62(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/f2s40/proposal-62.json')), true);
    }
}
