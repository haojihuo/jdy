<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Services\DefinitionService;
use Database\Seeders\FlowSeeder;
use Illuminate\Support\Facades\DB;

/**
 * W5（Y §4 遗留）：
 *   ① POST /memberships/{id}/exit 填的原因预填进退出流程「填写原因」表单；
 *   ② 前端提交前查 GET /flow/eligibility 依赖的字段：门槛不满足时 passed=false 且 block_apply=true（入驻、升级）；
 *   ⑤ SW_STD_JOIN 种子新版本：v1（已发布）不变，追加 v2（含平台审核节点）；重复 seed 幂等；平台有草稿 / 新版本时不插队。
 */
class W5LegacyFlowTest extends FlowTestCase
{
    // ---------------- ① 退出原因预填 ----------------

    public function test_exit_reason_is_prefilled_into_reason_form(): void
    {
        $mid = $this->activeMembership(self::CO, 'SW_SP', 'SW_CERT');
        $this->co('POST', "memberships/{$mid}/exit", ['reason' => '业务方向调整'])->assertOk();
        $i = DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'exit')->first();
        $run = $this->currentRun($i->instance_no);
        $this->assertSame('reason', $run->node_id);

        $page = $this->co('GET', "flow/applications/{$i->instance_no}/nodes/{$run->id}")->assertOk();
        $page->assertJsonPath('data.prefill.source', 'apply')
            ->assertJsonPath('data.prefill.data.values.reason', '业务方向调整');
        // 只是初值：没有写进 draft / data（伙伴暂存和提交的语义不变）
        $this->assertNull($page->json('data.draft'));
        $this->assertNull($page->json('data.data'));

        // 前端把 prefill.data 原样提交即可通过表单校验
        $this->submitCurrent($i->instance_no, (array) $page->json('data.prefill.data'))->assertOk();
        $this->assertSame('review', $this->currentRun($i->instance_no)->node_id);
    }

    public function test_previous_submission_wins_over_apply_reason(): void
    {
        $mid = $this->activeMembership(self::CO, 'SW_SP', 'SW_CERT');
        $this->co('POST', "memberships/{$mid}/exit", ['reason' => '原因甲'])->assertOk();
        $i = DB::table('pf_instances')->where('membership_id', $mid)->where('purpose', 'exit')->first();
        $this->submitCurrent($i->instance_no, ['values' => ['reason' => '原因乙']])->assertOk();
        // 平台退回到「填写原因」：带出的是上次提交的内容，而不是发起时的原因
        $this->review($i->instance_no, 'return', ['target_node_id' => 'reason', 'comment' => '请补充'])->assertOk();
        $run = $this->currentRun($i->instance_no);
        $this->assertSame('reason', $run->node_id);
        $this->co('GET', "flow/applications/{$i->instance_no}/nodes/{$run->id}")->assertOk()
            ->assertJsonPath('data.prefill.source', 'previous')
            ->assertJsonPath('data.prefill.data.values.reason', '原因乙');
    }

    // ---------------- ② block_apply（前端提交前复查依赖的接口契约） ----------------

    public function test_eligibility_reports_block_apply_for_onboard_and_upgrade(): void
    {
        $this->metrics->set(self::CO, ['login_days_streak' => 3]);
        $this->co('GET', 'flow/eligibility?role_type_code=SW_SP&plan_code=SW_CERT&purpose=onboard')->assertOk()
            ->assertJsonPath('data.passed', false)->assertJsonPath('data.block_apply', true);
        // 不满足时真的提交也会被服务端拦下（前端复查只是提前告诉用户）
        $this->co('POST', 'memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_CERT'])->assertStatus(412)->assertJsonPath('code', 'ELIGIBILITY_NOT_MET');

        // 升级：A 不在入口过门槛（流程异步撤销），所以前端必须先看这个接口
        $this->activeMembership(self::CO, 'SW_SP', 'SW_STD');
        $this->co('GET', 'flow/eligibility?role_type_code=SW_SP&plan_code=SW_CERT&purpose=upgrade')->assertOk()
            ->assertJsonPath('data.passed', false)->assertJsonPath('data.block_apply', true);

        $this->metrics->set(self::CO, ['login_days_streak' => 40]);
        $this->co('GET', 'flow/eligibility?role_type_code=SW_SP&plan_code=SW_CERT&purpose=upgrade')->assertOk()
            ->assertJsonPath('data.passed', true);
    }

    // ---------------- ⑤ SW_STD_JOIN 种子新版本 ----------------

    private function versions(string $code = 'SW_STD_JOIN'): array
    {
        return DB::table('pf_flow_versions')->where('flow_code', $code)->orderBy('version')->get()->map(fn ($v) => (array) $v)->all();
    }

    private function nodeTypes(array $row): array
    {
        return array_column(json_decode((string) $row['graph_json'], true)['nodes'], 'type');
    }

    public function test_seed_adds_new_version_with_review_and_keeps_v1(): void
    {
        $rows = $this->versions();
        $this->assertCount(2, $rows);
        [$v1, $v2] = $rows;
        // v1：原样的已发布版本（自查即通过，没有审核节点）
        $this->assertSame(1, (int) $v1['version']);
        $this->assertSame('published', $v1['status']);
        $this->assertNotContains('review', $this->nodeTypes($v1));
        // v2：新种子版本，含平台审核节点，默认是草稿（平台确认后发布）
        $this->assertSame(2, (int) $v2['version']);
        $this->assertSame(FlowSeeder::UPGRADE_STATUS, $v2['status']);
        $this->assertSame(['start', 'self_check', 'review', 'end_pass'], $this->nodeTypes($v2));
        $review = collect(json_decode((string) $v2['graph_json'], true)['nodes'])->firstWhere('type', 'review');
        $this->assertSame(FlowSeeder::REVIEW_POST, $review['config']['post_code']);

        // 重复 seed：幂等，已存在的版本一个字节都不变
        $this->seed(FlowSeeder::class);
        $this->seed(FlowSeeder::class);
        $this->assertSame($rows, $this->versions());
        $this->assertSame([], (new FlowSeeder())->applyUpgrades());
    }

    public function test_platform_publishes_seed_draft_then_standard_join_needs_review(): void
    {
        $this->fillAgreements();
        $v1 = $this->versions()[0];
        $this->adm('POST', 'flows/SW_STD_JOIN/publish')->assertOk()->assertJsonPath('data.version', 2);
        $this->assertSame(2, (int) app(DefinitionService::class)->liveVersion('SW_STD_JOIN')->version);
        $this->assertSame($v1, $this->versions()[0], '发布新版本不改 v1');

        [$mid, $i] = $this->apply('SW_STD');
        $this->assertSame(2, (int) $i->flow_version);
        DB::table('pf_node_runs')->where('id', $this->currentRun($i->instance_no)->id)->update(['entered_at' => now()->subMinute()]);
        $this->submitCurrent($i->instance_no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk();
        $this->assertSame('review', $this->currentRun($i->instance_no)->node_id);
        $this->assertSame('ONBOARDING', $this->mstatus($mid));
        $this->review($i->instance_no)->assertOk();
        $this->assertSame('approved', $this->inst($i->instance_no)->status);
        $this->assertSame('ACTIVE', $this->mstatus($mid));

        // 发布后再跑 seed 不再追加
        $this->seed(FlowSeeder::class);
        $this->assertCount(2, $this->versions());
    }

    public function test_published_mode_appends_live_version_and_is_idempotent(): void
    {
        DB::table('pf_flow_versions')->where('flow_code', 'SW_STD_JOIN')->where('version', 2)->delete();
        $v1 = $this->versions()[0];
        $this->assertSame(['SW_STD_JOIN@2'], (new FlowSeeder())->applyUpgrades('published'));
        $this->assertSame([], (new FlowSeeder())->applyUpgrades('published'));
        $rows = $this->versions();
        $this->assertCount(2, $rows);
        $this->assertSame($v1, $rows[0]);
        $this->assertSame('published', $rows[1]['status']);
        $this->assertNotEmpty($rows[1]['compiled_json']);
        $this->assertSame(2, (int) app(DefinitionService::class)->liveVersion('SW_STD_JOIN')->version);
    }

    public function test_seed_does_not_jump_platform_draft_or_newer_version(): void
    {
        // 平台自己已在改（有草稿）：不插队
        DB::table('pf_flow_versions')->where('flow_code', 'SW_STD_JOIN')->where('version', 2)->delete();
        app(DefinitionService::class)->draft('SW_STD_JOIN', 901);
        $before = $this->versions();
        $this->assertSame([], (new FlowSeeder())->applyUpgrades('published'));
        $this->assertSame($before, $this->versions());

        // 平台已发布过更高版本：不追加
        $this->adm('POST', 'flows/SW_STD_JOIN/publish')->assertOk();
        $before = $this->versions();
        $this->seed(FlowSeeder::class);
        $this->assertSame($before, $this->versions());
    }
}
