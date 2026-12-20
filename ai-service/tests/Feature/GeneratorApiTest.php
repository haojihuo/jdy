<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

class GeneratorApiTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, string> tenant context as the gateway forwards it */
    private function headers(int $companyId = 7, int $userId = 42): array
    {
        return [
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
    }

    private function clarifyPayload(): array
    {
        return [
            'domain' => 'crm',
            'app' => ['name' => 'Sales'],
            'modules' => [
                ['key' => 'customer', 'name' => 'Customers'],
                ['key' => 'contact', 'name' => 'Contacts'],
                ['key' => 'opportunity', 'name' => 'Deals'],
            ],
            'questions' => [
                ['key' => 'process', 'title' => 'Which stages?', 'type' => 'multiple', 'required' => true, 'options' => [
                    ['key' => 'lead', 'label' => 'Lead'],
                    ['key' => 'quote', 'label' => 'Quote'],
                ]],
            ],
        ];
    }

    private function createSession(int $companyId = 7): int
    {
        $response = $this->withHeaders($this->headers($companyId))
            ->postJson('/api/v1/ai/sessions', ['intent_text' => 'A sales system for customers and deals']);

        $response->assertStatus(201);

        return (int) $response->json('data.id');
    }

    public function test_meta_reports_configuration_and_the_field_type_catalog(): void
    {
        $response = $this->withHeaders($this->headers())->getJson('/api/v1/ai/meta');

        $response->assertOk();
        $this->assertTrue($response->json('data.deepseek_configured'));
        $this->assertCount(22, $response->json('data.field_types'));
        $this->assertCount(9, $response->json('data.stages'));

        // the key itself must never leak, in any shape
        $this->assertStringNotContainsString('test-key', $response->getContent());
    }

    public function test_creating_a_session_requires_the_company_header(): void
    {
        $this->postJson('/api/v1/ai/sessions', ['intent_text' => 'Anything at all'], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }

    public function test_intent_text_is_validated(): void
    {
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => 'ab'])
            ->assertStatus(422);
    }

    public function test_sessions_are_isolated_per_company(): void
    {
        $sessionId = $this->createSession(7);

        $this->withHeaders($this->headers(7))->getJson("/api/v1/ai/sessions/{$sessionId}")->assertOk();

        // another tenant must not even learn that the session exists
        $this->withHeaders($this->headers(8))
            ->getJson("/api/v1/ai/sessions/{$sessionId}")
            ->assertStatus(404)
            ->assertJsonPath('code', 'SESSION_NOT_FOUND');
    }

    public function test_clarify_generation_and_answer_submission_walk_the_stage_forward(): void
    {
        $this->deepseek->pushJson($this->clarifyPayload());

        $sessionId = $this->createSession();

        $generated = $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify");

        $generated->assertOk()
            ->assertJsonPath('data.session.stage', 'clarify')
            ->assertJsonPath('data.session.status', 'awaiting_confirmation')
            ->assertJsonCount(3, 'data.clarify.modules')
            ->assertJsonCount(1, 'data.clarify.questions');

        $confirmed = $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify/answers", [
                'selected_module_keys' => ['customer', 'opportunity'],
                'answers' => ['process' => ['lead']],
            ]);

        $confirmed->assertOk()
            ->assertJsonPath('data.session.stage', 'outline')
            ->assertJsonPath('data.session.status', 'active');
    }

    public function test_answer_submission_returns_a_locatable_issue_list(): void
    {
        $this->deepseek->pushJson($this->clarifyPayload());

        $sessionId = $this->createSession();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")->assertOk();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify/answers", [
                'selected_module_keys' => ['customer'],
                'answers' => [],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BLUEPRINT_INVALID')
            ->assertJsonPath('validation.issues.0.code', 'clarify.answer_required')
            ->assertJsonPath('validation.issues.0.path', 'questions.0');
    }

    public function test_confirming_a_stage_with_no_result_is_rejected(): void
    {
        $sessionId = $this->createSession();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/confirm")
            ->assertStatus(422)
            ->assertJsonPath('code', 'STAGE_CONFLICT');
    }

    public function test_generation_failure_reports_a_retryable_bad_gateway(): void
    {
        config(['deepseek.max_repair_rounds' => 0]);
        $this->deepseek->pushRaw('not json at all');

        $sessionId = $this->createSession();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")
            ->assertStatus(502)
            ->assertJsonPath('code', 'GENERATION_FAILED')
            ->assertJsonPath('stage', 'clarify')
            ->assertJsonPath('retryable', true);
    }

    public function test_message_history_never_exposes_the_reasoning_chain(): void
    {
        // deepseek-reasoner returns reasoning_content; it is stored but must never be served
        $this->app->instance(DeepSeekClient::class, $reasoning = new class extends FakeDeepSeekClient
        {
            public function chatJson(array $messages, array $options = []): ChatResult
            {
                return new ChatResult(
                    content: json_encode([
                        'domain' => 'crm',
                        'app' => ['name' => 'Sales'],
                        'modules' => [
                            ['key' => 'a', 'name' => 'A'], ['key' => 'b', 'name' => 'B'], ['key' => 'c', 'name' => 'C'],
                        ],
                        'questions' => [],
                    ]),
                    usage: new TokenUsage(10, 10, 20),
                    model: 'deepseek-reasoner',
                    reasoningContent: 'SECRET-CHAIN-OF-THOUGHT',
                );
            }
        });

        $sessionId = $this->createSession();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")->assertOk();

        $messages = $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$sessionId}/messages");

        $messages->assertOk();
        $this->assertStringNotContainsString('SECRET-CHAIN-OF-THOUGHT', $messages->getContent());
        $this->assertStringNotContainsString('reasoning', $messages->getContent());
        // 发给模型的提示词和模型原始输出也只留在库里，不经接口出去
        $this->assertNotEmpty(\App\Models\AiGenMessage::query()->where('session_id', $sessionId)->where('is_conversation', false)->pluck('id'));
        $this->assertSame([], $messages->json('data'));

        // but it is persisted, so a failed generation can still be diagnosed
        $this->assertDatabaseHas('ai_gen_messages', ['reasoning_content' => 'SECRET-CHAIN-OF-THOUGHT']);
        unset($reasoning);
    }

    public function test_version_history_grows_with_each_generation_and_edit(): void
    {
        $this->deepseek->pushJson($this->clarifyPayload());

        $sessionId = $this->createSession();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")->assertOk();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify/answers", [
                'selected_module_keys' => ['customer'],
                'answers' => ['process' => ['lead']],
                'confirm' => false,
            ])->assertOk();

        $versions = $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$sessionId}/versions");

        $versions->assertOk()->assertJsonCount(2, 'data');
        // newest first, and the human edit is attributed as such
        $this->assertSame('human', $versions->json('data.0.source'));
        $this->assertSame('ai', $versions->json('data.1.source'));
    }

    public function test_the_outline_endpoints_generate_edit_and_confirm_the_tree(): void
    {
        $this->deepseek
            ->pushJson($this->clarifyPayload())
            ->pushJson([
                'app' => ['name' => 'Sales CRM'],
                'columns' => [
                    ['key' => 'grp_sales', 'name' => 'Sales', 'node_type' => 'group'],
                    ['key' => 'frm_customer', 'name' => 'Customers', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'customer'],
                    ['key' => 'frm_contact', 'name' => 'Contacts', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'contact'],
                    ['key' => 'frm_deal', 'name' => 'Deals', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales', 'module' => 'opportunity'],
                ],
            ]);

        $sessionId = $this->createSession();

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")->assertOk();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify/answers", [
                'selected_module_keys' => ['customer', 'contact', 'opportunity'],
                'answers' => ['process' => ['lead']],
            ])->assertOk();

        $generated = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/outline");

        $generated->assertOk()
            ->assertJsonPath('data.session.stage', 'outline')
            ->assertJsonPath('data.outline.app.name', 'Sales CRM')
            ->assertJsonPath('data.outline.counts.total', 4)
            ->assertJsonPath('data.outline.counts.groups', 1)
            ->assertJsonPath('data.outline.counts.forms', 3)
            ->assertJsonPath('data.outline.counts.flow_forms', 1);

        $columns = $generated->json('data.outline.columns');

        // rename one form, then confirm in the same call
        $columns[1]['name'] = 'Customer master';

        $this->withHeaders($this->headers())
            ->putJson("/api/v1/ai/sessions/{$sessionId}/outline", ['columns' => $columns, 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.session.stage', 'fields')
            ->assertJsonPath('data.outline.columns.1.name', 'Customer master');
    }

    public function test_the_outline_update_endpoint_validates_node_type(): void
    {
        $sessionId = $this->createSession();

        $this->withHeaders($this->headers())
            ->putJson("/api/v1/ai/sessions/{$sessionId}/outline", [
                'columns' => [['name' => 'Dashboards', 'node_type' => 'dashboard']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('columns.0.node_type');
    }

    /** Walk the HTTP API up to a confirmed outline with three form columns. */
    private function sessionAtFields(): int
    {
        $this->deepseek
            ->pushJson($this->clarifyPayload())
            ->pushJson([
                'app' => ['name' => 'Sales CRM'],
                'columns' => [
                    ['key' => 'grp_sales', 'name' => 'Sales', 'node_type' => 'group'],
                    ['key' => 'frm_customer', 'name' => 'Customers', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'customer'],
                    ['key' => 'frm_contact', 'name' => 'Contacts', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'contact'],
                    ['key' => 'frm_deal', 'name' => 'Deals', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales', 'module' => 'opportunity'],
                ],
            ]);

        $sessionId = $this->createSession();

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/clarify")->assertOk();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/clarify/answers", [
                'selected_module_keys' => ['customer', 'contact', 'opportunity'],
                'answers' => ['process' => ['lead']],
            ])->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/outline")->assertOk();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.stage', 'fields');

        return $sessionId;
    }

    private function fieldsPayload(string $title, string $relationTarget = ''): array
    {
        $fields = [
            ['key' => 'name', 'label' => 'Name', 'type' => 'input_text', 'required' => true],
            ['key' => 'code', 'label' => 'Code', 'type' => 'serial_number'],
            ['key' => 'owner', 'label' => 'Owner', 'type' => 'member_picker'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ['key' => 'remark', 'label' => 'Remark', 'type' => 'textarea'],
        ];

        if ($relationTarget !== '') {
            $fields[] = [
                'key' => 'customer', 'label' => 'Customer', 'type' => 'select_data',
                'relation' => ['targetFormKey' => $relationTarget, 'displayFields' => ['Name']],
            ];
        }

        return ['title' => $title, 'fields' => $fields];
    }

    public function test_the_fields_endpoints_generate_per_form_and_report_progress(): void
    {
        $sessionId = $this->sessionAtFields();

        $this->deepseek
            ->pushJson($this->fieldsPayload('Customers'))
            ->pushJson($this->fieldsPayload('Contacts', 'frm_customer'))
            ->pushJson($this->fieldsPayload('Deals', 'frm_customer'));

        $generated = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields");

        $generated->assertOk()
            ->assertJsonPath('data.session.stage', 'fields')
            ->assertJsonPath('data.fields.counts.total', 3)
            ->assertJsonPath('data.fields.counts.generated', 3)
            ->assertJsonPath('data.fields.counts.failed', 0)
            ->assertJsonPath('data.fields.forms.1.relation_count', 1);

        // the overview must stay light: no fieldSchema payload in it
        $this->assertStringNotContainsString('fieldSchema', $generated->getContent());

        $form = $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$sessionId}/fields/frm_customer");

        $form->assertOk()
            ->assertJsonPath('data.node_type', 'form')
            ->assertJsonCount(5, 'data.document.fieldSchema')
            ->assertJsonPath('data.document.formSchema.layoutMode', 'triple');
    }

    public function test_a_form_can_be_edited_and_regenerated_on_its_own(): void
    {
        $sessionId = $this->sessionAtFields();

        $this->deepseek
            ->pushJson($this->fieldsPayload('Customers'))
            ->pushJson($this->fieldsPayload('Contacts'))
            ->pushJson($this->fieldsPayload('Deals'));
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields")->assertOk();

        $edited = $this->fieldsPayload('Customer master')['fields'];
        $edited[0]['label'] = 'Customer name';

        $this->withHeaders($this->headers())
            ->putJson("/api/v1/ai/sessions/{$sessionId}/fields/frm_customer", [
                'title' => 'Customer master',
                'fields' => $edited,
            ])
            ->assertOk()
            ->assertJsonPath('data.form.document.formSchema.title', 'Customer master')
            ->assertJsonPath('data.form.document.fieldSchema.0.label', 'Customer name');

        // regenerating one form must not spend a call on the other two
        $callsBefore = count($this->deepseek->calls);
        $this->deepseek->pushJson($this->fieldsPayload('Deals'));

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/fields", ['column_keys' => ['frm_deal']])
            ->assertOk()
            ->assertJsonPath('data.fields.counts.generated', 3);

        $this->assertCount($callsBefore + 1, $this->deepseek->calls);
    }

    public function test_a_form_that_is_not_a_form_cannot_be_edited(): void
    {
        $sessionId = $this->sessionAtFields();

        $this->withHeaders($this->headers())
            ->putJson("/api/v1/ai/sessions/{$sessionId}/fields/grp_sales", [
                'fields' => $this->fieldsPayload('Sales')['fields'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'BLUEPRINT_INVALID')
            ->assertJsonPath('validation.issues.0.code', 'fields.unknown_form');
    }

    public function test_the_relations_endpoint_reports_resolved_links(): void
    {
        $sessionId = $this->sessionAtFields();

        $this->deepseek
            ->pushJson($this->fieldsPayload('Customers'))
            ->pushJson($this->fieldsPayload('Contacts', 'frm_customer'))
            ->pushJson($this->fieldsPayload('Deals', 'frm_customer'));
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields")->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields/confirm")->assertOk();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/relations")
            ->assertOk()
            ->assertJsonPath('data.session.stage', 'relations')
            ->assertJsonCount(2, 'data.relations.relations')
            ->assertJsonPath('data.relations.relations.0.to_form_key', 'frm_customer');
    }

    /** Walk the HTTP API to the artifacts stage. */
    private function sessionAtArtifacts(): int
    {
        $sessionId = $this->sessionAtFields();

        $this->deepseek
            ->pushJson($this->fieldsPayload('Customers'))
            ->pushJson($this->fieldsPayload('Contacts'))
            ->pushJson($this->fieldsPayload('Deals'));

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields")->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/fields/confirm")->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/relations")->assertOk();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.stage', 'artifacts');

        return $sessionId;
    }

    public function test_the_artifacts_endpoint_offers_the_pattern_menus(): void
    {
        $sessionId = $this->sessionAtArtifacts();

        $response = $this->withHeaders($this->headers())->getJson("/api/v1/ai/sessions/{$sessionId}/artifacts");

        $response->assertOk()
            ->assertJsonPath('data.artifacts.counts.approval_flows', 0)
            ->assertJsonPath('data.artifacts.counts.flow_forms', 1);

        $approval = collect($response->json('data.patterns.approval_flow'))->pluck('code')->all();
        $print = collect($response->json('data.patterns.print_template'))->pluck('code')->all();

        $this->assertContains('amount_threshold', $approval);
        $this->assertContains('standard_document', $print);
    }

    public function test_generating_artifacts_reports_a_summary_without_the_whole_grid(): void
    {
        $sessionId = $this->sessionAtArtifacts();

        $this->deepseek->pushJson([
            'approval_flows' => [[
                'columnKey' => 'frm_deal',
                'patternCode' => 'two_level',
                'params' => [],
            ]],
            'print_templates' => [[
                'columnKey' => 'frm_deal',
                'patternCode' => 'standard_document',
                'name' => 'Deal sheet',
                'params' => ['headerFieldKeys' => ['name', 'code', 'amount']],
            ]],
        ]);

        $generated = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/artifacts");

        $generated->assertOk()
            ->assertJsonPath('data.artifacts.counts.approval_flows', 1)
            ->assertJsonPath('data.artifacts.counts.print_templates', 1)
            ->assertJsonPath('data.artifacts.approval_flows.0.node_count', 2)
            ->assertJsonPath('data.artifacts.print_templates.0.name', 'Deal sheet')
            ->assertJsonPath('data.artifacts.print_templates.0.has_subform', false);

        // 概览里不带打印网格
        $this->assertStringNotContainsString('"cells"', $generated->getContent());

        // 完整 TemplateData 单独拉
        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$sessionId}/artifacts/print/0")
            ->assertOk()
            ->assertJsonPath('data.data.paper.type', 'A4')
            ->assertJsonStructure(['data' => ['name', 'data' => ['cells', 'colWidths', 'merges', 'printOptions']]]);

        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$sessionId}/artifacts/print/9")
            ->assertStatus(404)
            ->assertJsonPath('code', 'TEMPLATE_NOT_FOUND');
    }

    public function test_the_artifacts_update_endpoint_validates_the_selection(): void
    {
        $sessionId = $this->sessionAtArtifacts();

        $this->withHeaders($this->headers())
            ->putJson("/api/v1/ai/sessions/{$sessionId}/artifacts", ['approval_flows' => [['params' => []]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approval_flows.0.columnKey', 'approval_flows.0.patternCode', 'print_templates']);
    }

    public function test_the_precheck_endpoints_report_and_gate_the_import(): void
    {
        $sessionId = $this->sessionAtArtifacts();

        $this->deepseek->pushJson([
            'approval_flows' => [['columnKey' => 'frm_deal', 'patternCode' => 'single_approver', 'params' => []]],
            'print_templates' => [[
                'columnKey' => 'frm_deal',
                'patternCode' => 'simple_record',
                'name' => 'Deal sheet',
                'params' => ['headerFieldKeys' => ['name', 'code', 'amount']],
            ]],
        ]);

        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/artifacts")->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/artifacts/confirm")->assertOk();

        // 还没跑过时要明确是 never run，而不是看起来像通过了
        $this->withHeaders($this->headers())
            ->getJson("/api/v1/ai/sessions/{$sessionId}/precheck")
            ->assertOk()
            ->assertJsonPath('data.precheck.ran', false)
            ->assertJsonPath('data.precheck.passed', false);

        $report = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/precheck");

        $report->assertOk()
            ->assertJsonPath('data.precheck.ran', true)
            ->assertJsonPath('data.precheck.passed', true)
            ->assertJsonPath('data.precheck.summary.errors', 0)
            ->assertJsonPath('data.precheck.stats.columns', 4)
            ->assertJsonStructure(['data' => ['precheck' => ['issues', 'summary' => ['by_category']]]]);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/precheck/confirm")
            ->assertOk()
            ->assertJsonPath('data.stage', 'import');
    }

    public function test_a_failing_precheck_returns_locatable_issues_and_refuses_to_confirm(): void
    {
        $sessionId = $this->sessionAtArtifacts();

        $this->deepseek->pushJson(['approval_flows' => [], 'print_templates' => []]);
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/artifacts")->assertOk();
        $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/artifacts/confirm")->assertOk();

        // 把一张表单的字段清空
        $session = AiGenSession::find($sessionId);
        $repository = $this->app->make(BlueprintRepository::class);
        $blueprint = $repository->latest($session);
        $forms = $blueprint->forms();
        $forms['frm_customer']['fieldSchema'] = [];
        $repository->save($session, $session->stage, $blueprint->with('forms', $forms), 'human', 42);

        $report = $this->withHeaders($this->headers())->postJson("/api/v1/ai/sessions/{$sessionId}/precheck");

        $report->assertOk()
            ->assertJsonPath('data.precheck.passed', false)
            ->assertJsonPath('data.session.status', 'failed')
            ->assertJsonPath('data.precheck.issues.0.level', 'error')
            ->assertJsonPath('data.precheck.issues.0.category', 'field')
            ->assertJsonPath('data.precheck.issues.0.code', 'field.form_empty')
            // 可点击定位
            ->assertJsonPath('data.precheck.issues.0.locator.stage', 'fields')
            ->assertJsonPath('data.precheck.issues.0.locator.column_key', 'frm_customer');

        $this->assertNotNull($report->json('data.precheck.issues.0.suggestion'));

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$sessionId}/precheck/confirm")
            ->assertStatus(422)
            ->assertJsonPath('code', 'STAGE_CONFLICT');
    }

    public function test_session_creation_is_blocked_when_the_api_key_is_missing(): void
    {
        $this->app->instance(DeepSeekClient::class, new DeepSeekClient(
            ['api_key' => ''] + config('deepseek')
        ));

        $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => 'A sales system for customers'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'DEEPSEEK_NOT_CONFIGURED');
    }
}
