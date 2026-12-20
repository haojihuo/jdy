<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\OutlineService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

class OutlineStageTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function outline(): OutlineService
    {
        return $this->app->make(OutlineService::class);
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    private function clarifyPayload(): array
    {
        return [
            'domain' => 'crm',
            'app' => ['name' => 'Sales'],
            'modules' => [
                ['key' => 'customer', 'name' => 'Customers', 'recommended' => true],
                ['key' => 'contract', 'name' => 'Contracts', 'recommended' => true, 'needsApproval' => true, 'needsPrint' => true],
                ['key' => 'aftersale', 'name' => 'Service', 'recommended' => false],
            ],
            'questions' => [],
        ];
    }

    private function outlinePayload(array $overrides = []): array
    {
        return $overrides + [
            'app' => ['name' => 'Sales CRM'],
            'columns' => [
                ['key' => 'grp_customer', 'name' => 'Customer area', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_customer', 'name' => 'Customers', 'node_type' => 'form', 'parent_key' => 'grp_customer', 'module' => 'customer'],
                ['key' => 'frm_contract', 'name' => 'Contracts', 'node_type' => 'flow_form', 'parent_key' => 'grp_customer', 'module' => 'contract', 'needsPrint' => true],
            ],
        ];
    }

    /** Drive a session up to a confirmed clarify stage. */
    private function sessionAtOutline(): AiGenSession
    {
        $this->deepseek->pushJson($this->clarifyPayload());

        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM for customers and contracts');

        $clarify = $this->app->make(ClarifyService::class);
        $clarify->generate($session);
        $clarify->submitAnswers($session, ['customer', 'contract'], [], true, 42);

        return $session->refresh();
    }

    public function test_generation_requires_a_confirmed_clarify_stage(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM for customers');

        $this->expectException(StageConflictException::class);

        $this->outline()->generate($session);
    }

    public function test_generation_stores_the_tree_and_waits_for_confirmation(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload());

        $this->outline()->generate($session);
        $session->refresh();

        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->status);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame('Sales CRM', $blueprint->appName());
        $this->assertCount(3, $blueprint->columns());
        $this->assertCount(2, $blueprint->formColumns());
        $this->assertCount(1, $blueprint->flowFormColumns());

        // 澄清阶段的结果必须原样保留，目录树只是往上叠一层
        $this->assertCount(3, $blueprint->modules());
        $this->assertSame(['customer', 'contract'], $blueprint->selectedModuleKeys());
    }

    public function test_the_prompt_carries_only_the_selected_modules(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload());

        $this->outline()->generate($session);

        $userPrompt = $this->deepseek->calls[1]['messages'][1]['content'];

        $this->assertStringContainsString('customer', $userPrompt);
        $this->assertStringContainsString('contract', $userPrompt);
        // aftersale 没被勾选，不该出现在提示词里
        $this->assertStringNotContainsString('aftersale', $userPrompt);
    }

    public function test_a_missing_module_is_repaired(): void
    {
        $session = $this->sessionAtOutline();

        $this->deepseek
            ->pushJson($this->outlinePayload([
                'columns' => [
                    ['key' => 'frm_customer', 'name' => 'Customers', 'node_type' => 'form', 'module' => 'customer'],
                ],
            ]))
            ->pushJson($this->outlinePayload());

        $this->outline()->generate($session);

        // clarify 1 次 + outline 2 次
        $this->assertCount(3, $this->deepseek->calls);
        $this->assertStringContainsString('contract', (string) $this->deepseek->lastRepairInstruction());
        $this->assertCount(2, $this->blueprintOf($session)->formColumns());
    }

    public function test_regenerating_the_tree_clears_previously_generated_forms(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload())->pushJson($this->outlinePayload());

        $this->outline()->generate($session);

        // 假装字段阶段已经跑过
        $repo = $this->app->make(BlueprintRepository::class);
        $repo->save($session, Stage::Outline, $this->blueprintOf($session)->with('forms', [
            'frm_customer' => ['title' => 'Customers', 'fields' => [['code' => 'name']]],
        ]), 'human', 42);

        $this->assertNotSame([], $this->blueprintOf($session)->forms());

        $this->outline()->generate($session->refresh());

        // 树换了，旧 key 上的字段全部失效，必须清掉而不是留着骗人
        $this->assertSame([], $this->blueprintOf($session)->forms());
    }

    public function test_generation_failure_marks_the_session_failed(): void
    {
        config(['deepseek.max_repair_rounds' => 0]);

        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson(['app' => ['name' => 'X']]);

        $this->expectException(GenerationFailedException::class);

        try {
            $this->outline()->generate($session);
        } finally {
            $this->assertSame(SessionStatus::Failed, $session->refresh()->status);
        }
    }

    // ---------- 人工编辑 ----------

    public function test_human_edits_are_normalised_and_saved_as_a_new_version(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload());
        $this->outline()->generate($session);

        $record = $this->outline()->updateColumns($session, [
            ['key' => 'grp_customer', 'name' => 'Customer area', 'node_type' => 'group'],
            ['key' => 'frm_customer', 'name' => 'Customer master', 'node_type' => 'form', 'parent_key' => 'grp_customer', 'module' => 'customer'],
            // 用户把合同从流程表单改成了普通表单
            ['key' => 'frm_contract', 'name' => 'Contracts', 'node_type' => 'form', 'parent_key' => 'grp_customer', 'module' => 'contract'],
        ], 'My CRM', false, 42);

        $this->assertSame('human', $record->source);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame('My CRM', $blueprint->appName());
        $this->assertSame([], $blueprint->flowFormColumns());
        $this->assertSame('Customer master', $blueprint->findColumn('frm_customer')['name']);
        // 还没确认，阶段不动
        $this->assertSame(Stage::Outline, $session->refresh()->stage);
    }

    public function test_human_edits_can_confirm_and_advance(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload());
        $this->outline()->generate($session);

        $this->outline()->updateColumns($session, $this->outlinePayload()['columns'], null, true, 42);

        $this->assertSame(Stage::Fields, $session->refresh()->stage);
    }

    public function test_human_edits_that_drop_a_selected_module_are_rejected(): void
    {
        $session = $this->sessionAtOutline();
        $this->deepseek->pushJson($this->outlinePayload());
        $this->outline()->generate($session);

        try {
            $this->outline()->updateColumns($session, [
                ['key' => 'frm_customer', 'name' => 'Customers', 'node_type' => 'form', 'module' => 'customer'],
            ], null, false, 42);
            $this->fail('dropping a selected module should be rejected');
        } catch (BlueprintValidationException $e) {
            $codes = array_column($e->validation->toArray()['issues'], 'code');
            $this->assertContains('outline.module_not_covered', $codes);
        }
    }

    public function test_human_edits_outside_the_outline_stage_are_rejected(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM for customers');

        $this->expectException(StageConflictException::class);

        $this->outline()->updateColumns($session, $this->outlinePayload()['columns'], null, false, 42);
    }
}
