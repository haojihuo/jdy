<?php

namespace Tests\Feature;

use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Stages\PrecheckService;
use App\Domain\Generation\SessionService;
use App\Domain\Rules\GenerationRule;
use App\Domain\Rules\RuleChecker;
use App\Domain\Rules\RuleService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 契约 17 · A7：平台级 + 企业级生成规则（接口、提示词注入、机检回灌一次、预检标出）。
 */
class AiRulesTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function headers(int $companyId = 7, int $userId = 42, bool $platform = false): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId]
            + ($platform ? ['X-Platform-Company' => '1'] : []);
    }

    private function rule(?int $companyId, array $attrs): GenerationRule
    {
        return app(RuleService::class)->create($companyId, $attrs, 42);
    }

    private function clarifyPayload(): array
    {
        return ['domain' => 'crm', 'app' => ['name' => 'Sales'], 'modules' => [
            ['key' => 'customer', 'name' => 'Customers'],
            ['key' => 'contract', 'name' => 'Contracts', 'needsApproval' => true],
            ['key' => 'aftersale', 'name' => 'Service'],
        ], 'questions' => []];
    }

    public function test_company_rules_crud_and_isolation(): void
    {
        $created = $this->withHeaders($this->headers())->postJson('/api/v1/ai/rules', [
            'type' => 'required_field', 'title' => '每张表单都带备注', 'params' => ['label' => '备注', 'field_type' => 'textarea', 'junk' => 1],
        ])->assertStatus(201);
        $id = $created->json('data.id');
        $this->assertSame('company', $created->json('data.scope'));
        $this->assertSame(['label' => '备注', 'field_type' => 'textarea', 'applies_to' => 'all'], $created->json('data.params'));

        $this->withHeaders($this->headers())->postJson('/api/v1/ai/rules', ['type' => 'nope', 'title' => 'x'])->assertStatus(422);

        $list = $this->withHeaders($this->headers())->getJson('/api/v1/ai/rules')->assertOk();
        $this->assertCount(1, $list->json('data.company'));
        $this->assertTrue($list->json('data.company.0.checkable'));

        // 别的企业看不到、改不了
        $this->withHeaders($this->headers(8))->getJson('/api/v1/ai/rules')->assertOk()->assertJsonCount(0, 'data.company');
        $this->withHeaders($this->headers(8))->putJson("/api/v1/ai/rules/{$id}", ['title' => 'hack'])->assertStatus(404);
        $this->withHeaders($this->headers(8))->deleteJson("/api/v1/ai/rules/{$id}")->assertStatus(404);

        $this->withHeaders($this->headers())->putJson("/api/v1/ai/rules/{$id}", ['title' => '备注必填', 'enabled' => false])->assertOk()->assertJsonPath('data.title', '备注必填');
        $this->assertSame([], app(RuleService::class)->effective(7));
        $this->withHeaders($this->headers())->deleteJson("/api/v1/ai/rules/{$id}")->assertOk();
        $this->assertSame(0, GenerationRule::query()->count());
    }

    public function test_platform_rules_need_platform_admin_and_mandatory_cannot_be_switched_off(): void
    {
        $this->withHeaders($this->headers())->postJson('/api/v1/ai/platform-rules', ['type' => 'forbidden', 'title' => 't', 'params' => ['words' => ['测试']]])->assertStatus(403);
        $this->withHeaders($this->headers())->getJson('/api/v1/ai/platform-rules')->assertStatus(403);

        $mandatory = $this->withHeaders($this->headers(1, 1, true))->postJson('/api/v1/ai/platform-rules', [
            'type' => 'forbidden', 'title' => '禁止测试字样', 'params' => ['words' => '测试，临时'], 'mandatory' => true,
        ])->assertStatus(201);
        $soft = $this->withHeaders($this->headers(1, 1, true))->postJson('/api/v1/ai/platform-rules', [
            'type' => 'naming', 'title' => '表单名不超过 12 个字', 'params' => ['target' => 'form', 'max_length' => 12],
        ])->assertStatus(201);
        $this->assertSame(['测试', '临时'], $mandatory->json('data.params.words'));
        $this->assertTrue($mandatory->json('data.mandatory'));

        // 企业：平台规则只能开关，强制的关不掉
        $this->withHeaders($this->headers())->putJson('/api/v1/ai/rules/'.$mandatory->json('data.id').'/switch', ['enabled' => false])->assertStatus(422);
        $this->withHeaders($this->headers())->putJson('/api/v1/ai/rules/'.$soft->json('data.id').'/switch', ['enabled' => false])->assertOk();
        // 企业不能直接改平台规则
        $this->withHeaders($this->headers())->putJson('/api/v1/ai/rules/'.$soft->json('data.id'), ['title' => 'x'])->assertStatus(404);

        $titles = array_column(app(RuleService::class)->effective(7), 'title');
        $this->assertSame(['禁止测试字样'], $titles);
        $this->assertSame(['禁止测试字样', '表单名不超过 12 个字'], array_column(app(RuleService::class)->effective(8), 'title'));

        // 企业只看得到条数，看不到平台规则写了什么（契约 30 · 2.7）
        $view = $this->withHeaders($this->headers())->getJson('/api/v1/ai/rules')->assertOk()->assertJsonPath('data.platform_count', 1);
        $this->assertNull($view->json('data.platform'));
        $this->assertStringNotContainsString('禁止测试字样', $view->getContent());
        $this->withHeaders($this->headers(8))->getJson('/api/v1/ai/rules')->assertJsonPath('data.platform_count', 2);
        // 平台管理页照旧
        $this->withHeaders($this->headers(1, 1, true))->getJson('/api/v1/ai/platform-rules')->assertOk()->assertJsonCount(2, 'data.rules')->assertJsonCount(7, 'data.templates');

        // 检查结果里也不带平台规则的标题，只说是平台要求、哪里不符合
        $v = RuleChecker::checkOutline(app(RuleService::class)->effective(8), '测试系统', []);
        $this->assertSame('平台统一要求', $v[0]['rule_title']);
        $this->assertStringContainsString('测试', $v[0]['message']);
    }

    public function test_rules_are_injected_into_stage_prompts(): void
    {
        $this->rule(7, ['type' => 'other', 'title' => '所有表单都要能导出 Excel', 'content' => '所有表单都要能导出 Excel。']);
        $this->deepseek->pushJson($this->clarifyPayload());

        $session = app(SessionService::class)->create(7, 42, 'A CRM with customers');
        app(ClarifyService::class)->generate($session);

        $system = $this->deepseek->calls[0]['messages'][0]['content'];
        $this->assertStringContainsString('所有表单都要能导出 Excel', $system);
        $this->assertStringContainsString('【通用模式】', $system);

        // 别的企业的规则不进来
        $this->deepseek->pushJson($this->clarifyPayload());
        $other = app(SessionService::class)->create(8, 42, 'A CRM with customers');
        app(ClarifyService::class)->generate($other);
        $this->assertStringNotContainsString('导出 Excel', $this->deepseek->calls[1]['messages'][0]['content']);
    }

    public function test_outline_violation_is_fed_back_once_then_passes(): void
    {
        $this->rule(7, ['type' => 'forbidden', 'title' => '禁止测试字样', 'params' => ['words' => ['测试'], 'targets' => ['form']]]);
        $this->deepseek->pushJson($this->clarifyPayload());
        $session = app(SessionService::class)->create(7, 42, 'A CRM with customers');
        $clarify = app(ClarifyService::class);
        $clarify->generate($session);
        $clarify->submitAnswers($session, ['customer', 'contract', 'aftersale'], [], true, 42);

        $columns = static fn (string $name): array => ['app' => ['name' => 'Sales CRM'], 'columns' => [
            ['key' => 'grp_sales', 'name' => 'Sales', 'node_type' => 'group'],
            ['key' => 'frm_customer', 'name' => $name, 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'customer'],
            ['key' => 'frm_contract', 'name' => '销售合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales', 'module' => 'contract'],
            ['key' => 'frm_ticket', 'name' => '售后工单', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'aftersale'],
        ]];
        $this->deepseek->pushJson($columns('测试客户档案'))->pushJson($columns('客户档案'));
        $before = count($this->deepseek->calls);

        app(OutlineService::class)->generate($session->refresh());

        $this->assertCount($before + 2, $this->deepseek->calls);
        $repair = json_encode($this->deepseek->calls[$before + 1]['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('禁止测试字样', $repair);
        $names = array_column($this->blueprintOf($session->refresh())->columns(), 'name');
        $this->assertContains('客户档案', $names);
    }

    public function test_checker_reports_violations_by_type(): void
    {
        $rules = [
            ['id' => 1, 'type' => 'required_field', 'title' => '备注', 'params' => ['label' => '备注', 'applies_to' => 'all'], 'scope' => 'company', 'mandatory' => false, 'stages' => []],
            ['id' => 2, 'type' => 'field_type', 'title' => '金额用数字', 'params' => ['label_contains' => '金额', 'field_type' => 'number'], 'scope' => 'platform', 'mandatory' => true, 'stages' => []],
            ['id' => 3, 'type' => 'naming', 'title' => '短名', 'params' => ['target' => 'form', 'max_length' => 4], 'scope' => 'company', 'mandatory' => false, 'stages' => []],
        ];
        $v = RuleChecker::checkForm($rules, 'frm_a', '销售合同台账', 'form', [
            ['code' => 'f1', 'label' => '合同金额', 'type' => 'input_text', 'parentId' => null],
        ]);
        // 表单名的命名规则在目录那一步查，字段这一步只查字段
        $this->assertEqualsCanonicalizing([1, 2], array_column($v, 'rule_id'));
        $this->assertNotSame('', RuleChecker::repairText($v));
        $outline = RuleChecker::checkOutline($rules, '销售', [['key' => 'frm_a', 'name' => '销售合同台账', 'node_type' => 'form']]);
        $this->assertSame([3], array_column($outline, 'rule_id'));

        $ok = RuleChecker::checkForm($rules, 'frm_a', '合同', 'form', [
            ['code' => 'f1', 'label' => '合同金额', 'type' => 'number', 'parentId' => null],
            ['code' => 'f2', 'label' => '备注', 'type' => 'textarea', 'parentId' => null],
        ]);
        $this->assertSame([], $ok);
    }

    public function test_precheck_flags_remaining_violations(): void
    {
        $session = $this->walkToPrecheck();
        $this->rule(7, ['type' => 'required_field', 'title' => '每张表单都带备注', 'params' => ['label' => '这个字段不存在']]);

        app(PrecheckService::class)->run($session, 42);

        $issues = $this->blueprintOf($session->refresh())->get('precheck.issues');
        $hits = array_values(array_filter($issues, static fn (array $i): bool => $i['code'] === 'rule.violated'));
        $this->assertNotEmpty($hits);
        $this->assertSame('warning', $hits[0]['level']);
        $this->assertTrue($this->blueprintOf($session)->precheckPassed());
    }
}
