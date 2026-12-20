<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 行业版式（风险告知卡、告知牌）得真的落到网格里。
 *
 * 曾经的样子：模型按菜单选了 risk_notice_card，展开时却拿通用目录去查，
 * 「骨架不存在」—— 初次生成时告知卡被静默丢掉，对话里补生成时被连拒两轮后
 * 退回 standard_document，重展开又因为少传目录直接抛错，最后用户看到的是一份
 * 0 行 0 列的空模板。这三条路都要钉住。
 */
class ExpertPrintLayoutTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function safetyExpert(): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        return AiExpert::query()->whereNull('company_id')->where('code', 'safety_production')->firstOrFail();
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** 风险告知卡 + 现场告知牌两张表单，字段按 session 12 里实际生成的那套缩过 */
    private function fixture(): array
    {
        $column = static fn (string $key, string $name): array => [
            'key' => $key,
            'name' => $name,
            'node_type' => 'form',
            'parent_key' => null,
            'module' => 'risk_control',
            'purpose' => '',
            'needs_print' => true,
            'depth' => 0,
        ];

        $field = static fn (string $prefix, string $code, string $label, string $type): array => [
            'id' => $prefix.'_'.$code,
            'code' => $code,
            'label' => $label,
            'type' => $type,
            'parentId' => null,
            'required' => $type === 'serial_number',
            'specialSettings' => $type === 'select'
                ? ['options' => [['label' => '重大', 'color' => ''], ['label' => '较大', 'color' => ''], ['label' => '一般', 'color' => '']]]
                : [],
        ];

        return [
            'columns' => [
                $column('frm_risk_notice_card', '风险告知卡'),
                $column('frm_risk_notice_board', '现场安全风险告知牌'),
            ],
            'forms' => [
                'frm_risk_notice_card' => ['title' => '风险告知卡', 'fieldSchema' => [
                    $field('c', 'card_no', '告知卡编号', 'serial_number'),
                    $field('c', 'work_area', '区域、作业现场', 'input_text'),
                    $field('c', 'work_activity', '作业活动', 'input_text'),
                    $field('c', 'risk_level', '风险等级', 'select'),
                    $field('c', 'hazard_factors', '危险危害因素', 'textarea'),
                    $field('c', 'accident_types', '作业风险及诱发事故', 'textarea'),
                    $field('c', 'control_measure', '安全措施', 'textarea'),
                    $field('c', 'emergency_action', '应急处置', 'textarea'),
                    $field('c', 'owner_user', '责任人', 'member_picker'),
                    $field('c', 'report_phone', '应急报告电话', 'input_text'),
                ]],
                'frm_risk_notice_board' => ['title' => '现场安全风险告知牌', 'fieldSchema' => [
                    $field('b', 'notice_code', '告知牌编号', 'serial_number'),
                    $field('b', 'risk_point_name', '风险点名称', 'input_text'),
                    $field('b', 'risk_level', '危险源等级', 'select'),
                    $field('b', 'owner_user', '危险源管理责任人', 'member_picker'),
                    $field('b', 'hazard_factors', '危险危害因素', 'textarea'),
                    $field('b', 'accident_types', '诱发事故', 'textarea'),
                    $field('b', 'control_measure', '安全防范措施、要求', 'textarea'),
                    $field('b', 'emergency_measure', '应急处置措施', 'textarea'),
                    $field('b', 'report_phone', '紧急联系电话', 'input_text'),
                ]],
            ],
        ];
    }

    /** 停在指定阶段、绑定了安全生产专家的会话 */
    private function sessionAt(Stage $stage, ?SessionPhase $phase = null): AiGenSession
    {
        $expert = $this->safetyExpert();
        $fixture = $this->fixture();

        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '小微工厂的安全生产管理系统', SessionMode::Studio);
        $session->forceFill([
            'expert_id' => $expert->id,
            'expert_pack_version' => $expert->currentPack()->version,
        ])->save();

        $repo = $this->app->make(BlueprintRepository::class);
        $blueprint = $repo->latest($session)->withMerge([
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'modules' => [['key' => 'risk_control', 'name' => '双重预防', 'selected' => true]],
            'columns' => $fixture['columns'],
            'forms' => $fixture['forms'],
        ]);

        foreach (Stage::ordered() as $candidate) {
            if (! $candidate->isBefore($stage)) {
                break;
            }

            $repo->confirm($repo->save($session, $candidate, $blueprint, 'human', 42));
        }

        $session->forceFill(['stage' => $stage->value, 'phase' => $phase?->value])->save();

        return $session->refresh();
    }

    /** @return array<string, array> 按表单 key 索引的打印模板 */
    private function templatesByForm(AiGenSession $session): array
    {
        $out = [];

        foreach ($this->blueprintOf($session)->printTemplates() as $template) {
            $out[(string) $template['__columnKey']] = $template;
        }

        return $out;
    }

    private function assertLaidOut(array $template, string $patternCode): void
    {
        $this->assertSame($patternCode, $template['pattern_code']);
        $this->assertNotEmpty($template['data']['cells'] ?? [], '网格是空的');
        $this->assertNotEmpty($template['data']['colWidths'] ?? []);

        $bound = 0;

        foreach ($template['data']['cells'] as $row) {
            foreach ($row as $cell) {
                if (($cell['binding']['type'] ?? null) === 'field') {
                    $bound++;
                }
            }
        }

        $this->assertGreaterThan(0, $bound, '一个字段都没绑上，这张纸打出来是空白的');
    }

    // ---------- 初次生成 ----------

    public function test_initial_generation_keeps_the_industry_layouts(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);

        $this->deepseek->pushJson([
            'approval_flows' => [],
            'print_templates' => [
                ['columnKey' => 'frm_risk_notice_card', 'patternCode' => 'risk_notice_card', 'name' => '岗位安全风险告知卡', 'params' => ['titleText' => '岗位安全风险告知卡']],
                ['columnKey' => 'frm_risk_notice_board', 'patternCode' => 'notice_board', 'name' => '现场安全风险告知牌', 'params' => ['titleText' => '现场安全风险告知牌']],
            ],
        ]);

        $this->app->make(ArtifactsService::class)->generate($session);

        // 没被「骨架不存在」逼着重试
        $this->assertCount(1, $this->deepseek->calls);

        $templates = $this->templatesByForm($session);
        $this->assertCount(2, $templates);
        $this->assertLaidOut($templates['frm_risk_notice_card'], 'risk_notice_card');
        $this->assertLaidOut($templates['frm_risk_notice_board'], 'notice_board');
    }

    // ---------- 对话里补生成 ----------

    public function test_modify_accepts_industry_layouts_and_expands_them_on_the_spot(): void
    {
        // 已发布的系统，用户在工作台里说「给这两张表加打印模板」
        $session = $this->sessionAt(Stage::Done, SessionPhase::Published);

        $this->deepseek->pushJson([
            'reply' => '已为两张表单配置打印模板。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'regenerate_print', 'formKey' => 'frm_risk_notice_card', 'patternCode' => 'risk_notice_card', 'params' => ['titleText' => '岗位安全风险告知卡']],
                ['op' => 'regenerate_print', 'formKey' => 'frm_risk_notice_board', 'patternCode' => 'notice_board', 'params' => ['titleText' => '现场安全风险告知牌']],
            ],
        ]);

        $result = $this->app->make(ModifyService::class)
            ->modify($session, '帮我给风险告知卡、现场安全风险告知牌生成打印模板', [], 42);

        $this->assertFalse($result['needs_clarification']);
        // 一次就过，没有被拒后退回 standard_document 的机会
        $this->assertCount(1, $this->deepseek->calls);

        // 补丁落下去的那一刻网格就在了，不用等流水线再跑一遍
        $templates = $this->templatesByForm($session);
        $this->assertLaidOut($templates['frm_risk_notice_card'], 'risk_notice_card');
        $this->assertLaidOut($templates['frm_risk_notice_board'], 'notice_board');
    }

    // ---------- 已发布系统改完之后流水线要跑完 ----------

    public function test_a_published_session_runs_the_whole_pipeline_after_a_modify(): void
    {
        $session = $this->sessionAt(Stage::Done, SessionPhase::Published);

        $this->deepseek->pushJson([
            'reply' => '已配置。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'regenerate_print', 'formKey' => 'frm_risk_notice_card', 'patternCode' => 'risk_notice_card', 'params' => []],
            ],
        ]);

        $result = $this->app->make(ModifyService::class)->modify($session, '给风险告知卡加打印模板', [], 42);
        $this->assertSame(Stage::Relations->value, $result['resume_stage']);

        // 照前端的做法一格一格推，直到它说跑完
        $pipeline = $this->app->make(PipelineService::class);
        $ran = [];

        for ($i = 0; $i < 6; $i++) {
            $out = $pipeline->advance($session->refresh(), 42);
            $ran[] = $out['stage']->value;

            if ($out['done']) {
                break;
            }
        }

        // 之前只跑了 relations 就宣布结束；现在关联、产物、预检一个都不能少
        $this->assertSame(['relations', 'artifacts', 'precheck'], $ran);

        $session->refresh();
        $this->assertSame(SessionPhase::Published, $session->phaseOrDerived());
        $blueprint = $this->blueprintOf($session);
        $this->assertTrue($blueprint->precheckPassed(), json_encode($blueprint->toArray()['precheck'] ?? null, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($session->stage->isAtOrAfter(Stage::Import));
        $this->assertLaidOut($this->templatesByForm($session)['frm_risk_notice_card'], 'risk_notice_card');
    }

    // ---------- 重展开 ----------

    public function test_reexpand_rebuilds_industry_layouts_without_the_model(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);

        $this->deepseek->pushJson([
            'approval_flows' => [],
            'print_templates' => [
                ['columnKey' => 'frm_risk_notice_card', 'patternCode' => 'risk_notice_card', 'name' => '岗位安全风险告知卡', 'params' => []],
            ],
        ]);
        $this->app->make(ArtifactsService::class)->generate($session);

        // 模拟字段改过之后的确定性重展开：把阶段拨回来，网格清空
        $repo = $this->app->make(BlueprintRepository::class);
        $stripped = $repo->latest($session)->with('print_templates', array_map(
            static fn (array $t): array => array_replace($t, ['data' => []]),
            $repo->latest($session)->printTemplates(),
        ));
        $repo->confirm($repo->save($session->refresh(), Stage::Relations, $stripped, 'human', 42));
        $session->refresh()->forceFill(['stage' => Stage::Artifacts->value, 'status' => 'active'])->save();

        $this->app->make(ArtifactsService::class)->reexpand($session->refresh(), 42);

        // 没多问模型一句
        $this->assertCount(1, $this->deepseek->calls);
        $this->assertLaidOut($this->templatesByForm($session)['frm_risk_notice_card'], 'risk_notice_card');
    }

    // ---------- 版式要照双控汇总表的纸 ----------

    public function test_the_notice_card_and_board_reproduce_the_paper_layouts(): void
    {
        $session = $this->sessionAt(Stage::Done, SessionPhase::Published);

        $this->deepseek->pushJson([
            'reply' => '已配置。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'regenerate_print', 'formKey' => 'frm_risk_notice_card', 'patternCode' => 'risk_notice_card', 'params' => []],
                ['op' => 'regenerate_print', 'formKey' => 'frm_risk_notice_board', 'patternCode' => 'notice_board', 'params' => []],
            ],
        ]);
        $this->app->make(ModifyService::class)->modify($session, '按汇总表的样子生成告知卡和告知牌', [], 42);

        $templates = $this->templatesByForm($session);

        // 10-1 告知卡：横版，三列 49.4 / 50 / 162.5mm，五行，没有标题行，通栏「安全措施：」「应急处置：」
        $card = $templates['frm_risk_notice_card']['data'];
        $this->assertSame('landscape', $card['paper']['orientation']);
        $this->assertSame([187, 189, 614], $card['colWidths']);
        $this->assertCount(5, $card['cells']);
        $this->assertSame('区域、作业现场', $card['cells'][0][0]['value']);
        $this->assertSame('work_area', $card['cells'][1][0]['binding']['fieldCode']);
        $this->assertSame('安全措施：{{安全措施}}', $card['cells'][3][0]['value']);
        $this->assertSame(['rows' => 1, 'cols' => 3], $card['cells'][3][0]['merge']);
        $this->assertSame('应急处置：{{应急处置}}', $card['cells'][4][0]['value']);
        $this->assertNotEmpty($card['cells'][0][0]['style']['border'] ?? null, '照纸描的表格要有框线');

        // 11-1 告知牌：横版，左上三段文字、红字大标题、一排六个安全标志、蓝字措施标题、重要提示与电话
        $board = $templates['frm_risk_notice_board']['data'];
        $this->assertSame('landscape', $board['paper']['orientation']);
        $this->assertCount(8, $board['colWidths']);
        $this->assertSame(990, array_sum($board['colWidths']), '整张牌 261.9mm 宽，正好放进横版 A4 的页边距里');
        $this->assertStringStartsWith("危险源名称：{{风险点名称}}\n设备编号：", $board['cells'][0][0]['value']);
        $this->assertSame('#FF0000', $board['cells'][0][4]['style']['color']);
        $this->assertSame(22, $board['cells'][0][4]['style']['fontSize']);
        $this->assertSame('危险源等级：{{危险源等级}}', $board['cells'][2][0]['value']);
        $this->assertSame('#00B0F0', $board['cells'][4][7]['style']['color']);
        $this->assertSame('control_measure', $board['cells'][5][7]['binding']['fieldCode']);
        $this->assertStringContainsString('火警电话：119', $board['cells'][7][0]['value']);
        $this->assertStringContainsString('{{紧急联系电话}}', $board['cells'][7][0]['value']);

        $images = [];

        foreach ($board['cells'][4] as $cell) {
            if (($cell['binding']['type'] ?? null) === 'static_image') {
                $images[] = $cell['binding']['fileName'];
                $this->assertStringStartsWith('data:image/png;base64,', $cell['binding']['dataUrl']);
                $this->assertSame('contain', $cell['binding']['imageConfig']['objectFit']);
            }
        }

        $this->assertSame([
            'must_wear_suit.png', 'must_wear_helmet.png', 'must_wear_goggles.png',
            'warning_general.png', 'warning_machinery.png', 'warning_fall.png',
        ], $images, '六个安全标志按纸上的顺序排成一行');
    }
}
