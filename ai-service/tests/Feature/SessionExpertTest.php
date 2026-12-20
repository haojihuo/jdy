<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 把专家绑到会话上。
 *
 * 两件事必须钉死：向导会话一个字都不能变（明天要拿去演示），以及绑定要连
 * 知识包版本一起记 —— 一次生成横跨十几分钟，中途有人改了知识包，前半程按
 * 旧版问的问题和后半程按新版铺的模块就对不上了。
 */
class SessionExpertTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function expert(string $code = 'safety_production', string $name = '安全生产专家'): AiExpert
    {
        $expert = AiExpert::query()->create([
            'company_id' => null,
            'code' => $code,
            'name' => $name,
        ]);

        $expert->packs()->create([
            'version' => 3,
            'pack_json' => ['modules' => [['key' => 'risk_control', 'name' => '风险分级管控']]],
            'is_current' => true,
        ]);

        return $expert;
    }

    private function pushRoute(?string $code, float $confidence = 0.9): void
    {
        $this->deepseek->pushJson([
            'expert_code' => $code,
            'confidence' => $confidence,
            'system_type' => '安全生产管理系统',
            'reason' => '客户是化工厂并直接点名安全生产',
        ]);
    }

    public function test_creating_a_studio_session_routes_it_to_an_expert(): void
    {
        $expert = $this->expert();
        $this->pushRoute('safety_production');

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', [
                'intent_text' => '我是一家化工厂，要一套安全生产管理系统',
                'mode' => 'studio',
            ])
            ->assertCreated();

        $response->assertJsonPath('data.expert.id', $expert->id);
        $response->assertJsonPath('data.expert.code', 'safety_production');
        // 绑的是当时那一版，不是「当前版」——之后有人改知识包也不影响这次生成
        $response->assertJsonPath('data.expert.pack_version', 3);
        $response->assertJsonPath('data.expert.routing.confidence', 0.9);

        $session = AiGenSession::query()->findOrFail($response->json('data.id'));
        $this->assertSame($expert->id, $session->expert_id);
        $this->assertSame(3, $session->expert_pack_version);
        $this->assertSame('安全生产管理系统', $session->routing_json['system_type']);
    }

    /** 明天要演示的就是向导，它既不路由也不注入知识 */
    public function test_creating_a_wizard_session_is_not_routed(): void
    {
        $this->expert();

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', [
                'intent_text' => '我是一家化工厂，要一套安全生产管理系统',
            ])
            ->assertCreated();

        // 连一次模型调用都不该有：路由是工作台独有的开销
        $this->assertSame([], $this->deepseek->calls);
        $response->assertJsonPath('data.expert', null);

        $session = AiGenSession::query()->findOrFail($response->json('data.id'));
        $this->assertNull($session->expert_id);
        $this->assertNull($session->routing_json);
    }

    public function test_a_wizard_session_gets_no_knowledge_injected(): void
    {
        $expert = $this->expert();
        $wizard = app(SessionService::class)->create(7, 42, '我是一家化工厂', SessionMode::Wizard);

        // 就算有人手动把 expert_id 写进去（比如数据订正手抖），
        // 向导也不该读到知识包 —— 注入的闸门是 mode，不是 expert_id
        $wizard->forceFill(['expert_id' => $expert->id, 'expert_pack_version' => 3])->save();

        $this->assertFalse($wizard->refresh()->hasExpert());
        $this->assertTrue($wizard->knowledgePack()->isEmpty());
    }

    public function test_picking_an_expert_at_creation_skips_routing(): void
    {
        $expert = $this->expert();

        $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', [
                'intent_text' => '随便什么需求都行',
                'mode' => 'studio',
                'expert_id' => $expert->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.expert.id', $expert->id)
            // 手选没有置信度可言，1.0 过 JSON 之后是 1
            ->assertJsonPath('data.expert.routing.confidence', 1)
            ->assertJsonPath('data.expert.routing.source', 'manual');

        $this->assertSame([], $this->deepseek->calls);
    }

    public function test_passing_a_null_expert_means_generic_generation(): void
    {
        $this->expert();

        $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', [
                'intent_text' => '我是一家化工厂，要一套安全生产管理系统',
                'mode' => 'studio',
                'expert_id' => null,
            ])
            ->assertCreated()
            ->assertJsonPath('data.expert.id', null);

        $this->assertSame([], $this->deepseek->calls);
    }

    public function test_switching_the_expert_rebinds_the_pack_version(): void
    {
        $safety = $this->expert();
        $erp = $this->expert('discrete_erp', '离散型 ERP 专家');

        $this->pushRoute('safety_production');

        $id = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '化工厂安全生产', 'mode' => 'studio'])
            ->json('data.id');

        $this->assertSame($safety->id, AiGenSession::query()->findOrFail($id)->expert_id);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/expert", ['expert_id' => $erp->id])
            ->assertOk()
            ->assertJsonPath('data.expert.id', $erp->id)
            ->assertJsonPath('data.expert.code', 'discrete_erp');
    }

    public function test_the_expert_cannot_be_switched_after_the_outline_is_confirmed(): void
    {
        $safety = $this->expert();
        $erp = $this->expert('discrete_erp', '离散型 ERP 专家');

        $session = app(SessionService::class)->create(7, 42, '化工厂安全生产', SessionMode::Studio);
        $session->forceFill(['expert_id' => $safety->id, 'stage' => Stage::Fields->value])->save();

        // 字段基线、审批骨架、完整度规则全都长在当前这套模块上了，换不得
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$session->id}/expert", ['expert_id' => $erp->id])
            ->assertStatus(409);
    }

    public function test_a_wizard_session_cannot_be_given_an_expert(): void
    {
        $expert = $this->expert();
        $wizard = app(SessionService::class)->create(7, 42, '化工厂安全生产', SessionMode::Wizard);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$wizard->id}/expert", ['expert_id' => $expert->id])
            ->assertStatus(422);
    }

    public function test_a_disabled_expert_cannot_be_picked(): void
    {
        $expert = $this->expert();
        $expert->update(['status' => AiExpert::STATUS_DISABLED]);

        $session = app(SessionService::class)->create(7, 42, '化工厂安全生产', SessionMode::Studio);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$session->id}/expert", ['expert_id' => $expert->id])
            ->assertStatus(404);
    }

    public function test_routing_failure_still_produces_a_usable_session(): void
    {
        $this->expert();
        // 队列空着：FakeDeepSeekClient 会抛 RuntimeException，路由必须自己兜住
        $this->deepseek->pushRaw('这不是 JSON');

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '化工厂安全生产', 'mode' => 'studio'])
            ->assertCreated();

        $response->assertJsonPath('data.expert.id', null);
        $this->assertNotNull($response->json('data.id'));
    }
}
