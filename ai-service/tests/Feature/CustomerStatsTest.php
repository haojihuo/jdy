<?php

namespace Tests\Feature;

use App\Billing\QuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户统计（product/22 W3）：ai-service 的 internal/customer-stats 三个只读口 */
class CustomerStatsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Customer-Stats-Token' => 'cs-stats-token'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token', 'atomic.internal_token' => 'stats-token']);
    }

    private function seedData(): void
    {
        $now = Carbon::now();
        $period = QuotaService::period($now);
        DB::table('ai_usage_ledger')->insert([
            ['company_id' => 7, 'user_id' => 1, 'period' => $period, 'scene' => 'generate', 'model' => 'kimi', 'total_tokens' => 100, 'points' => 1.5, 'created_at' => $now],
            ['company_id' => 7, 'user_id' => 2, 'period' => $period, 'scene' => 'insight', 'model' => 'glm', 'total_tokens' => 50, 'points' => 2.25, 'created_at' => $now],
            ['company_id' => 7, 'user_id' => 2, 'period' => '2000-01', 'scene' => 'insight', 'model' => 'glm', 'total_tokens' => 50, 'points' => 99, 'created_at' => $now->copy()->subYears(20)],
            ['company_id' => 8, 'user_id' => 3, 'period' => $period, 'scene' => 'tool', 'model' => 'kimi', 'total_tokens' => 10, 'points' => 0.5, 'created_at' => $now],
        ]);
        DB::table('ai_gen_sessions')->insert([
            ['company_id' => 7, 'user_id' => 1, 'status' => 'active', 'title' => '机密标题', 'intent_text' => '机密需求原话', 'last_error' => '机密错误', 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null],
            ['company_id' => 7, 'user_id' => 1, 'status' => 'completed', 'title' => 't', 'intent_text' => 'x', 'last_error' => null, 'created_at' => $now->copy()->subDays(40), 'updated_at' => $now, 'deleted_at' => null],
            ['company_id' => 7, 'user_id' => 1, 'status' => 'active', 'title' => 'gone', 'intent_text' => 'x', 'last_error' => null, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $now],
        ]);
        DB::table('ai_insight_sessions')->insert(['company_id' => 7, 'user_id' => 1, 'system_app_id' => 3, 'title' => '机密问数', 'turn_count' => 4, 'last_active_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_reports')->insert(['company_id' => 7, 'user_id' => 1, 'system_app_id' => 3, 'title' => '机密报告', 'prompt' => '机密提问', 'status' => 'done', 'markdown' => '机密正文', 'created_at' => $now, 'updated_at' => $now]);
        $draft = json_encode([
            'inputs' => [['key' => 'img', 'label' => '图片', 'type' => 'image', 'required' => true]],
            'outputs' => [['key' => 'level', 'label' => '等级', 'type' => 'select', 'enum' => ['高', '低']]],
            'logic' => ['mode' => 'prompt', 'system' => '机密提示词', 'template' => '机密模板{{img}}', 'examples' => [['in' => '机密示例']], 'api_key' => 'sk-should-not-leak'],
        ], JSON_UNESCAPED_UNICODE);
        $toolId = DB::table('ai_tools')->insertGetId(['company_id' => 7, 'key' => 'k1', 'name' => '隐患识别', 'status' => 'published', 'version' => 0, 'draft' => $draft, 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_tools')->insert(['company_id' => 7, 'key' => 'k2', 'name' => '草稿', 'status' => 'draft', 'draft' => '{}', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_tools')->insert(['company_id' => 8, 'key' => 'k1', 'name' => '别家', 'status' => 'draft', 'draft' => '{}', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_tool_runs')->insert([
            ['company_id' => 7, 'tool_id' => $toolId, 'status' => 'succeeded', 'inputs_digest' => '机密入参', 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => 7, 'tool_id' => $toolId, 'status' => 'failed', 'inputs_digest' => null, 'created_at' => $now, 'updated_at' => $now],
            ['company_id' => 7, 'tool_id' => $toolId, 'status' => 'failed', 'inputs_digest' => null, 'created_at' => $now->copy()->subDays(60), 'updated_at' => $now],
        ]);
        DB::table('ai_experts')->insert(['company_id' => 7, 'code' => 'safe', 'name' => '安全专家', 'persona' => '机密人设', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_experts')->insert(['company_id' => null, 'code' => 'builtin', 'name' => '内置', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ai_custom_pages')->insert(['company_id' => 7, 'session_id' => 1, 'point_key' => 'p1', 'name' => '看板', 'spec_text' => '机密需求书', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_token_is_always_required(): void
    {
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7')->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson('/api/v1/ai/internal/customer-stats/7/inventory')->assertStatus(403);
        $this->getJson('/api/v1/ai/internal/customer-stats/7/tools/1')->assertStatus(403);
        // X3 / E4：本服务原有的内部口令（网关会自动附带）即使正确也不再放行
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7', ['X-Ai-Internal-Token' => 'stats-token'])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7', ['X-Ai-Internal-Token' => 'stats-token', 'X-Customer-Stats-Token' => 'nope'])->assertStatus(403);
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7', self::H)->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $this->getJson('/api/v1/ai/internal/customer-stats', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=1,x', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids='.implode(',', range(1, 201)), self::H)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids='.implode(',', range(1, 200)), self::H)->assertOk()->assertJsonCount(200, 'data.companies');
        $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=0', self::H)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('data', null);
        $r = $this->getJson('/api/v1/ai/internal/customer-stats?company_ids[]=3&company_ids[]=2&company_ids[]=3', self::H)->assertOk()->assertJsonCount(2, 'data.companies');
        $this->assertSame(['3', '2'], array_map('strval', array_keys($r->json('data.companies'))));
        $this->assertStringContainsString('"companies":{"3":', $r->getContent());
    }

    public function test_empty_company_gets_zeros(): void
    {
        $r = $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=99', self::H)->assertOk()
            ->assertJsonPath('data.service', 'ai')->assertJsonPath('data.schema_version', 1);
        $item = $r->json('data.companies.99');
        $this->assertSame(99, $item['company_id']);
        $this->assertStringEndsWith('+08:00', $r->json('data.generated_at'));
        $this->assertSame(0, $item['points_month']);
        $this->assertSame(0, $item['failed_month']);
        $this->assertSame(0, $item['gen_sessions']);
        $this->assertSame(0, $item['tools']);
        $this->assertNull($item['last_used_at']);
        $this->assertStringContainsString('"gen_sessions_by_status":{}', $r->getContent());
    }

    public function test_counts(): void
    {
        $this->seedData();
        $r = $this->getJson('/api/v1/ai/internal/customer-stats?company_ids=7,8', self::H)->assertOk();
        $a = $r->json('data.companies.7');
        $this->assertSame(4, $a['points_month'], '整数（四舍五入），精确值另给');
        $this->assertEqualsWithDelta(3.75, $a['points_month_exact'], 0.0001);
        $this->assertSame(1, $a['failed_month'], '本月失败的小工具运行（60 天前那条不算）');
        $this->assertSame(2, $a['calls_month']);
        $this->assertSame(150, $a['tokens_month']);
        $this->assertSame(2, $a['gen_sessions'], '软删的不算');
        $this->assertSame(['active' => 1, 'completed' => 1], $a['gen_sessions_by_status']);
        $this->assertSame(1, $a['gen_sessions_30d']);
        $this->assertSame(1, $a['insight_sessions']);
        $this->assertSame(1, $a['insight_reports']);
        $this->assertSame(2, $a['tools']);
        $this->assertSame(1, $a['tools_published']);
        $this->assertSame(2, $a['tool_runs_30d']);
        $this->assertSame(1, $a['tool_runs_failed_30d']);
        $this->assertSame(1, $a['experts'], '平台内置专家不算');
        $this->assertSame(1, $a['custom_page_specs']);
        $b = $r->json('data.companies.8');
        $this->assertSame(8, $b['company_id']);
        $this->assertSame(1, $b['tools']);
        $this->assertEqualsWithDelta(0.5, $b['points_month_exact'], 0.0001);
    }

    public function test_inventory_and_tool_definition_hide_content(): void
    {
        $this->seedData();
        $r = $this->getJson('/api/v1/ai/internal/customer-stats/7/inventory', self::H)->assertOk()
            ->assertJsonPath('data.company_id', 7)->assertJsonCount(2, 'data.tools')->assertJsonCount(2, 'data.gen_sessions')
            ->assertJsonPath('data.tools.0.name', '隐患识别')->assertJsonPath('data.tools.0.runs', 3)->assertJsonPath('data.tools.0.runs_30d', 2)
            ->assertJsonPath('data.tools_truncated', false)->assertJsonCount(1, 'data.experts')->assertJsonCount(1, 'data.custom_page_specs')
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.tools', 2)->assertJsonPath('data.summary.calls_month', 2)
            ->assertJsonPath('data.top_users.0.user_id', 2)->assertJsonCount(2, 'data.by_model');
        $scenes = collect($r->json('data.by_scene'))->keyBy('scene');
        $this->assertEqualsWithDelta(1.5, $scenes['generate']['points'], 0.0001);
        $this->assertSame(1, $scenes['tool']['failed']);
        $this->assertNotNull($r->json('data.gen_sessions.0.duration_s'));
        $body = $r->getContent();
        foreach (['机密', 'sk-should-not-leak'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertTrue($r->json('data.gen_sessions.1.has_error'));

        $toolId = (int) DB::table('ai_tools')->where('company_id', 7)->where('key', 'k1')->value('id');
        $d = $this->getJson("/api/v1/ai/internal/customer-stats/7/tools/{$toolId}", self::H)->assertOk()
            ->assertJsonPath('data.definition_from', 'draft')->assertJsonPath('data.kind', 'ai_tool')->assertJsonPath('data.id', (string) $toolId)
            ->assertJsonPath('data.name', '隐患识别')
            ->assertJsonPath('data.definition.inputs.0.key', 'img')
            ->assertJsonPath('data.definition.outputs.0.options_count', 2)
            ->assertJsonPath('data.definition.logic.mode', 'prompt')
            ->assertJsonPath('data.definition.logic.examples_count', 1)
            ->assertJsonPath('data.definition.logic.system_prompt_chars', 5);
        foreach (['机密', 'sk-should-not-leak'] as $secret) {
            $this->assertStringNotContainsString($secret, $d->getContent());
        }
        // 别家企业的工具按本企业号取不到
        $other = (int) DB::table('ai_tools')->where('company_id', 8)->value('id');
        $this->getJson("/api/v1/ai/internal/customer-stats/7/tools/{$other}", self::H)->assertStatus(404);
        $this->getJson("/api/v1/ai/internal/customer-stats/7/tools/{$other}", self::H)->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson('/api/v1/ai/internal/customer-stats/99/inventory', self::H)->assertOk()->assertJsonCount(0, 'data.tools');
        $this->getJson('/api/v1/ai/internal/customer-stats/0/inventory', self::H)->assertStatus(404);
    }

    public function test_published_version_is_preferred(): void
    {
        $this->seedData();
        $toolId = (int) DB::table('ai_tools')->where('company_id', 7)->where('key', 'k1')->value('id');
        DB::table('ai_tools')->where('id', $toolId)->update(['version' => 2]);
        DB::table('ai_tool_versions')->insert(['tool_id' => $toolId, 'version' => 2, 'published_by' => 1, 'published_at' => Carbon::now(),
            'definition' => json_encode(['inputs' => [['key' => 'a'], ['key' => 'b']], 'outputs' => [], 'logic' => ['mode' => 'workflow', 'workflow' => ['nodes' => [['id' => 'n1', 'type' => 'llm', 'prompt' => '机密']], 'edges' => [['from' => 'n1', 'to' => 'end']]]]])]);
        $d = $this->getJson("/api/v1/ai/internal/customer-stats/7/tools/{$toolId}", self::H)->assertOk()
            ->assertJsonPath('data.definition_from', 'published')->assertJsonCount(2, 'data.definition.inputs')
            ->assertJsonPath('data.definition.logic.workflow.nodes.0.type', 'llm')->assertJsonPath('data.definition.logic.workflow.edges_count', 1);
        $this->assertStringNotContainsString('机密', $d->getContent());
    }
}
