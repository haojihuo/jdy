<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 专家承接时的多轮澄清。
 *
 * 客户只会说「我是一家化工厂」，剩下的全靠问。这里守的是三件事：问题库里的题
 * 真的被喂给了模型、第二轮不会把第一轮的答案清空（清空等于让人白答一遍）、
 * 以及「全部采用推荐」按完之后问卷真的答满了。
 */
class ExpertClarifyTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function clarify(): ClarifyService
    {
        return $this->app->make(ClarifyService::class);
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** 一个带模块蓝本与问题库的内置专家 */
    private function sessionWithExpert(): AiGenSession
    {
        $expert = AiExpert::query()->create([
            'company_id' => null,
            'code' => 'safety_production',
            'name' => '安全生产专家',
            'persona' => '你是一位从业十五年的注册安全工程师。',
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
                        'purpose' => '识别风险点、评价等级、落实管控措施',
                        'regulation_refs' => ['GB/T 33000-2016 5.5'],
                        'forms' => [['key' => 'frm_risk_point', 'name' => '风险点台账', 'fields' => []]],
                    ],
                    [
                        'key' => 'hazchem_management',
                        'name' => '危险化学品管理',
                        'priority' => 'optional',
                        'forms' => [['key' => 'frm_hazchem', 'name' => '危化品台账', 'fields' => []]],
                    ],
                ],
                'questions' => [
                    [
                        'key' => 'industry',
                        'title' => '贵公司属于哪类行业？',
                        'type' => 'single',
                        'options' => ['化工', '机械加工'],
                        'recommended' => '化工',
                        'why' => '涉化企业覆盖面最全',
                        'affects' => ['hazchem_management'],
                    ],
                    [
                        'key' => 'permit_types',
                        'title' => '涉及哪些特殊作业？',
                        'type' => 'multiple',
                        'options' => ['动火作业', '受限空间作业'],
                        'recommended' => '动火作业',
                        'why' => '几乎所有工厂都有动火',
                        'affects' => ['special_work'],
                    ],
                ],
                'glossary' => [['term' => '双重预防机制', 'explain' => '风险分级管控加隐患排查治理']],
            ],
        ]);

        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '我是一家化工厂，要一套安全生产管理系统', SessionMode::Studio);

        $session->forceFill(['expert_id' => $expert->id, 'expert_pack_version' => 1])->save();

        return $session->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function payload(array $modules, array $questions): array
    {
        return [
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'summary' => '一套安全生产管理系统',
            'modules' => $modules,
            'questions' => $questions,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function threeModules(): array
    {
        return [
            ['key' => 'risk_control', 'name' => '风险分级管控', 'recommended' => true],
            ['key' => 'hazard_investigation', 'name' => '隐患排查治理', 'recommended' => true],
            ['key' => 'hazchem_management', 'name' => '危险化学品管理', 'recommended' => false],
        ];
    }

    private function question(string $key, string $title, string $why = '', bool $multiple = false): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'type' => $multiple ? 'multiple' : 'single',
            'required' => true,
            'why' => $why,
            'options' => [
                ['key' => 'a', 'label' => '甲', 'recommended' => true],
                ['key' => 'b', 'label' => '乙'],
            ],
        ];
    }

    public function test_the_prompt_carries_the_persona_module_blueprint_and_question_bank(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？', '涉化企业覆盖面最全'),
        ]));

        $this->clarify()->generate($session);

        $system = $this->deepseek->calls[0]['messages'][0]['content'];

        $this->assertStringContainsString('注册安全工程师', $system);
        // 模块蓝本要带上优先级、表单数与法规依据，模型才知道该怎么取舍
        $this->assertStringContainsString('风险分级管控', $system);
        $this->assertStringContainsString('GB/T 33000-2016 5.5', $system);
        $this->assertStringContainsString('optional', $system);
        // 问题库连推荐答案和理由一起给，模型才好照着出题
        $this->assertStringContainsString('贵公司属于哪类行业？', $system);
        $this->assertStringContainsString('涉化企业覆盖面最全', $system);
        $this->assertStringContainsString('双重预防机制', $system);
    }

    public function test_a_session_without_an_expert_still_uses_the_generic_prompt(): void
    {
        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '做一套采购管理系统', SessionMode::Studio);

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('q1', '问题一'),
        ]));

        $this->clarify()->generate($session);

        $system = $this->deepseek->calls[0]['messages'][0]['content'];

        // 通用版才有的措辞：让模型自己想模块。要的是「一套系统」，按完整体系列 8~14 个（product/45 S6）
        $this->assertStringContainsString('数量 8~14 个', $system);
        $this->assertSame(0, (int) $session->refresh()->clarify_round);
    }

    public function test_the_recommended_reason_survives_to_the_api(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？', '涉化企业适用的专项管理最多'),
        ]));

        $this->clarify()->generate($session);

        $question = $this->blueprintOf($session)->questions()[0];

        $this->assertSame('涉化企业适用的专项管理最多', $question['why']);
        $this->assertTrue($question['options'][0]['recommended']);
    }

    public function test_the_second_round_keeps_the_answers_from_the_first(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
        ]));
        $this->clarify()->generate($session);

        $this->clarify()->submitAnswers($session, ['risk_control'], ['industry' => ['a']], false, 42);
        $this->assertSame(['industry' => ['a']], $this->blueprintOf($session)->answers());

        // 第二轮的问卷里仍然有 industry，那道题的答案就该原样留着
        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
            $this->question('permit_types', '涉及哪些特殊作业？', '', true),
        ]));
        $this->clarify()->generate($session);

        $this->assertSame(['industry' => ['a']], $this->blueprintOf($session)->answers());
        $this->assertSame(2, (int) $session->refresh()->clarify_round);
    }

    public function test_the_second_round_prompt_lists_what_was_already_answered(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
        ]));
        $this->clarify()->generate($session);
        $this->clarify()->submitAnswers($session, ['risk_control'], ['industry' => ['a']], false, 42);

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('permit_types', '涉及哪些特殊作业？'),
        ]));
        $this->clarify()->generate($session);

        $user = $this->deepseek->calls[1]['messages'][1]['content'];

        $this->assertStringContainsString('客户已经回答过的问题', $user);
        $this->assertStringContainsString('贵公司属于哪类行业？：甲', $user);
        $this->assertStringContainsString('这是第 2 轮', $user);
    }

    public function test_a_question_dropped_in_the_new_round_loses_its_answer(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
        ]));
        $this->clarify()->generate($session);
        $this->clarify()->submitAnswers($session, ['risk_control'], ['industry' => ['a']], false, 42);

        // 新问卷里没有 industry 了，留着它的答案只会让下游读到一道不存在的题
        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('permit_types', '涉及哪些特殊作业？'),
        ]));
        $this->clarify()->generate($session);

        $this->assertSame([], $this->blueprintOf($session)->answers());
    }

    public function test_a_fourth_round_is_refused(): void
    {
        $session = $this->sessionWithExpert();

        for ($i = 0; $i < ClarifyService::MAX_CLARIFY_ROUNDS; $i++) {
            $this->deepseek->pushJson($this->payload($this->threeModules(), [
                $this->question('q'.$i, '问题'.$i),
            ]));
            $this->clarify()->generate($session);
        }

        $this->expectExceptionMessageMatches('/追问了 3 轮/');
        $this->clarify()->generate($session);
    }

    public function test_adopting_the_recommendations_fills_in_every_question(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
            $this->question('permit_types', '涉及哪些特殊作业？', '', true),
        ]));
        $this->clarify()->generate($session);

        $this->clarify()->adoptRecommended($session, false, 42);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame(['industry' => ['a'], 'permit_types' => ['a']], $blueprint->answers());
        // 采用推荐不该顺手改掉模块勾选：推荐勾的还是推荐勾的（化工厂默认勾上危险化学品管理，product/45 S6）
        $this->assertSame(
            ['risk_control', 'hazard_investigation', 'hazchem_management'],
            $blueprint->selectedModuleKeys(),
        );
        // 默认不确认，用户还要回头改那几道他真有主意的题
        $this->assertSame(Stage::Clarify, $session->refresh()->stage);
    }

    public function test_adopting_falls_back_to_the_first_option_when_nothing_is_recommended(): void
    {
        $session = $this->sessionWithExpert();

        $question = $this->question('industry', '贵公司属于哪类行业？');
        $question['options'][0]['recommended'] = false;

        $this->deepseek->pushJson($this->payload($this->threeModules(), [$question]));
        $this->clarify()->generate($session);

        $this->clarify()->adoptRecommended($session, false, 42);

        // 一个都没标推荐时，按完按钮还留着必填红字是最糟的结果
        $this->assertSame(['industry' => ['a']], $this->blueprintOf($session)->answers());
    }

    public function test_adopting_can_confirm_and_advance_in_one_go(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
        ]));
        $this->clarify()->generate($session);

        $this->clarify()->adoptRecommended($session, true, 42);

        $this->assertSame(Stage::Outline, $session->refresh()->stage);
    }

    public function test_the_adopt_endpoint_reports_the_round_state(): void
    {
        $session = $this->sessionWithExpert();

        $this->deepseek->pushJson($this->payload($this->threeModules(), [
            $this->question('industry', '贵公司属于哪类行业？'),
        ]));
        $this->clarify()->generate($session);

        $this->withHeaders(['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->postJson("/api/v1/ai/sessions/{$session->id}/clarify/adopt-recommended", [])
            ->assertOk()
            ->assertJsonPath('data.session.clarify.round', 1)
            ->assertJsonPath('data.session.clarify.max_rounds', ClarifyService::MAX_CLARIFY_ROUNDS)
            ->assertJsonPath('data.session.clarify.can_ask_again', true)
            ->assertJsonPath('data.clarify.answers.industry', ['a']);
    }

    /** 有专家时模块清单本来就该二十几个，不能按通用版的 16 去提示 */
    public function test_a_large_module_list_is_not_flagged_when_an_expert_is_driving(): void
    {
        $session = $this->sessionWithExpert();

        $modules = [];
        for ($i = 0; $i < 24; $i++) {
            $modules[] = ['key' => 'm'.$i, 'name' => '模块'.$i, 'recommended' => true];
        }

        $this->deepseek->pushJson($this->payload($modules, [$this->question('industry', '行业？')]));

        $this->clarify()->generate($session);

        $this->assertCount(24, $this->blueprintOf($session)->modules());
        // 只生成了一次：没有因为「模块太多」触发回灌重来
        $this->assertCount(1, $this->deepseek->calls);
    }
}
