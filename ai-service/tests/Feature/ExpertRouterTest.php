<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertRouter;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiExpert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 意图路由：一句需求该交给哪位专家。
 *
 * 这里最该守住的是「宁可不选，不要选错」：模型编了个不存在的 code、置信度不够、
 * 请求直接失败，三种情况都必须安静地退回通用生成，而不是抛错或硬塞一个专家。
 */
class ExpertRouterTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function router(): ExpertRouter
    {
        return $this->app->make(ExpertRouter::class);
    }

    private function expert(string $code, string $name, array $hints = [], string $status = 'active'): AiExpert
    {
        return AiExpert::query()->create([
            'company_id' => null,
            'code' => $code,
            'name' => $name,
            'routing_hints_json' => $hints,
            'status' => $status,
        ]);
    }

    public function test_it_picks_the_expert_the_model_named(): void
    {
        $safety = $this->expert('safety_production', '安全生产专家', ['keywords' => ['化工', '安全生产']]);

        $this->deepseek->pushJson([
            'expert_code' => 'safety_production',
            'confidence' => 0.88,
            'system_type' => '安全生产管理系统',
            'reason' => '客户是化工厂并直接点名安全生产',
        ]);

        $result = $this->router()->route(7, '我是一家化工厂，要一套安全生产管理系统');

        $this->assertSame('safety_production', $result['expert_code']);
        $this->assertSame($safety->id, $result['expert_id']);
        $this->assertSame('安全生产专家', $result['expert_name']);
        $this->assertSame(0.88, $result['confidence']);
        $this->assertSame('安全生产管理系统', $result['system_type']);
    }

    public function test_low_confidence_falls_back_to_generic(): void
    {
        $this->expert('safety_production', '安全生产专家');

        $this->deepseek->pushJson([
            'expert_code' => 'safety_production',
            'confidence' => 0.4,
            'system_type' => '通用管理系统',
            'reason' => '只是几个词碰巧撞上',
        ]);

        $result = $this->router()->route(7, '帮我做个请假审批');

        $this->assertNull($result['expert_code']);
        $this->assertNull($result['expert_id']);
        // 置信度和判断依据要留着：前端据此告诉用户「该往哪补线索」
        $this->assertSame(0.4, $result['confidence']);
        $this->assertSame('只是几个词碰巧撞上', $result['reason']);
        $this->assertSame('通用管理系统', $result['system_type']);
    }

    public function test_a_code_that_does_not_exist_is_treated_as_no_match(): void
    {
        $this->expert('safety_production', '安全生产专家');

        // 模型偶尔会编一个候选清单里没有的 code，或者把名字填进来
        $this->deepseek->pushJson([
            'expert_code' => 'discrete_erp',
            'confidence' => 0.95,
            'system_type' => '离散型 ERP',
            'reason' => '服装厂按订单生产',
        ]);

        $result = $this->router()->route(7, '我是一家服装厂');

        $this->assertNull($result['expert_code']);
        $this->assertSame('离散型 ERP', $result['system_type']);
    }

    public function test_a_disabled_expert_is_not_a_candidate(): void
    {
        $this->expert('safety_production', '安全生产专家', [], AiExpert::STATUS_DISABLED);

        $this->deepseek->pushJson([
            'expert_code' => 'safety_production',
            'confidence' => 0.9,
            'reason' => '命中',
        ]);

        $result = $this->router()->route(7, '我是一家化工厂，要一套安全生产管理系统');

        $this->assertNull($result['expert_code']);
    }

    public function test_another_tenants_expert_is_not_a_candidate(): void
    {
        AiExpert::query()->create([
            'company_id' => 99,
            'code' => 'private_erp',
            'name' => '别家的 ERP 专家',
        ]);

        $result = $this->router()->route(7, '我要一套 ERP');

        // 候选为空就根本不该调模型
        $this->assertSame([], $this->deepseek->calls);
        $this->assertNull($result['expert_code']);
        $this->assertSame(0.0, $result['confidence']);
    }

    public function test_a_failed_request_falls_back_instead_of_throwing(): void
    {
        $this->expert('safety_production', '安全生产专家');
        $this->deepseek->pushError(DeepSeekException::transport('连接超时'));

        $result = $this->router()->route(7, '我是一家化工厂');

        $this->assertNull($result['expert_code']);
        $this->assertSame(0.0, $result['confidence']);
    }

    public function test_percentage_style_confidence_is_normalised(): void
    {
        $this->expert('safety_production', '安全生产专家');

        // 模型时不时会给 85 而不是 0.85，不归一化就会被当成满分
        $this->deepseek->pushJson([
            'expert_code' => 'safety_production',
            'confidence' => 85,
            'reason' => '命中',
        ]);

        $this->assertSame(0.85, $this->router()->route(7, '化工厂安全生产')['confidence']);
    }

    public function test_candidates_carry_hints_but_not_the_knowledge_pack(): void
    {
        $expert = $this->expert('safety_production', '安全生产专家', [
            'keywords' => ['化工', '双重预防'],
            'not_for' => ['纯办公审批'],
        ]);

        $expert->packs()->create([
            'version' => 1,
            'pack_json' => ['modules' => [['key' => 'risk_control', 'name' => '风险分级管控']]],
            'is_current' => true,
        ]);

        $this->deepseek->pushJson(['expert_code' => null, 'confidence' => 0.1, 'reason' => '不匹配']);

        $this->router()->route(7, '帮我做个请假审批');

        $prompt = $this->deepseek->calls[0]['messages'][1]['content'];

        $this->assertStringContainsString('双重预防', $prompt);
        $this->assertStringContainsString('纯办公审批', $prompt);
        // 知识包几十万字，塞进来既超上下文又帮不上「选谁」这个判断
        $this->assertStringNotContainsString('risk_control', $prompt);
    }

    public function test_route_test_endpoint_returns_the_verdict(): void
    {
        $this->expert('safety_production', '安全生产专家');

        $this->deepseek->pushJson([
            'expert_code' => 'safety_production',
            'confidence' => 0.9,
            'system_type' => '安全生产管理系统',
            'reason' => '命中化工场景',
        ]);

        $this->postJson('/api/v1/ai/experts/route-test', [
            'requirement' => '我是一家化工厂，要一套安全生产管理系统',
        ], ['X-Company-Id' => '7', 'X-User-Id' => '1'])
            ->assertOk()
            ->assertJsonPath('data.expert_code', 'safety_production')
            ->assertJsonPath('data.confidence', 0.9);
    }

    public function test_route_test_does_not_collide_with_the_expert_id_route(): void
    {
        // POST /experts/route-test 必须排在 /experts/{expert} 之前，否则会被当成 id
        $this->postJson('/api/v1/ai/experts/route-test', [
            'requirement' => '',
        ], ['X-Company-Id' => '7', 'X-User-Id' => '1'])
            ->assertStatus(422);
    }
}
