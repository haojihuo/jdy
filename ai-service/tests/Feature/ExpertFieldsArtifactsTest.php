<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\FieldsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 字段基线与产物分批。
 *
 * 用户说「生成的表单太简单了」，字段这一步是最后一道。基线把法规要求留痕的那些
 * 枯燥字段钉住 —— 它们恰恰是模型自由发挥时最先省掉的。产物分批则是为了不让
 * 二十多张作业票的审批流被 max_tokens 悄悄截掉最后几张。
 */
class ExpertFieldsArtifactsTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    private function expert(array $packModules): AiExpert
    {
        $expert = AiExpert::query()->create([
            'company_id' => null,
            'code' => 'safety_production',
            'name' => '安全生产专家',
        ]);

        $expert->packs()->create([
            'version' => 1,
            'is_current' => true,
            'pack_json' => ['modules' => $packModules],
        ]);

        return $expert;
    }

    /**
     * 停在指定阶段、栏目与字段都已就绪的会话。
     *
     * @param  array<int, array>  $columns
     * @param  array<string, mixed>  $forms
     */
    private function sessionAt(Stage $stage, array $columns, array $forms, ?AiExpert $expert = null): AiGenSession
    {
        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '我是一家化工厂，要一套安全生产管理系统', SessionMode::Studio);

        if ($expert !== null) {
            $session->forceFill(['expert_id' => $expert->id, 'expert_pack_version' => 1])->save();
        }

        $repo = $this->app->make(BlueprintRepository::class);
        $blueprint = $repo->latest($session)->withMerge([
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'modules' => [['key' => 'special_work', 'name' => '特殊作业管理', 'selected' => true]],
            'columns' => $columns,
            'forms' => $forms,
        ]);

        // 上游阶段全部标成已确认，否则 assertStageReady 会拦下来
        foreach (Stage::ordered() as $candidate) {
            if (! $candidate->isBefore($stage)) {
                break;
            }

            $record = $repo->save($session, $candidate, $blueprint, 'human', 42);
            $repo->confirm($record);
        }

        $session->forceFill(['stage' => $stage->value])->save();

        return $session->refresh();
    }

    private function column(string $key, string $name, string $nodeType = 'form'): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'node_type' => $nodeType,
            'parent_key' => null,
            'module' => 'special_work',
            'purpose' => '',
            'needs_print' => false,
            'depth' => 0,
        ];
    }

    // ---------- 字段基线 ----------

    public function test_the_baseline_fields_are_injected_into_the_form_prompt(): void
    {
        $expert = $this->expert([[
            'key' => 'special_work',
            'name' => '特殊作业管理',
            'priority' => 'core',
            'forms' => [[
                'key' => 'frm_hot_work',
                'name' => '动火作业票',
                'node_type' => 'flow_form',
                'fields' => [
                    ['code' => 'permit_no', 'label' => '作业证编号', 'type' => 'serial_number', 'required' => true],
                    ['code' => 'fire_level', 'label' => '动火等级', 'type' => 'select', 'required' => true, 'options' => ['特级', '一级', '二级']],
                ],
            ]],
        ]]);

        $session = $this->sessionAt(
            Stage::Fields,
            [$this->column('frm_hot_work', '动火作业票', 'flow_form')],
            [],
            $expert,
        );

        $this->deepseek->pushJson(['title' => '动火作业票', 'fields' => [
            ['key' => 'permit_no', 'label' => '作业证编号', 'type' => 'serial_number'],
            ['key' => 'fire_level', 'label' => '动火等级', 'type' => 'select', 'options' => ['特级', '一级']],
            ['key' => 'applicant', 'label' => '申请人', 'type' => 'member_picker'],
            ['key' => 'apply_at', 'label' => '申请时间', 'type' => 'date_time'],
            ['key' => 'site', 'label' => '作业地点', 'type' => 'input_text'],
        ]]);

        $this->app->make(FieldsService::class)->generate($session);

        $prompt = $this->deepseek->calls[0]['messages'][1]['content'];

        $this->assertStringContainsString('行业蓝本给出的字段基线', $prompt);
        $this->assertStringContainsString('作业证编号（code=permit_no，type=serial_number，必填）', $prompt);
        $this->assertStringContainsString('选项：特级/一级/二级', $prompt);
        // 基线是下限：说清可以补，不能删
        $this->assertStringContainsString('一个都不能少', $prompt);
    }

    /** 栏目 key 是生成时新造的，对不上就退回按表单名匹配 */
    public function test_the_baseline_falls_back_to_matching_by_form_name(): void
    {
        $expert = $this->expert([[
            'key' => 'special_work',
            'name' => '特殊作业管理',
            'forms' => [[
                'key' => 'frm_hot_work',
                'name' => '动火作业票',
                'fields' => [['code' => 'permit_no', 'label' => '作业证编号', 'type' => 'input_text']],
            ]],
        ]]);

        $session = $this->sessionAt(
            Stage::Fields,
            // key 和蓝本里的不一样，但名字对得上
            [$this->column('frm_special_work_0', '动火作业票', 'flow_form')],
            [],
            $expert,
        );

        $this->deepseek->pushJson(['title' => '动火作业票', 'fields' => [
            ['key' => 'permit_no', 'label' => '作业证编号', 'type' => 'input_text'],
            ['key' => 'applicant', 'label' => '申请人', 'type' => 'member_picker'],
            ['key' => 'apply_at', 'label' => '申请时间', 'type' => 'date_time'],
            ['key' => 'site', 'label' => '作业地点', 'type' => 'input_text'],
        ]]);

        $this->app->make(FieldsService::class)->generate($session);

        $this->assertStringContainsString('作业证编号', $this->deepseek->calls[0]['messages'][1]['content']);
    }

    public function test_a_session_without_an_expert_gets_no_baseline_section(): void
    {
        $session = $this->sessionAt(Stage::Fields, [$this->column('frm_note', '工作记录')], []);

        $this->deepseek->pushJson(['title' => '工作记录', 'fields' => [
            ['key' => 'title', 'label' => '标题', 'type' => 'input_text'],
            ['key' => 'owner', 'label' => '负责人', 'type' => 'member_picker'],
            ['key' => 'happened_at', 'label' => '发生时间', 'type' => 'date_time'],
            ['key' => 'detail', 'label' => '详情', 'type' => 'textarea'],
        ]]);

        $this->app->make(FieldsService::class)->generate($session);

        $this->assertStringNotContainsString('行业蓝本给出的字段基线', $this->deepseek->calls[0]['messages'][1]['content']);
    }

    // ---------- 产物分批 ----------

    /** @return array{columns: array<int, array>, forms: array<string, mixed>} */
    private function manyFlowForms(int $count): array
    {
        $columns = [];
        $forms = [];

        for ($i = 0; $i < $count; $i++) {
            $key = 'frm_permit_'.$i;
            $columns[] = $this->column($key, '作业票'.$i, 'flow_form');
            $forms[$key] = [
                'title' => '作业票'.$i,
                'fieldSchema' => [
                    ['id' => 'f1_'.$i, 'code' => 'owner', 'label' => '作业负责人', 'type' => 'member_picker', 'parentId' => null],
                    ['id' => 'f2_'.$i, 'code' => 'safety_officer', 'label' => '安全管理员', 'type' => 'member_picker', 'parentId' => null],
                    ['id' => 'f3_'.$i, 'code' => 'site', 'label' => '作业地点', 'type' => 'input_text', 'parentId' => null],
                ],
            ];
        }

        return ['columns' => $columns, 'forms' => $forms];
    }

    private function pushArtifactBatch(array $columnKeys): void
    {
        $this->deepseek->pushJson([
            'approval_flows' => array_map(static fn (string $key): array => [
                'columnKey' => $key,
                'patternCode' => 'owner_then_safety',
                'params' => ['memberFieldKey' => 'owner', 'secondMemberFieldKey' => 'safety_officer'],
            ], $columnKeys),
            'print_templates' => [],
        ]);
    }

    public function test_many_forms_are_split_into_batches(): void
    {
        $fixture = $this->manyFlowForms(20);
        $session = $this->sessionAt(Stage::Artifacts, $fixture['columns'], $fixture['forms']);

        $keys = array_column($fixture['columns'], 'key');

        // 20 张表单按每批 8 张切成 3 批
        $this->pushArtifactBatch(array_slice($keys, 0, 8));
        $this->pushArtifactBatch(array_slice($keys, 8, 8));
        $this->pushArtifactBatch(array_slice($keys, 16, 4));

        $this->app->make(ArtifactsService::class)->generate($session);

        $this->assertCount(3, $this->deepseek->calls);

        // 每一批都被明确告知只管自己那几张
        foreach ($this->deepseek->calls as $call) {
            $this->assertStringContainsString('你只负责下面列出的这几张表单', $call['messages'][1]['content']);
        }

        // 三批合起来，二十张流程表单一张不落全配上了审批流
        $this->assertCount(20, $this->blueprintOf($session)->approvalFlows());
    }

    /** 表单不多时还是一次问完，不该平白多出并发开销 */
    public function test_a_small_system_is_still_one_call(): void
    {
        $fixture = $this->manyFlowForms(3);
        $session = $this->sessionAt(Stage::Artifacts, $fixture['columns'], $fixture['forms']);

        $this->pushArtifactBatch(array_column($fixture['columns'], 'key'));

        $this->app->make(ArtifactsService::class)->generate($session);

        $this->assertCount(1, $this->deepseek->calls);
        $this->assertStringNotContainsString('你只负责下面列出的这几张表单', $this->deepseek->calls[0]['messages'][1]['content']);
    }

    /** 某一批越界指到别批的表单，丢掉就好 —— 那张表由它自己的批次负责 */
    public function test_a_batch_that_reaches_outside_itself_is_ignored(): void
    {
        $fixture = $this->manyFlowForms(10);
        $session = $this->sessionAt(Stage::Artifacts, $fixture['columns'], $fixture['forms']);

        $keys = array_column($fixture['columns'], 'key');

        // 第一批越权把全部十张都配了，第二批只配自己的两张
        $this->pushArtifactBatch($keys);
        $this->pushArtifactBatch(array_slice($keys, 8, 2));

        $this->app->make(ArtifactsService::class)->generate($session);

        $flows = $this->blueprintOf($session)->approvalFlows();

        // 越界的被丢掉，最终每张表单仍然只有一份审批流
        $this->assertCount(10, $flows);
        $this->assertSame($keys, array_column($flows, '__columnKey'));
    }

    public function test_the_pack_hints_are_offered_as_the_default_choice(): void
    {
        $expert = $this->expert([[
            'key' => 'special_work',
            'name' => '特殊作业管理',
            'forms' => [[
                'key' => 'frm_permit_0',
                'name' => '作业票0',
                'node_type' => 'flow_form',
                'fields' => [],
                'approval_hint' => 'owner_safety_workshop_plant',
                'print_hint' => 'work_permit',
            ]],
        ]]);

        $fixture = $this->manyFlowForms(2);
        $session = $this->sessionAt(Stage::Artifacts, $fixture['columns'], $fixture['forms'], $expert);

        $this->pushArtifactBatch(array_column($fixture['columns'], 'key'));

        $this->app->make(ArtifactsService::class)->generate($session);

        $prompt = $this->deepseek->calls[0]['messages'][1]['content'];

        $this->assertStringContainsString('行业蓝本对这些表单的建议选型', $prompt);
        $this->assertStringContainsString('审批：owner_safety_workshop_plant', $prompt);
        $this->assertStringContainsString('打印：work_permit', $prompt);
        // 建议不是硬性规定，客户口径优先
        $this->assertStringContainsString('除非客户的口径明确不同', $prompt);
    }

    public function test_a_made_up_pattern_code_is_repaired_within_its_batch(): void
    {
        $fixture = $this->manyFlowForms(10);
        $session = $this->sessionAt(Stage::Artifacts, $fixture['columns'], $fixture['forms']);

        $keys = array_column($fixture['columns'], 'key');

        // 第一批编了个不存在的骨架，应当在自己这一批里被回灌修正
        $this->deepseek->pushJson([
            'approval_flows' => [['columnKey' => $keys[0], 'patternCode' => 'made_up_pattern', 'params' => []]],
            'print_templates' => [],
        ]);
        $this->pushArtifactBatch(array_slice($keys, 8, 2));
        $this->pushArtifactBatch(array_slice($keys, 0, 8));

        $this->app->make(ArtifactsService::class)->generate($session);

        // 两批 + 一次修正 = 三次调用
        $this->assertCount(3, $this->deepseek->calls);
        $this->assertCount(10, $this->blueprintOf($session)->approvalFlows());
    }
}
