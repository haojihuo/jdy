<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\PrecheckService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 完整度：这套东西像不像一套真系统。
 *
 * 和前五类预检规则正交 —— 一套只有三张表的系统可以完美通过全部导入校验。
 * 所以完整度一律只出 warning：客户可能真的不需要危化品管理，把不够完整
 * 做成拦路虎，用户只会学会点「忽略」。
 */
class CompletenessTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @param array<int, array<string, mixed>> $rules */
    private function expert(array $rules): AiExpert
    {
        $expert = AiExpert::query()->create([
            'company_id' => null,
            'code' => 'safety_production',
            'name' => '安全生产专家',
        ]);

        $expert->packs()->create([
            'version' => 1,
            'is_current' => true,
            'pack_json' => [
                'modules' => [
                    [
                        'key' => 'risk_control',
                        'name' => '风险分级管控',
                        'priority' => 'core',
                        'forms' => [[
                            'key' => 'frm_risk_point',
                            'name' => '风险点台账',
                            'fields' => [
                                ['code' => 'risk_code', 'label' => '风险点编号', 'type' => 'input_text'],
                                ['code' => 'risk_level', 'label' => '风险等级', 'type' => 'select'],
                            ],
                            'reports' => ['按等级统计风险点分布'],
                            'alerts' => ['重大风险未落实管控措施超过 7 天'],
                        ]],
                    ],
                    [
                        'key' => 'hazard_control',
                        'name' => '隐患排查治理',
                        'priority' => 'core',
                        'forms' => [['key' => 'frm_hazard', 'name' => '隐患登记单', 'fields' => []]],
                    ],
                    [
                        'key' => 'chemical',
                        'name' => '危化品管理',
                        'priority' => 'optional',
                        'forms' => [['key' => 'frm_chemical', 'name' => '危化品台账', 'fields' => []]],
                    ],
                ],
                'completeness_rules' => $rules,
            ],
        ]);

        return $expert;
    }

    /**
     * 停在预检、蓝图内容可控的会话。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<string, mixed>  $forms
     * @param  array<int, array<string, mixed>>  $modules
     */
    private function studioSession(array $columns, array $forms = [], ?AiExpert $expert = null, array $modules = []): AiGenSession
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
            'modules' => $modules !== [] ? $modules : [
                ['key' => 'risk_control', 'name' => '风险分级管控', 'selected' => true],
                ['key' => 'hazard_control', 'name' => '隐患排查治理', 'selected' => true],
            ],
            'columns' => $columns,
            'forms' => $forms,
        ]);

        foreach (Stage::ordered() as $stage) {
            if (! $stage->isBefore(Stage::Precheck)) {
                break;
            }

            $repo->confirm($repo->save($session, $stage, $blueprint, 'human', 42));
        }

        $session->forceFill([
            'stage' => Stage::Precheck->value,
            'phase' => SessionPhase::Ready->value,
        ])->save();

        return $session->refresh();
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function form(string $key, string $name, string $module, array $fields = []): array
    {
        return [
            'column' => [
                'key' => $key,
                'name' => $name,
                'node_type' => 'form',
                'parent_key' => null,
                'module' => $module,
                'purpose' => '',
                'needs_print' => false,
                'depth' => 0,
            ],
            'form' => [
                'title' => $name,
                'fieldSchema' => array_map(static fn (array $f): array => [
                    'id' => $key.'_'.$f['code'],
                    'code' => $f['code'],
                    'label' => $f['label'],
                    'type' => 'input_text',
                    'parentId' => null,
                ], $fields),
            ],
        ];
    }

    private function precheck(AiGenSession $session): Blueprint
    {
        $this->app->make(PrecheckService::class)->run($session);

        return $this->app->make(BlueprintRepository::class)->latest($session->refresh());
    }

    /** @return array<int, array<string, mixed>> */
    private function issues(Blueprint $blueprint): array
    {
        return $blueprint->get('precheck.issues', []) ?: ($blueprint->get('precheck', [])['issues'] ?? []);
    }

    private function completenessIssue(Blueprint $blueprint): ?array
    {
        foreach ($this->issues($blueprint) as $issue) {
            if (($issue['code'] ?? '') === 'completeness.below_blueprint') {
                return $issue;
            }
        }

        return null;
    }

    public function test_a_complete_system_scores_a_hundred(): void
    {
        $expert = $this->expert([
            ['kind' => 'module_required', 'module' => 'risk_control'],
            ['kind' => 'module_required', 'module' => 'hazard_control'],
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control', [
            ['code' => 'risk_code', 'label' => '风险点编号'],
            ['code' => 'risk_level', 'label' => '风险等级'],
        ]);
        $hazard = $this->form('frm_hazard', '隐患登记单', 'hazard_control');

        $session = $this->studioSession(
            [$risk['column'], $hazard['column']],
            ['frm_risk_point' => $risk['form'], 'frm_hazard' => $hazard['form']],
            $expert,
        );

        $blueprint = $this->precheck($session);

        $this->assertNull($this->completenessIssue($blueprint));
        $this->assertSame(100, $session->refresh()->completeness_json['score']);
    }

    public function test_a_missing_module_lowers_the_score_without_blocking_import(): void
    {
        $expert = $this->expert([
            ['kind' => 'module_required', 'module' => 'risk_control'],
            ['kind' => 'module_required', 'module' => 'hazard_control'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $blueprint = $this->precheck($session);
        $issue = $this->completenessIssue($blueprint);

        $this->assertNotNull($issue);
        $this->assertSame('warning', $issue['level']);
        $this->assertStringContainsString('完整度是 50%', $issue['message']);
        $this->assertStringContainsString('隐患排查治理', $issue['message']);

        // 完整度一条都不该落进 error 桶 —— 它不拦导入
        foreach ($blueprint->get('precheck')['issues'] as $other) {
            if (($other['level'] ?? '') === 'error') {
                $this->assertStringNotContainsString('completeness.', $other['code']);
            }
        }

        $completeness = $session->refresh()->completeness_json;
        $this->assertSame(50, $completeness['score']);
        $this->assertSame('module', $completeness['missing'][0]['kind']);
        $this->assertSame('hazard_control', $completeness['missing'][0]['key']);
    }

    /** 客户明确不勾的可选模块不该算进分母，否则分数永远上不去，然后没人再看这个分数 */
    public function test_an_unselected_optional_module_is_not_counted_as_missing(): void
    {
        $expert = $this->expert([
            ['kind' => 'module_required', 'module' => 'risk_control'],
            ['kind' => 'module_required', 'module' => 'chemical'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->precheck($session);

        $this->assertSame(100, $session->refresh()->completeness_json['score']);
    }

    /** 同一个可选模块，客户勾了却没生成出来，那就是真缺了 */
    public function test_a_selected_optional_module_is_counted(): void
    {
        $expert = $this->expert([['kind' => 'module_required', 'module' => 'chemical']]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession(
            [$risk['column']],
            ['frm_risk_point' => $risk['form']],
            $expert,
            [['key' => 'chemical', 'name' => '危化品管理', 'selected' => true]],
        );

        $this->precheck($session);

        $this->assertSame(0, $session->refresh()->completeness_json['score']);
    }

    public function test_a_missing_field_points_at_the_form_it_belongs_to(): void
    {
        $expert = $this->expert([
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control', [
            ['code' => 'risk_code', 'label' => '风险点编号'],
        ]);
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->precheck($session);

        $missing = $session->refresh()->completeness_json['missing'][0];

        $this->assertSame('field', $missing['kind']);
        $this->assertSame('风险点台账 · 风险等级', $missing['label']);
        $this->assertSame('frm_risk_point', $missing['locator']['form']);
        // H2：统一的定位键
        $this->assertSame('frm_risk_point', $missing['locator']['column_key']);
        $this->assertSame('risk_level', $missing['locator']['field_code']);
        $this->assertSame(Stage::Fields->value, $missing['locator']['stage']);
    }

    /** code 是模型现起的，标签对得上就算有 —— 不然全是假缺项 */
    public function test_a_field_matched_by_label_counts_as_present(): void
    {
        $expert = $this->expert([
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control', [
            ['code' => 'level_of_risk', 'label' => '风险等级'],
        ]);
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->precheck($session);

        $this->assertSame(100, $session->refresh()->completeness_json['score']);
    }

    /** 表单整张都没有时，把账记在表单头上 —— 让人去一张不存在的表里找字段是最没用的提示 */
    public function test_a_field_rule_on_a_missing_form_reports_the_form(): void
    {
        $expert = $this->expert([
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $hazard = $this->form('frm_hazard', '隐患登记单', 'hazard_control');
        $session = $this->studioSession([$hazard['column']], ['frm_hazard' => $hazard['form']], $expert);

        $this->precheck($session);

        $missing = $session->refresh()->completeness_json['missing'][0];

        $this->assertSame('form', $missing['kind']);
        $this->assertSame('风险点台账', $missing['label']);
        $this->assertSame(Stage::Outline->value, $missing['locator']['stage']);
    }

    /**
     * 一张表单上挂着几条字段规则时，整张缺失只该报一项。
     *
     * ERP 的「接口任务配置」挂了两条字段规则，这张表没生成出来的时候，缺项
     * 抽屉里就出现了两条一模一样的条目，缺 4 项被报成缺 5 项。
     */
    public function test_a_missing_form_is_reported_once_however_many_field_rules_it_has(): void
    {
        $expert = $this->expert([
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_code'],
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $hazard = $this->form('frm_hazard', '隐患登记单', 'hazard_control');
        $session = $this->studioSession([$hazard['column']], ['frm_hazard' => $hazard['form']], $expert);

        $this->precheck($session);

        $completeness = $session->refresh()->completeness_json;

        $this->assertCount(1, $completeness['missing'], '同一张表单被报了不止一次');
        $this->assertSame('风险点台账', $completeness['missing'][0]['label']);
        // 分母也只占一项：补齐时补的是同一张表
        $this->assertSame(1, $completeness['total']);
    }

    /** 表单在、只是缺字段时，每个字段仍然各算一项 */
    public function test_several_missing_fields_on_one_present_form_are_counted_separately(): void
    {
        $expert = $this->expert([
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_code'],
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->precheck($session);

        $completeness = $session->refresh()->completeness_json;

        $this->assertCount(2, $completeness['missing']);
        $this->assertSame(2, $completeness['total']);
        $this->assertSame('field', $completeness['missing'][0]['kind']);
    }

    public function test_a_session_without_an_expert_has_no_completeness_score(): void
    {
        $note = $this->form('frm_note', '工作记录', 'other');
        $session = $this->studioSession([$note['column']], ['frm_note' => $note['form']]);

        $blueprint = $this->precheck($session);

        $this->assertNull($this->completenessIssue($blueprint));
        // 没有标尺不等于不合格，但也不该报一个凭空的 100
        $this->assertSame(100, $session->refresh()->completeness_json['score']);
        $this->assertSame(0, $session->refresh()->completeness_json['total']);
    }

    // ---------- 让专家补齐 ----------

    public function test_filling_missing_items_asks_the_model_to_add_exactly_those(): void
    {
        $expert = $this->expert([
            ['kind' => 'module_required', 'module' => 'hazard_control'],
            ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'risk_level'],
        ]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control', [
            ['code' => 'risk_code', 'label' => '风险点编号'],
        ]);
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->deepseek->pushJson([
            'reply' => '已按蓝本补齐。',
            'ops' => [[
                'op' => 'add_field',
                'formKey' => 'frm_risk_point',
                'field' => ['key' => 'risk_level', 'label' => '风险等级', 'type' => 'select', 'options' => ['重大', '较大']],
            ]],
        ]);

        $result = $this->app->make(PipelineService::class)->fillMissing($session);

        $prompt = $this->deepseek->calls[0]['messages'][1]['content'];

        $this->assertStringContainsString('缺整个模块「隐患排查治理」', $prompt);
        $this->assertStringContainsString('风险点台账 · 风险等级', $prompt);
        // 补齐是外科手术，不是重新生成
        $this->assertStringContainsString('只补这些，不要顺手改别的', $prompt);

        $this->assertSame(0, $result['remaining']);
        $this->assertCount(2, $result['filled']);
    }

    public function test_nothing_missing_means_no_model_call(): void
    {
        $expert = $this->expert([['kind' => 'module_required', 'module' => 'risk_control']]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $result = $this->app->make(PipelineService::class)->fillMissing($session);

        $this->assertSame([], $result['filled']);
        $this->assertSame(100, $result['score']);
        $this->assertCount(0, $this->deepseek->calls);
    }

    /** 缺二十项一口气塞给模型，后半段必然草草了事；前端按 remaining 再点一次 */
    public function test_a_long_missing_list_is_filled_in_batches(): void
    {
        $rules = [];

        for ($i = 0; $i < 18; $i++) {
            $rules[] = ['kind' => 'field_required', 'form' => 'frm_risk_point', 'code' => 'ghost_'.$i];
        }

        $expert = $this->expert($rules);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->deepseek->pushJson(['reply' => '补了一批。', 'ops' => []]);

        $result = $this->app->make(PipelineService::class)->fillMissing($session);

        $this->assertCount(12, $result['filled']);
        $this->assertSame(6, $result['remaining']);
    }

    // ---------- 展示 ----------

    public function test_the_studio_payload_carries_the_score_and_report_suggestions(): void
    {
        $expert = $this->expert([['kind' => 'module_required', 'module' => 'hazard_control']]);

        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']], $expert);

        $this->precheck($session);

        $this->getJson('/api/v1/ai/sessions/'.$session->id.'/studio', ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertOk()
            ->assertJsonPath('data.session.completeness.score', 0)
            ->assertJsonPath('data.session.completeness.missing_count', 1)
            ->assertJsonPath('data.report_suggestions.0.form_name', '风险点台账')
            ->assertJsonPath('data.report_suggestions.0.reports.0', '按等级统计风险点分布')
            ->assertJsonPath('data.report_suggestions.0.alerts.0', '重大风险未落实管控措施超过 7 天');
    }

    public function test_a_session_that_never_ran_precheck_reports_no_score(): void
    {
        $risk = $this->form('frm_risk_point', '风险点台账', 'risk_control');
        $session = $this->studioSession([$risk['column']], ['frm_risk_point' => $risk['form']]);

        // 「还没测量」和「测出来是 0」在界面上必须长得不一样
        $this->getJson('/api/v1/ai/sessions/'.$session->id.'/studio', ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertOk()
            ->assertJsonPath('data.session.completeness', null)
            ->assertJsonPath('data.report_suggestions', []);
    }
}
