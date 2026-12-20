<?php

namespace Tests\Feature;

use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiPattern;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\WalksTheGenerator;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

class ArtifactsStageTest extends TestCase
{
    use RefreshDatabase, WalksTheGenerator;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function artifacts(): ArtifactsService
    {
        return $this->app->make(ArtifactsService::class);
    }

    public function test_generation_requires_confirmed_relations(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM with customers');

        $this->expectException(StageConflictException::class);

        $this->artifacts()->generate($session);
    }

    public function test_one_call_covers_every_form_and_expands_both_artifact_kinds(): void
    {
        $session = $this->walkToArtifacts();
        $callsBefore = count($this->deepseek->calls);

        $this->deepseek->pushJson($this->artifactsPayload());

        $this->artifacts()->generate($session);
        $session->refresh();

        // 选型题一次问完，不按表单拆批
        $this->assertCount($callsBefore + 1, $this->deepseek->calls);
        $this->assertSame(Stage::Artifacts, $session->stage);

        $blueprint = $this->blueprintOf($session);

        $this->assertCount(1, $blueprint->approvalFlows());
        $this->assertCount(2, $blueprint->printTemplates());
    }

    public function test_the_prompt_lists_flow_forms_separately_and_marks_subform_columns(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());

        $this->artifacts()->generate($session);

        $last = count($this->deepseek->calls) - 1;
        $prompt = $this->deepseek->calls[$last]['messages'][1]['content'];

        $this->assertStringContainsString('frm_contract', $prompt);
        $this->assertStringContainsString('（流程表单）', $prompt);
        // 子表列要标明归属，否则模型会把明细列当主表字段放进表头
        $this->assertStringContainsString('属于子表 items', $prompt);

        // 骨架清单必须在系统提示词里
        $system = $this->deepseek->calls[$last]['messages'][0]['content'];
        $this->assertStringContainsString('amount_threshold', $system);
        $this->assertStringContainsString('standard_document', $system);
    }

    public function test_the_expanded_flow_keeps_the_column_key_for_import_to_resolve(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());
        $this->artifacts()->generate($session);

        $flow = $this->blueprintOf($session)->approvalFlows()[0];

        // system_id / column_id 是导入建出栏目后才有的自增 id
        $this->assertSame('frm_contract', $flow['__columnKey']);
        $this->assertSame('amount_threshold', $flow['pattern_code']);
        $this->assertArrayNotHasKey('column_id', $flow);
        $this->assertArrayNotHasKey('system_id', $flow);

        $this->assertSame(['approval', 'condition'], array_column($flow['flow']['nodes'], 'type'));
    }

    public function test_the_threshold_condition_points_at_the_real_amount_field_id(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());
        $this->artifacts()->generate($session);

        $blueprint = $this->blueprintOf($session);
        $amountId = array_column($blueprint->fields('frm_contract'), null, 'code')['amount']['id'];

        $rule = $blueprint->approvalFlows()[0]['flow']['nodes'][1]['branches'][0]['condition']['rules'][0];

        $this->assertSame($amountId, $rule['fieldId']);
        $this->assertSame('200000', $rule['value']);
    }

    public function test_the_print_template_binds_real_field_codes_and_the_subform_id(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());
        $this->artifacts()->generate($session);

        $blueprint = $this->blueprintOf($session);
        $byCode = array_column($blueprint->fields('frm_contract'), null, 'code');

        $template = null;

        foreach ($blueprint->printTemplates() as $candidate) {
            if ($candidate['__columnKey'] === 'frm_contract') {
                $template = $candidate;
            }
        }

        $this->assertNotNull($template);
        $this->assertTrue($template['is_default']);
        $this->assertSame('销售合同打印模板', $template['name']);

        $region = $template['data']['subformRegions'][0];

        $this->assertSame($byCode['items']['id'], $region['tables'][0]['subformFieldId']);
        $this->assertSame('items', $region['tables'][0]['subformFieldCode']);
        $this->assertSame(
            ['product', 'qty', 'price'],
            array_column(array_column($region['cells'][1], 'binding'), 'fieldCode'),
        );
    }

    public function test_an_approval_flow_on_a_plain_form_is_dropped_with_a_warning(): void
    {
        $session = $this->walkToArtifacts();

        $this->deepseek->pushJson($this->artifactsPayload([
            'approval_flows' => [[
                // 普通表单没有提交审批的入口
                'columnKey' => 'frm_customer',
                'patternCode' => 'single_approver',
                'params' => [],
            ]],
        ]));

        $this->artifacts()->generate($session);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame([], $blueprint->approvalFlows());

        $codes = array_column($blueprint->get('artifact_notes'), 'code');
        $this->assertContains('approval.not_flow_form', $codes);
        // 流程表单没被覆盖也要提醒
        $this->assertContains('approval.flow_form_uncovered', $codes);
    }

    public function test_an_unknown_pattern_code_triggers_a_repair_round(): void
    {
        $session = $this->walkToArtifacts();

        $this->deepseek
            ->pushJson($this->artifactsPayload([
                'approval_flows' => [[
                    'columnKey' => 'frm_contract',
                    'patternCode' => 'five_level_with_cc',
                    'params' => [],
                ]],
            ]))
            ->pushJson($this->artifactsPayload());

        $this->artifacts()->generate($session);

        // 编造骨架编码是可以回灌纠正的，不该直接失败
        $this->assertStringContainsString('five_level_with_cc', (string) $this->deepseek->lastRepairInstruction());
        $this->assertCount(1, $this->blueprintOf($session)->approvalFlows());
    }

    public function test_a_duplicate_flow_on_one_form_keeps_only_the_first(): void
    {
        $session = $this->walkToArtifacts();

        $this->deepseek->pushJson($this->artifactsPayload([
            'approval_flows' => [
                ['columnKey' => 'frm_contract', 'patternCode' => 'single_approver', 'params' => []],
                ['columnKey' => 'frm_contract', 'patternCode' => 'two_level', 'params' => []],
            ],
        ]));

        $this->artifacts()->generate($session);

        $flows = $this->blueprintOf($session)->approvalFlows();

        $this->assertCount(1, $flows);
        $this->assertSame('single_approver', $flows[0]['pattern_code']);
        $this->assertContains('approval.duplicate', array_column($this->blueprintOf($session)->get('artifact_notes'), 'code'));
    }

    public function test_a_second_template_on_the_same_form_is_not_the_default(): void
    {
        $session = $this->walkToArtifacts();

        $this->deepseek->pushJson($this->artifactsPayload([
            'approval_flows' => [],
            'print_templates' => [
                ['columnKey' => 'frm_contract', 'patternCode' => 'standard_document', 'name' => '正本', 'params' => []],
                ['columnKey' => 'frm_contract', 'patternCode' => 'standard_document', 'name' => '副本', 'params' => []],
            ],
        ]));

        $this->artifacts()->generate($session);

        $templates = $this->blueprintOf($session)->printTemplates();

        $this->assertTrue($templates[0]['is_default']);
        $this->assertFalse($templates[1]['is_default']);
    }

    public function test_both_lists_may_legitimately_be_empty(): void
    {
        $session = $this->walkToArtifacts();

        // 有些系统确实不需要审批和打印，不能硬拦
        $this->deepseek->pushJson(['approval_flows' => [], 'print_templates' => []]);

        $this->artifacts()->generate($session);
        $this->artifacts()->confirm($session->refresh(), 42);

        $this->assertSame(Stage::Precheck, $session->refresh()->stage);
    }

    public function test_human_edits_go_through_the_same_builder(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());
        $this->artifacts()->generate($session);

        $callsBefore = count($this->deepseek->calls);

        // 用户把分级审批换成一级审批
        $this->artifacts()->update($session->refresh(), [[
            'columnKey' => 'frm_contract',
            'patternCode' => 'single_approver',
            'params' => [],
        ]], [], false, 42);

        // 人工路径不该再调模型
        $this->assertCount($callsBefore, $this->deepseek->calls);

        $flows = $this->blueprintOf($session)->approvalFlows();

        $this->assertSame('single_approver', $flows[0]['pattern_code']);
        $this->assertCount(1, $flows[0]['flow']['nodes']);
        $this->assertSame([], $this->blueprintOf($session)->printTemplates());
    }

    public function test_a_human_submitted_bad_pattern_is_rejected_rather_than_silently_dropped(): void
    {
        $session = $this->walkToArtifacts();
        $this->deepseek->pushJson($this->artifactsPayload());
        $this->artifacts()->generate($session);

        try {
            $this->artifacts()->update($session->refresh(), [[
                'columnKey' => 'frm_contract',
                'patternCode' => 'nope',
                'params' => [],
            ]], [], false, 42);

            $this->fail('an unknown pattern must be rejected');
        } catch (BlueprintValidationException $e) {
            $this->assertContains('approval.unknown_pattern', array_map(
                static fn ($i): string => $i->code,
                $e->validation->errors(),
            ));
        }
    }

    public function test_a_db_pattern_overrides_the_builtin_of_the_same_code(): void
    {
        AiPattern::create([
            'kind' => AiPattern::KIND_APPROVAL_FLOW,
            'code' => 'single_approver',
            'name' => '一级审批（本地改造）',
            'category' => 'approval',
            'description' => '改成两级，验证库里的骨架优先于内置',
            'skeleton_json' => [
                'settings' => ['revokeRule' => 'none'],
                'steps' => [
                    ['type' => 'approval', 'name' => '一审', 'approver' => 'dept_leader:1'],
                    ['type' => 'approval', 'name' => '二审', 'approver' => 'dept_leader:2'],
                ],
            ],
            'keywords' => ['审批'],
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $session = $this->walkToArtifacts();

        $this->deepseek->pushJson($this->artifactsPayload([
            'approval_flows' => [['columnKey' => 'frm_contract', 'patternCode' => 'single_approver', 'params' => []]],
            'print_templates' => [],
        ]));

        $this->artifacts()->generate($session);

        $flow = $this->blueprintOf($session)->approvalFlows()[0]['flow'];

        $this->assertCount(2, $flow['nodes']);
        $this->assertSame('none', $flow['settings']['revokeRule']);
    }
}
