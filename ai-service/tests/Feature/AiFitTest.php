<?php

namespace Tests\Feature;

use App\Domain\CapabilityFit\CapabilityCatalog;
use App\Domain\CapabilityFit\CapabilityFitRecord;
use App\Domain\CustomPage\CustomPage;
use App\Domain\Generation\Stages\PrecheckService;
use App\Domain\Rules\RuleService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 契约 17 · A8：目录之后逐条判需求点用哪种标准能力，标准能力做不到的才出自定义页面需求书；可改判。
 */
class AiFitTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function headers(int $companyId = 7): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => '42'];
    }

    private function fitPayload(int $customPages = 1): array
    {
        $items = [
            ['point_key' => 'customer_book', 'point' => '登记客户档案', 'solution' => 'form', 'targets' => ['frm_customer', 'frm_missing'], 'reason' => '普通表单即可', 'confidence' => 0.95],
            ['point_key' => 'contract_approval', 'point' => '合同审批', 'solution' => 'flow_form', 'targets' => ['frm_contract'], 'reason' => '流程表单', 'confidence' => 0.9],
        ];
        for ($i = 1; $i <= $customPages; $i++) {
            $items[] = ['point_key' => "board_{$i}", 'point' => "销售作战地图 {$i}", 'solution' => 'custom_page', 'reason' => '要在一屏里按地区拖拽排班，标准看板做不到交互', 'confidence' => 0.7 + $i / 100, 'page' => ['name' => "作战地图{$i}", 'parent_key' => 'grp_sales']];
        }

        return ['summary' => '大部分用标准能力', 'items' => $items];
    }

    private function specPayload(AiGenSession $session): array
    {
        $fields = $this->blueprintOf($session)->fields('frm_customer');
        $code = (string) $fields[0]['code'];

        return [
            'title' => '销售作战地图', 'goal' => '一屏看各地区客户', 'audience' => '销售经理',
            'data_sources' => [['form_key' => 'frm_customer', 'fields' => [$code, 'no_such_code'], 'usage' => '按地区汇总', 'filters' => '本人负责']],
            'layout' => ['顶部：指标卡', '中部：地区分布'], 'interactions' => ['点击地区看明细'], 'permissions' => '只读', 'acceptance' => ['能按地区筛选'],
        ];
    }

    public function test_generate_builds_match_table_and_writes_specs_for_custom_pages(): void
    {
        $session = $this->walkToPrecheck();
        $this->deepseek->pushJson($this->fitPayload())->pushJson($this->specPayload($session));
        $before = count($this->deepseek->calls);

        $r = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();

        $this->assertCount($before + 2, $this->deepseek->calls);
        // 能力边界清单在提示词里
        $this->assertStringContainsString(mb_substr(CapabilityCatalog::text(), 0, 30), $this->deepseek->calls[$before]['messages'][0]['content']);

        $this->assertSame('done', $r->json('data.status'));
        $this->assertSame(['total' => 3, 'standard' => 2, 'custom_page' => 1, 'unsupported' => 0], $r->json('data.counts'));
        $this->assertSame(['frm_customer'], $r->json('data.items.0.targets'));
        $this->assertSame('custom_page', $r->json('data.items.2.solution'));
        $this->assertSame('spec_ready', $r->json('data.items.2.custom_page.status'));

        $page = CustomPage::query()->firstOrFail();
        $this->assertSame('作战地图1', $page->name);
        $this->assertSame('grp_sales', $page->parent_key);
        $this->assertStringStartsWith('【按需求书自动生成页面】', (string) $page->spec_text);
        $this->assertCount(1, $page->spec['data_sources'][0]['fields']);

        // 其他企业看不到
        $this->withHeaders($this->headers(8))->getJson("/api/v1/ai/sessions/{$session->id}/capability-fit")->assertStatus(404);
    }

    public function test_custom_page_rule_is_fed_back_once_then_truncated(): void
    {
        $session = $this->walkToPrecheck();
        app(RuleService::class)->create(7, ['type' => 'custom_page', 'title' => '不要自定义页面', 'params' => ['disallow' => true]], 42);
        $this->deepseek->pushJson($this->fitPayload(2))->pushJson($this->fitPayload(1));
        $before = count($this->deepseek->calls);

        $r = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();

        $this->assertCount($before + 2, $this->deepseek->calls);
        $this->assertStringContainsString('不要自定义页面', json_encode($this->deepseek->calls[$before + 1]['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $r->json('data.counts.custom_page'));
        $this->assertSame(1, $r->json('data.counts.unsupported'));
        $this->assertSame(0, CustomPage::query()->count());
    }

    public function test_override_creates_and_removes_pending_pages(): void
    {
        $session = $this->walkToPrecheck();
        $this->deepseek->pushJson($this->fitPayload(0));
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();
        $this->assertSame(0, CustomPage::query()->count());

        $r = $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", [
            'solution' => 'custom_page', 'reason' => '客户要地图', 'page_name' => '客户地图',
        ])->assertOk();
        $this->assertTrue($r->json('data.items.0.overridden'));
        $this->assertSame('form', $r->json('data.items.0.original_solution'));
        $this->assertSame('spec_pending', $r->json('data.items.0.custom_page.status'));
        $this->assertSame('客户地图', CustomPage::query()->firstOrFail()->name);

        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", ['solution' => 'bogus'])->assertStatus(422);
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/nope", ['solution' => 'form'])->assertStatus(422);

        // 已经建到系统里的不让改走
        CustomPage::query()->update(['column_id' => 301]);
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", ['solution' => 'form'])->assertStatus(422);
        CustomPage::query()->update(['column_id' => null]);

        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", ['solution' => 'form'])->assertOk();
        $this->assertSame(0, CustomPage::query()->count());
    }

    public function test_override_respects_custom_page_rules_and_session_limit(): void
    {
        // XA · RA P2-3：人工改判与模型产出同一套上限，不能靠改判绕过「禁止 / 限量自定义页面」与单会话上限
        $session = $this->walkToPrecheck();
        $this->deepseek->pushJson($this->fitPayload(1))->pushJson($this->specPayload($session));
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();
        $this->assertSame(1, CustomPage::query()->count());

        // 规则：最多 1 个 → 再改判一个就 422
        $rule = app(RuleService::class)->create(7, ['type' => 'custom_page', 'title' => '页面限量', 'params' => ['max_pages' => 1]], 42);
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", ['solution' => 'custom_page'])
            ->assertStatus(422)->assertJsonPath('code', 'AI_FIT_INVALID');
        $this->assertSame(1, CustomPage::query()->count());
        // 已经是自定义页面的那条改名不算新增
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/board_1", ['solution' => 'custom_page', 'page_name' => '新名字'])->assertOk();

        // 规则：禁止
        app(RuleService::class)->create(7, ['type' => 'custom_page', 'title' => '禁止页面', 'params' => ['disallow' => true]], 42);
        $r = $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/contract_approval", ['solution' => 'custom_page'])->assertStatus(422);
        $this->assertStringContainsString('禁止页面', (string) $r->json('message'));
        // 改走不受限制
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/board_1", ['solution' => 'unsupported'])->assertOk();
        $this->assertSame(0, CustomPage::query()->count());
        $this->assertNotNull($rule);
    }

    public function test_override_cannot_exceed_session_limit_without_rules(): void
    {
        $session = $this->walkToPrecheck();
        $this->deepseek->pushJson($this->fitPayload(CustomPage::MAX_PER_SESSION));
        for ($i = 0; $i < CustomPage::MAX_PER_SESSION; $i++) {
            $this->deepseek->pushJson($this->specPayload($session));
        }
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();
        $this->withHeaders($this->headers())->putJson("/api/v1/ai/sessions/{$session->id}/capability-fit/customer_book", ['solution' => 'custom_page'])
            ->assertStatus(422);
        $this->assertSame(CustomPage::MAX_PER_SESSION, CustomPage::query()->count());
    }

    public function test_precheck_carries_custom_page_reference_for_import(): void
    {
        $session = $this->walkToPrecheck();
        $this->deepseek->pushJson($this->fitPayload())->pushJson($this->specPayload($session));
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertOk();

        app(PrecheckService::class)->run($session->refresh(), 42);

        $this->assertSame($session->id, (int) $this->blueprintOf($session)->get('custom_pages_ref.session_id'));
        $this->assertSame(CapabilityFitRecord::DONE, CapabilityFitRecord::query()->firstOrFail()->status);
    }

    public function test_fit_can_be_switched_off(): void
    {
        config(['ai_generation.capability_fit' => false]);
        $session = $this->walkToPrecheck();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$session->id}/capability-fit/generate")->assertStatus(409);
        $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$session->id}/capability-fit")->assertOk()->assertJsonPath('data.enabled', false);
    }
}
