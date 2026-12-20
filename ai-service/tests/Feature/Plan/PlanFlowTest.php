<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\Plan\PlanService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenMessage;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\plan\InspectionFixture;
use Tests\TestCase;

/**
 * 计划模式全过程（契约 43 · 11 T-A1/2/7/8/10/13/14/18）。模型一律用 FakeDeepSeekClient，平台一律打桩。
 * T-A3（QUICK_EDIT 在计划模式下也出方案卡）在 PlanMergeTest（D3-1～D3-5 接上后）。
 */
class PlanFlowTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    /** @var list<string> */
    private array $platformCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $r) {
            $this->platformCalls[] = $r->method().' '.$r->url();

            return Http::response([], 404);
        });
    }

    private function writes(): array
    {
        return array_values(array_filter($this->platformCalls, static fn (string $c): bool => ! str_starts_with($c, 'GET ')));
    }

    public function test_sample_json_files_are_valid_and_match_the_contract_shape(): void
    {
        $preview = json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/preview.sample.json')), true, 512, JSON_THROW_ON_ERROR);
        $impact = json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/impact.sample.json')), true, 512, JSON_THROW_ON_ERROR);

        foreach (['plan', 'headline', 'counts', 'invalid', 'cards', 'links', 'forms', 'coverage'] as $key) {
            $this->assertArrayHasKey($key, $preview['data']);
        }
        foreach (['records', 'items', 'flows', 'platform'] as $key) {
            $this->assertArrayHasKey($key, $impact['data']);
        }
        // 实际返回的 /impact 至少有样例里的每个键
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $live = $this->getJson($this->base($s->id, $p->id).'/impact', $this->headers())->assertOk()->json('data');
        foreach (array_keys($impact['data']) as $key) {
            $this->assertArrayHasKey($key, $live, "impact 缺 {$key}");
        }
    }

    /** T-A1 + T-A7 + T-A8：出方案、看原型、处理会失效、改进、放弃——蓝图版本、工作稿、平台写入都不变 */
    public function test_the_whole_plan_flow_never_touches_the_blueprint_or_the_platform(): void
    {
        $s = $this->readySession(published: true);
        $p = $this->proposalDroppingRemark($s);
        $versions = AiGenBlueprint::query()->where('session_id', $s->id)->count();
        $working = $s->working_json;

        // 看原型：懒建计划；有一项会失效，不能直接做
        $data = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertFalse($data['plan']['can_accept']);
        $this->assertSame(['invalid'], $data['plan']['blocked_by']);
        $this->assertSame(1, $data['counts']['invalid']);
        $item = $data['invalid'][0];
        $this->assertSame(['col_fix', 'carry'], [$item['form'], $item['edge_kind']]);
        $this->assertSame(1, AiGenPlan::query()->count());

        // T-A7：直接点「就这样做」被拦，蓝图不变
        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('plan.invalid_pending', $r->json('data.rejected.0.code'));
        $this->assertSame('col_fix', $r->json('data.focus_form'));
        $this->assertSame(AiGenProposal::STATUS_PENDING, $p->refresh()->status);

        // T-A8：选「一起删掉」→ 固定的话交给改进；模型照做（把整改单的「巡检备注」也删了）
        $this->llm->pushJson($this->proposalJson('巡检单不要备注了，整改单的巡检备注也删掉', [
            ['op' => 'remove_field', 'formKey' => 'col_inspect', 'fieldId' => 'fld_ins_remark'],
            ['op' => 'remove_field', 'formKey' => 'col_fix', 'fieldId' => 'fld_fix_remark'],
        ]));
        $r = $this->postJson($this->base($s->id, $p->id).'/resolve?sync=1', ['item_id' => $item['id'], 'choice' => 'drop'], $this->headers());
        $r->assertOk();
        $said = AiGenMessage::query()->where('session_id', $s->id)->where('role', 'user')->latest('id')->value('content');
        $this->assertStringContainsString('整改单的「巡检备注」也一起删掉', (string) $said);
        $this->assertStringContainsString('整改单的「巡检备注」也一起删掉', json_encode($this->llm->calls[0], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['drop'], array_column(AiGenPlan::query()->where('proposal_id', $p->id)->first()->resolutions_json, 'choice'));
        // 同一项不能再选第二次
        $this->postJson($this->base($s->id, $p->id).'/resolve?sync=1', ['item_id' => $item['id'], 'choice' => 'manual'], $this->headers())->assertStatus(409);

        $v2 = AiGenProposal::query()->where('session_id', $s->id)->orderByDesc('id')->first();
        $this->assertSame(2, (int) $v2->version);
        $data2 = $this->getJson($this->base($s->id, $v2->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame([], $data2['invalid'], '照做了，这一项应该消失');
        $this->assertTrue($data2['plan']['can_accept']);
        $this->assertSame(AiGenPlan::STATUS_EXPIRED, AiGenPlan::query()->where('proposal_id', $p->id)->value('status'));

        // 在原型某张单据的页签里「我还要改」：服务端拼上单据名
        $this->llm->pushJson($this->proposalJson('整改单再加一项', [
            ['op' => 'remove_field', 'formKey' => 'col_inspect', 'fieldId' => 'fld_ins_remark'],
            ['op' => 'remove_field', 'formKey' => 'col_fix', 'fieldId' => 'fld_fix_remark'],
        ]));
        $this->postJson($this->base($s->id, $v2->id).'/refine?sync=1', ['text' => '负责人改成必填', 'form_key' => 'col_fix'], $this->headers())->assertOk();
        $this->assertTrue(AiGenMessage::query()->where('session_id', $s->id)->where('role', 'user')->where('content', '（说的是『整改单』）负责人改成必填')->exists());

        // 放弃
        $v3 = AiGenProposal::query()->where('session_id', $s->id)->orderByDesc('id')->first();
        $this->getJson($this->base($s->id, $v3->id).'/preview', $this->headers())->assertOk();
        $this->postJson($this->base($s->id, $v3->id).'/reject', [], $this->headers())->assertOk();
        $this->assertSame(AiGenPlan::STATUS_ABANDONED, AiGenPlan::query()->where('proposal_id', $v3->id)->value('status'));

        $this->assertSame($versions, AiGenBlueprint::query()->where('session_id', $s->id)->count());
        $this->assertSame($working, $s->refresh()->working_json);
        $this->assertSame([], $this->writes());
    }

    /** T-A8 后半：模型没照做 → 仍是会失效，并说明上次选的没做到 */
    public function test_resolution_the_model_ignored_stays_invalid(): void
    {
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $item = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data.invalid.0');

        $this->llm->pushJson($this->proposalJson('巡检单不要备注了', [['op' => 'remove_field', 'formKey' => 'col_inspect', 'fieldId' => 'fld_ins_remark']]));
        $this->postJson($this->base($s->id, $p->id).'/resolve?sync=1', ['item_id' => $item['id'], 'choice' => 'drop'], $this->headers())->assertOk();

        $v2 = AiGenProposal::query()->where('session_id', $s->id)->orderByDesc('id')->first();
        $data = $this->getJson($this->base($s->id, $v2->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertCount(1, $data['invalid']);
        $this->assertSame($item['id'], $data['invalid'][0]['id']);
        $this->assertSame('drop', $data['invalid'][0]['previous_choice']);
        $this->assertStringContainsString('这版没做到', $data['invalid'][0]['text']);
        $this->assertFalse($data['plan']['can_accept']);
    }

    /** T-A2：默认值、记住、首次搭建不适用、发消息带 prefs 后不丢；回复消息打上模式 */
    public function test_edit_mode_defaults_memory_and_applicability(): void
    {
        $draft = $this->readySession();
        $live = $this->readySession(published: true);

        $mode = fn (AiGenSession $s) => $this->getJson("/api/v1/ai/sessions/{$s->id}", $this->headers())->assertOk()->json('data.edit_mode');
        $this->assertSame(['value' => 'direct', 'chosen' => false, 'default' => 'direct', 'applicable' => true], array_intersect_key($mode($draft), array_flip(['value', 'chosen', 'default', 'applicable'])));
        $this->assertSame('plan', $mode($live)['value']);

        $this->putJson("/api/v1/ai/sessions/{$draft->id}/edit-mode", ['mode' => 'plan'], $this->headers())->assertOk()->assertJsonPath('data.edit_mode.value', 'plan');
        $this->putJson("/api/v1/ai/sessions/{$draft->id}/edit-mode", ['mode' => 'whatever'], $this->headers())->assertStatus(422);
        $this->assertSame(['plan', true], [$mode($draft)['value'], $mode($draft)['chosen']]);

        // 发消息带 prefs（模型 / 深度思考）：StudioSender 会重写 prefs_json，edit_mode 不能丢
        Queue::fake();
        $this->postJson("/api/v1/ai/sessions/{$draft->id}/chat?async=1", ['text' => '整改单加一个整改后照片', 'prefs' => ['model' => 'deepseek', 'deep_think' => true]], $this->headers())->assertSuccessful();
        $this->assertSame('plan', $mode($draft)['value']);
        $this->assertSame('plan', AiGenSession::query()->find($draft->id)->turn_json['meta']['edit_mode'] ?? null);

        // 首次搭建：不适用
        $fresh = app(\App\Domain\Generation\SessionService::class)->create(7, 42, '新系统', \App\Domain\Generation\SessionMode::Studio);
        $this->assertFalse($mode($fresh)['applicable']);
        $this->assertNull(\App\Domain\Generation\Plan\EditMode::tag($fresh));

        // 回复消息打上模式；用户自己的话不打
        $this->postJson($this->base($draft->id, $this->proposalAddingField($draft->refresh())->id).'/reject', [], $this->headers())->assertOk();
        $last = AiGenMessage::query()->where('session_id', $draft->id)->orderByDesc('id')->first();
        if ($last !== null && $last->role !== 'user') {
            $this->assertSame('plan', $last->edit_mode);
        }
        $this->assertSame(0, AiGenMessage::query()->where('session_id', $draft->id)->where('role', 'user')->whereNotNull('edit_mode')->count());
    }

    /** T-A10：看完原型之后蓝图变了 */
    public function test_rebase_after_the_blueprint_changed(): void
    {
        $repo = app(BlueprintRepository::class);
        $s = $this->readySession();
        $p = $this->proposalAddingField($s);
        $hash = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data.plan.preview_hash');
        $this->assertNotNull($hash);

        // 改了无关的单据（门店档案）→ 静默换基准，原型不变，照常能做
        $arr = $repo->latest($s)->toArray();
        $arr['forms']['col_store']['fieldSchema'][] = InspectionFixture::f('fld_st_phone', 'phone', '门店电话', 'input_text');
        $repo->save($s->refresh(), Stage::Fields, Blueprint::fromArray($arr), 'human', 42);
        $data = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame($hash, $data['plan']['preview_hash']);
        $this->assertTrue($data['plan']['can_accept']);

        // 改了相关的单据（整改单）→ 拿旧 hash 去做：plan.stale，标出变化，不落版本
        $arr['forms']['col_fix']['fieldSchema'][] = InspectionFixture::f('fld_fix_note', 'note', '复核意见', 'textarea');
        $repo->save($s->refresh(), Stage::Fields, Blueprint::fromArray($arr), 'human', 42);
        $versions = AiGenBlueprint::query()->where('session_id', $s->id)->count();
        $r = $this->postJson($this->base($s->id, $p->id).'/accept', ['preview_hash' => $hash], $this->headers())->assertOk();
        $this->assertSame('plan.stale', $r->json('data.rejected.0.code'));
        $fresh = $r->json('data.preview_hash');
        $this->assertNotSame($hash, $fresh);
        $this->assertSame($versions, AiGenBlueprint::query()->where('session_id', $s->id)->count());
        $plan = AiGenPlan::query()->first();
        $this->assertSame(2, (int) $plan->preview_version);
        $changed = array_filter(PlanPreview::flatFields($plan->preview_json['forms']['col_fix']['fields']), static fn (array $f): bool => $f['changed_since_view'] ?? false);
        $this->assertNotEmpty($changed);

        // 拿新 hash 再做：成功，计划 confirmed
        $this->postJson($this->base($s->id, $p->id).'/accept', ['preview_hash' => $fresh], $this->headers())->assertOk()->assertJsonPath('data.kind', 'accepted');
        $this->assertSame(AiGenPlan::STATUS_CONFIRMED, $plan->refresh()->status);
        $this->assertIsArray($plan->reconcile_json);

        // 改到应用不了（方案要删的字段已经没了）→ expired / ops_unappliable
        $p2 = $this->proposalDroppingRemark($s->refresh());
        $this->getJson($this->base($s->id, $p2->id).'/preview', $this->headers())->assertOk();
        $arr = $repo->latest($s->refresh())->toArray();
        $arr['forms']['col_inspect']['fieldSchema'] = array_values(array_filter($arr['forms']['col_inspect']['fieldSchema'], static fn (array $f): bool => $f['id'] !== 'fld_ins_remark'));
        $repo->save($s->refresh(), Stage::Fields, Blueprint::fromArray($arr), 'human', 42);
        $data = $this->getJson($this->base($s->id, $p2->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame('expired', $data['plan']['status']);
        $this->assertSame(AiGenPlan::EXPIRED_OPS_UNAPPLIABLE, AiGenPlan::query()->where('proposal_id', $p2->id)->value('expired_reason'));
        $this->assertSame(['expired'], $data['plan']['blocked_by']);
    }

    /** T-A13：数据条数——没发布 none、没映射 unknown、60 秒缓存 */
    public function test_impact_none_unknown_and_cache(): void
    {
        $draft = $this->readySession();
        $p = $this->proposalDroppingRemark($draft);
        $data = $this->getJson($this->base($draft->id, $p->id).'/impact', $this->headers())->assertOk()->json('data');
        $this->assertSame('none', $data['records']['col_inspect']['status']);
        $this->assertSame([], $this->platformCalls);

        $live = $this->readySession(published: true);
        $p2 = $this->proposalDroppingRemark($live);
        $data = $this->getJson($this->base($live->id, $p2->id).'/impact', $this->headers())->assertOk()->json('data');
        $this->assertSame(['unknown', 'not_mapped'], [$data['records']['col_inspect']['status'], $data['records']['col_inspect']['reason']]);
        $this->assertArrayNotHasKey('total', $data['records']['col_inspect']);
        $this->assertFalse($data['can_accept']);

        $count = count($this->platformCalls);
        $again = $this->getJson($this->base($live->id, $p2->id).'/impact', $this->headers())->assertOk()->json('data');
        $this->assertSame($data['records'], $again['records']);
        $this->assertSame($count, count($this->platformCalls), '60 秒内不再连平台');
    }

    /** T-A14 读不到：coverage unavailable + 提示语 */
    public function test_platform_readback_unavailable_is_said_plainly(): void
    {
        $s = $this->readySession(published: true);
        AiGenImportRun::query()->create([
            'session_id' => $s->id, 'company_id' => 7, 'kind' => AiGenImportRun::KIND_IMPORT, 'status' => 'succeeded', 'target_system_app_id' => 900,
            'blueprint_id' => (int) $s->published_blueprint_id, 'id_map_json' => ['columns' => ['col_inspect' => 501, 'col_fix' => 502, 'col_store' => 503]], 'attempt' => 1,
        ]);
        $p = $this->proposalDroppingRemark($s);
        $data = $this->getJson($this->base($s->id, $p->id).'/impact', $this->headers())->assertOk()->json('data');
        $this->assertSame('unavailable', $data['platform']['coverage']['platform_forms']);

        $preview = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame('unavailable', $preview['coverage']['platform_forms']);
        $this->assertSame(PlanPreview::COVERAGE_NOTE, $preview['coverage']['note']);
        $this->assertSame([], $this->writes());
    }

    /** T-A18：过渡办法——不接 D3 时 ensure() 懒建；基准 = 方案出来时的蓝图；已接受的方案补标 confirmed；确认卡没有计划 */
    public function test_lazy_ensure_without_d3(): void
    {
        $s = $this->readySession();
        $baseRecord = app(BlueprintRepository::class)->latestRecord($s);
        $p = $this->proposalDroppingRemark($s);
        $this->assertSame(0, AiGenPlan::query()->count());

        $plan = app(PlanService::class)->ensure($s->refresh(), $p);
        $this->assertNotNull($plan);
        $this->assertSame($baseRecord->id, (int) $plan->base_blueprint_id);
        $this->assertSame(AiGenPlan::STATUS_DRAFT, $plan->status);
        $this->assertSame(7, (int) $plan->company_id);
        // 再调一次不重建
        $this->assertSame($plan->id, app(PlanService::class)->ensure($s, $p)->id);

        // 方案已被老入口接受 → 计划补标 confirmed
        $p->update(['status' => AiGenProposal::STATUS_ACCEPTED]);
        $this->assertSame(AiGenPlan::STATUS_CONFIRMED, app(PlanService::class)->ensure($s, $p->refresh())->status);

        // 第 2 份方案出来，上一份的草稿过期
        $a = $this->proposalAddingField($s);
        $b = $this->proposalAddingField($s);
        app(PlanService::class)->ensure($s, $a);
        app(PlanService::class)->ensure($s, $b);
        $this->assertSame(AiGenPlan::STATUS_EXPIRED, AiGenPlan::query()->where('proposal_id', $a->id)->value('status'));
        $this->assertSame(1, AiGenPlan::query()->where('session_id', $s->id)->where('status', AiGenPlan::STATUS_DRAFT)->count());

        // 方案卡上带计划摘要
        $card = $this->getJson("/api/v1/ai/sessions/{$s->id}/proposals/pending", $this->headers())->assertOk()->json('data');
        $this->assertIsArray($card['plan_summary'] ?? null);
    }

    /** 工作台默认走回合：resolve 落一句固定的话、派 RunChatJob（refine），回 202 */
    public function test_resolve_in_turn_mode_starts_a_refine_turn(): void
    {
        Queue::fake();
        $s = $this->readySession();
        $p = $this->proposalDroppingRemark($s);
        $item = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data.invalid.0');

        $this->postJson($this->base($s->id, $p->id).'/resolve', ['item_id' => $item['id'], 'choice' => 'manual'], $this->headers())->assertStatus(202);
        Queue::assertPushed(\App\Jobs\RunChatJob::class);
        $said = AiGenMessage::query()->where('session_id', $s->id)->where('role', 'user')->latest('id')->value('content');
        $this->assertStringContainsString('改成手写', (string) $said);
        $this->assertSame([], $this->llm->calls);
    }
}
