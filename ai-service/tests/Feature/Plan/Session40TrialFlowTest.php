<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 计划模式真实试用 20261217（会话 40）走接口：真实蓝图 535 + 真实方案 ops，模型用 FakeDeepSeekClient。
 * S1 方案卡 / 执行回复只有一种说法；M1 执行后对账写没做到；L4 旧方案点「就这样做」回 accept_failed + plan.expired。
 */
class Session40TrialFlowTest extends TestCase
{
    use PlanWorld;
    use RefreshDatabase;

    private const SAID = '巡检单里的整改期限挪到整改单里，再加个复查单，整改完了自动生成复查单，店名都改成从门店档案里选，巡检单的备注删了';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlanWorld();
        Http::preventStrayRequests();
        Http::fake(static fn (ClientRequest $r) => Http::response([], 404));
    }

    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session40/'.$name)), true, 512, JSON_THROW_ON_ERROR);
    }

    private function session40(): AiGenSession
    {
        $bp = self::fixture('blueprint-535.json');
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '门店巡检整改管理', SessionMode::Studio);
        $outline = Blueprint::fromArray(['app' => $bp['app'], 'modules' => $bp['modules'], 'columns' => $bp['columns']]);
        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }
        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, Blueprint::fromArray($bp), 42);
        $s->refresh()->update(['phase' => SessionPhase::Published->value, 'target_system_app_id' => 900]);
        $s->refresh()->update(['published_blueprint_id' => (int) app(BlueprintRepository::class)->latestRecord($s)->id]);

        return $s->refresh();
    }

    /** 方案 #40 的 ops，去掉「巡检单删整改期限」（那条会失效，另测），好让「就这样做」走到底 */
    private function opsWithoutDueMove(): array
    {
        return array_values(array_filter(self::fixture('proposal-40.json')['ops'], static fn (array $o): bool => ! (($o['op'] ?? '') === 'remove_field' && ($o['fieldId'] ?? '') === 'fld_7')));
    }

    private function propose(AiGenSession $s, array $ops): AiGenProposal
    {
        $plan = self::fixture('proposal-40.json')['plan'];
        $this->llm->pushJson(['analysis' => '我理解您的意思是：'.$plan['summary'], 'assumptions' => [], 'questions' => [], 'plan' => $plan, 'ops' => $ops]);

        return app(ProposalService::class)->propose($s, self::SAID, [], 42);
    }

    public function test_s1_m1_card_reply_and_reconcile_say_one_thing(): void
    {
        $s = $this->session40();
        $p = $this->propose($s, $this->opsWithoutDueMove());
        $analysis = (string) $p->analysis_json['analysis'];

        $this->assertStringNotContainsString('不会生效', $analysis, '新建复查单有对应的改动');
        // R2：模型的 ops 里漏了自动生成，方案按原话补上一条 set_doc_rule（整改单 → 复查单），不再说「没配上 / 做不到」
        $this->assertStringNotContainsString('这次还没配上自动生成', $analysis);
        $docOps = array_values(array_filter($p->ops_json, static fn (array $o): bool => ($o['op'] ?? '') === 'set_doc_rule'));
        $this->assertSame([['frm_node_4', 'frm_recheck']], array_map(static fn (array $o): array => [$o['formKey'], $o['to']], $docOps));

        $preview = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame(['复查单号', '关联整改单', '门店名称', '复查日期', '复查人', '复查结论', '复查照片', '复查意见'], array_column($preview['forms']['frm_recheck']['fields'], 'label'));
        $this->assertSame([], $preview['invalid']);
        $this->assertTrue($preview['plan']['can_accept']);

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', ['preview_hash' => $preview['plan']['preview_hash']], $this->headers())->assertOk();
        $this->assertSame('accepted', $r->json('data.kind'));
        $reply = (string) $r->json('data.reply');

        $this->assertStringContainsString('新建了单据「复查单」', $reply);
        $this->assertStringNotContainsString('新建复查单」这次没有对应的改动', $reply);
        // R2：自动生成补上了，回复里照实说（不走审批的只能列表上点「生成」），对账不再有「没做到的」
        $this->assertStringContainsString('新增自动生成单据：整改单 → 复查单', $reply);
        $this->assertStringContainsString('整改单不走审批', $reply);
        $this->assertStringContainsString('和原型对账', $reply);
        $this->assertStringNotContainsString('没做到的', $reply);
        $this->assertStringNotContainsString('这次还没配上自动生成', $reply);
        $links = array_values(array_filter($preview['links'], static fn (array $l): bool => $l['kind'] === 'doc_rule'));
        $this->assertSame(['added', '整改单自动生成复查单（新加）'], [$links[0]['status'], $links[0]['label']]);
        $this->assertStringContainsString('正在用的系统还没变', $reply);
        $this->assertSame(AiGenPlan::STATUS_CONFIRMED, AiGenPlan::query()->where('proposal_id', $p->id)->value('status'));
    }

    public function test_s2_real_ops_are_blocked_on_the_carried_due_date(): void
    {
        $s = $this->session40();
        $p = $this->propose($s, self::fixture('proposal-40.json')['ops']);
        $versions = AiGenBlueprint::query()->where('session_id', $s->id)->count();

        $preview = $this->getJson($this->base($s->id, $p->id).'/preview', $this->headers())->assertOk()->json('data');
        $this->assertSame(['frm_node_4:fld_5'], array_column($preview['invalid'], 'item'));
        $this->assertFalse($preview['plan']['can_accept']);

        $r = $this->postJson($this->base($s->id, $p->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('plan.invalid_pending', $r->json('data.rejected.0.code'));
        $this->assertSame('frm_node_4', $r->json('data.focus_form'));
        $this->assertSame($versions, AiGenBlueprint::query()->where('session_id', $s->id)->count());
    }

    public function test_l4_superseded_proposal_answers_accept_failed_plan_expired(): void
    {
        $s = $this->session40();
        $old = $this->propose($s, $this->opsWithoutDueMove());
        $this->getJson($this->base($s->id, $old->id).'/preview', $this->headers())->assertOk();
        $plan = self::fixture('proposal-40.json')['plan'];
        $this->llm->pushJson(['analysis' => '好的', 'assumptions' => [], 'questions' => [], 'plan' => $plan, 'ops' => $this->opsWithoutDueMove()]);
        app(ProposalService::class)->refine($old->fresh(), '复查人改成选填', 42);
        $this->assertSame(AiGenProposal::STATUS_SUPERSEDED, $old->refresh()->status);
        $versions = AiGenBlueprint::query()->where('session_id', $s->id)->count();

        $r = $this->postJson($this->base($s->id, $old->id).'/accept', [], $this->headers())->assertOk();
        $this->assertSame('accept_failed', $r->json('data.kind'));
        $this->assertSame('plan.expired', $r->json('data.rejected.0.code'));
        $this->assertSame('这版方案已经有新的一版了，系统没有改。请看最新那版，在那版上点「就这样做」。', $r->json('data.reply'));
        $this->assertSame($versions, AiGenBlueprint::query()->where('session_id', $s->id)->count());
        $this->assertSame(AiGenProposal::STATUS_SUPERSEDED, $old->refresh()->status);

        // 执行过的方案再点：照旧 409（不是计划过期的事）
        $latest = AiGenProposal::query()->where('session_id', $s->id)->latest('id')->first();
        $this->postJson($this->base($s->id, $latest->id).'/accept', [], $this->headers())->assertOk()->assertJsonPath('data.kind', 'accepted');
        $this->postJson($this->base($s->id, $latest->id).'/accept', [], $this->headers())->assertStatus(409);
    }
}
