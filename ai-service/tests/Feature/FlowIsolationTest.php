<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 两条流程之间的隔离。
 *
 * 左侧栏那套逐阶段人工确认的向导（mode=wizard）和 CUBE 里的 AI 工作台
 * （mode=studio）打的是同一个服务、同一张会话表、同一套阶段枚举。共用得越多，
 * 「给工作台加一个自动确认」顺手把向导也改了的风险就越大 —— 而向导是要拿去
 * 演示的，任何行为漂移都会当场暴露。
 *
 * 所以这里不测功能，只钉边界：工作台的新接口一律不接受向导会话，向导的
 * 阶段推进一律还是停下来等人点确认。
 */
class FlowIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> 网关透传的租户上下文 */
    private function headers(int $companyId = 7, int $userId = 42): array
    {
        return [
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
    }

    private function newSession(SessionMode $mode): AiGenSession
    {
        return app(SessionService::class)->create(7, 42, '做一套采购管理系统', $mode);
    }

    /**
     * 工作台独占的接口对向导会话一律 422。
     *
     * 逐个列出来而不是只测一个，是因为它们是四个独立的控制器，各自都要自己
     * 调一次 assertStudio —— 漏掉哪一个，这里就会红。
     */
    public function test_studio_only_endpoints_reject_a_wizard_session(): void
    {
        $wizard = $this->newSession(SessionMode::Wizard);

        $routes = [
            "/api/v1/ai/sessions/{$wizard->id}/pipeline/advance",
            "/api/v1/ai/sessions/{$wizard->id}/pipeline/autofix",
            "/api/v1/ai/sessions/{$wizard->id}/pipeline/fill-missing",
            "/api/v1/ai/sessions/{$wizard->id}/modify",
        ];

        foreach ($routes as $route) {
            $this->withHeaders($this->headers())
                ->postJson($route, ['instruction' => '把合同金额改成必填'])
                ->assertStatus(422);
        }

        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$wizard->id}/studio")
            ->assertStatus(422);
    }

    /**
     * 向导的字段阶段还是停下来等人确认。
     *
     * 自动确认是写在 completeGeneration 里的，和向导共用同一个方法，所以它
     * 是最容易被连带改掉的一处。
     */
    public function test_a_wizard_session_still_waits_for_a_human_after_each_stage(): void
    {
        $service = app(SessionService::class);
        $wizard = $this->newSession(SessionMode::Wizard);

        $service->beginGeneration($wizard, Stage::Clarify);
        $service->completeGeneration($wizard, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase',
            'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商']],
        ]), 42);

        $this->assertSame(SessionStatus::AwaitingConfirmation, $wizard->refresh()->status);
        // 向导不用相位，留 null 才不会让老前端读到看不懂的字段
        $this->assertNull($wizard->phase);
    }

    /** 同样的阶段，studio 会话就地把确认做掉并往下走 */
    public function test_a_studio_session_confirms_the_middle_stages_by_itself(): void
    {
        $service = app(SessionService::class);
        $studio = $this->newSession(SessionMode::Studio);

        $service->beginGeneration($studio, Stage::Relations);
        $service->completeGeneration($studio, Stage::Relations, Blueprint::fromArray([
            'relations' => [],
        ]), 42);

        $this->assertSame(SessionStatus::Active, $studio->refresh()->status);
        $this->assertSame(Stage::Artifacts, $studio->stage);
    }

    /** 两条流程的草稿不该出现在对方的列表里 */
    public function test_the_session_list_keeps_the_two_flows_apart(): void
    {
        $wizard = $this->newSession(SessionMode::Wizard);
        $studio = $this->newSession(SessionMode::Studio);

        $studioIds = $this->withHeaders($this->headers())
            ->getJson('/api/v1/ai/sessions?mode=studio')
            ->assertOk()
            ->json('data.*.id');

        $this->assertContains($studio->id, $studioIds);
        $this->assertNotContains($wizard->id, $studioIds);

        $wizardIds = $this->withHeaders($this->headers())
            ->getJson('/api/v1/ai/sessions?mode=wizard')
            ->assertOk()
            ->json('data.*.id');

        $this->assertContains($wizard->id, $wizardIds);
        $this->assertNotContains($studio->id, $wizardIds);
    }

    /**
     * 专家这一整层对向导会话不存在。
     *
     * 这是两条流程之间最贵的一道隔离：向导是明天要拿去演示的东西，它多问
     * 一轮、多生成三十张表单，演示就垮了。所以判定的依据是 mode 而不是
     * expert_id —— 哪怕数据库里被人手填了一个专家，向导也当没看见。
     */
    public function test_a_wizard_session_is_never_routed_and_never_gets_knowledge(): void
    {
        $expert = AiExpert::query()->create([
            'company_id' => null,
            'code' => 'safety_production',
            'name' => '安全生产专家',
            'persona' => '你是注册安全工程师。',
        ]);

        $expert->packs()->create([
            'version' => 1,
            'is_current' => true,
            'pack_json' => ['modules' => [[
                'key' => 'risk_control',
                'name' => '风险分级管控',
                'forms' => [['key' => 'frm_risk_point', 'name' => '风险点台账', 'fields' => []]],
            ]]],
        ]);

        $deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $deepseek);

        $wizard = $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '化工厂安全生产管理系统', 'mode' => 'wizard'])
            ->assertCreated()
            ->assertJsonPath('data.expert', null)
            ->json('data.id');

        // 建会话时一次模型都没调：向导压根不走路由
        $this->assertCount(0, $deepseek->calls);

        // 就算硬塞一个专家 id 进去，向导的提示词里也不该出现知识包
        AiGenSession::query()->whereKey($wizard)->update(['expert_id' => $expert->id, 'expert_pack_version' => 1]);

        $deepseek->pushJson([
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'summary' => '一套安全生产管理系统。',
            'modules' => [
                ['key' => 'basic', 'name' => '基础档案', 'description' => '', 'recommended' => true],
                ['key' => 'daily', 'name' => '日常检查', 'description' => '', 'recommended' => true],
                ['key' => 'training', 'name' => '培训记录', 'description' => '', 'recommended' => false],
            ],
            'questions' => [[
                'key' => 'scale',
                'title' => '公司规模有多大？',
                'type' => 'single',
                'required' => true,
                'options' => [
                    ['key' => 'small', 'label' => '百人以下', 'recommended' => true],
                    ['key' => 'large', 'label' => '百人以上', 'recommended' => false],
                ],
            ]],
        ]);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$wizard}/clarify")
            ->assertOk();

        $prompt = $deepseek->calls[0]['messages'][0]['content'];

        $this->assertStringNotContainsString('注册安全工程师', $prompt);
        $this->assertStringNotContainsString('风险分级管控', $prompt);
        // 向导始终是那套通用追问，数量口径也不能变
        $this->assertStringContainsString('数量 6~12 个', $prompt);
        $this->assertSame(0, (int) AiGenSession::query()->findOrFail($wizard)->clarify_round);
    }
}
