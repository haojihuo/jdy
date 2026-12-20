<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\OutlineService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 有专家时的分模块栏目生成。
 *
 * 用户抱怨「明明觉得系统应该很大，生成出来就十几张表」，根子在这一步：一次让
 * 模型铺完整棵树，它会把每个模块收敛成一张表。这里守的就是「一个模块一次调用」
 * 这件事本身，以及并发失败几个模块之后剩下的树还能用。
 */
class ExpertOutlineTest extends TestCase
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

    /**
     * 一个已经走完澄清、停在目录阶段、勾了三个模块的专家会话。
     */
    private function readySession(): AiGenSession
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
                        'forms' => [
                            ['key' => 'frm_risk_point', 'name' => '风险点台账', 'node_type' => 'form', 'purpose' => '登记风险点', 'fields' => []],
                            ['key' => 'frm_risk_review', 'name' => '风险复核记录', 'node_type' => 'form', 'fields' => []],
                        ],
                    ],
                    [
                        'key' => 'special_work',
                        'name' => '特殊作业管理',
                        'priority' => 'core',
                        'forms' => [
                            ['key' => 'frm_hot_work', 'name' => '动火作业票', 'node_type' => 'flow_form', 'fields' => []],
                        ],
                    ],
                ],
            ],
        ]);

        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '我是一家化工厂，要一套安全生产管理系统', SessionMode::Studio);

        $session->forceFill(['expert_id' => $expert->id, 'expert_pack_version' => 1])->save();

        $repo = $this->app->make(BlueprintRepository::class);
        $blueprint = $repo->latest($session)->withMerge([
            'domain' => 'other',
            'app' => ['name' => '安全生产管理'],
            'modules' => [
                ['key' => 'risk_control', 'name' => '风险分级管控', 'selected' => true],
                ['key' => 'special_work', 'name' => '特殊作业管理', 'selected' => true],
                // 蓝本里没有的模块照样要铺，客户的行业特例本来就不在蓝本里
                ['key' => 'custom_drill', 'name' => '演练管理', 'selected' => true],
            ],
            'questions' => [],
            'answers' => [],
        ]);

        $record = $repo->save($session, Stage::Clarify, $blueprint, 'human', 42);
        $repo->confirm($record);
        $session->forceFill(['stage' => Stage::Outline->value])->save();

        return $session->refresh();
    }

    /** @param array<int, array{0: string, 1: string}> $forms name => node_type */
    private function moduleColumns(string $moduleKey, string $groupName, array $forms): array
    {
        $columns = [[
            'key' => 'grp_'.$moduleKey,
            'name' => $groupName,
            'node_type' => 'group',
            'parent_key' => null,
        ]];

        foreach ($forms as $index => [$name, $nodeType]) {
            $columns[] = [
                'key' => 'frm_'.$moduleKey.'_'.$index,
                'name' => $name,
                'node_type' => $nodeType,
                'parent_key' => 'grp_'.$moduleKey,
                'module' => $moduleKey,
            ];
        }

        return ['columns' => $columns];
    }

    private function pushThreeModules(): void
    {
        $this->deepseek->pushJson($this->moduleColumns('risk_control', '风险分级管控', [
            ['风险点台账', 'form'],
            ['风险复核记录', 'form'],
            ['管控措施清单', 'form'],
        ]));
        $this->deepseek->pushJson($this->moduleColumns('special_work', '特殊作业管理', [
            ['动火作业票', 'flow_form'],
            ['受限空间作业票', 'flow_form'],
            ['气体检测记录', 'form'],
        ]));
        $this->deepseek->pushJson($this->moduleColumns('custom_drill', '演练管理', [
            ['演练计划', 'form'],
            ['演练记录', 'form'],
        ]));
    }

    public function test_each_module_gets_its_own_call(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        // 三个模块三次调用，而不是一次把整棵树要回来
        $this->assertCount(3, $this->deepseek->calls);

        $prompts = array_map(
            static fn (array $call): string => $call['messages'][1]['content'],
            $this->deepseek->calls,
        );

        $this->assertStringContainsString('本轮要铺的模块：风险分级管控', $prompts[0]);
        $this->assertStringContainsString('本轮要铺的模块：特殊作业管理', $prompts[1]);
        $this->assertStringContainsString('本轮要铺的模块：演练管理', $prompts[2]);
    }

    public function test_the_module_prompt_carries_the_baseline_and_the_persona(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        $system = $this->deepseek->calls[0]['messages'][0]['content'];
        $user = $this->deepseek->calls[0]['messages'][1]['content'];

        $this->assertStringContainsString('注册安全工程师', $system);
        // 蓝本是下限：表单清单要原样给出去，并说清一张都不能少
        $this->assertStringContainsString('风险点台账', $user);
        $this->assertStringContainsString('风险复核记录', $user);
        $this->assertStringContainsString('一张都不能少', $user);
        // 兄弟模块要报出来，防止它顺手把别人的表也建了
        $this->assertStringContainsString('特殊作业管理（special_work）', $user);
    }

    /**
     * 模块是并发跑的，各自看不见对方的产出。
     *
     * 只给模块名的时候，「仓库档案」会同时出现在组织模块和基础资料模块里 ——
     * 两轮调用都觉得仓库归自己管。把兄弟模块的表单名摊开才拦得住。
     */
    public function test_a_module_sees_which_forms_its_siblings_already_own(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        $special = $this->deepseek->calls[1]['messages'][1]['content'];

        $this->assertStringContainsString('风险分级管控（risk_control）', $special);
        $this->assertStringContainsString('· 风险点台账', $special);
        $this->assertStringContainsString('· 风险复核记录', $special);
    }

    /** 自己出现在「别人已经有的表单」里，模型会躲开不建，整个模块就空了 */
    public function test_a_module_is_not_listed_among_its_own_siblings(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        $this->assertStringNotContainsString('（risk_control）', $this->deepseek->calls[0]['messages'][1]['content']);
        $this->assertStringNotContainsString('（special_work）', $this->deepseek->calls[1]['messages'][1]['content']);
        $this->assertStringNotContainsString('（custom_drill）', $this->deepseek->calls[2]['messages'][1]['content']);
    }

    /** 蓝本里没有的模块照样铺，只是没有基线清单 */
    public function test_a_module_outside_the_pack_is_still_built(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        $drill = $this->deepseek->calls[2]['messages'][1]['content'];

        $this->assertStringContainsString('演练管理', $drill);
        $this->assertStringNotContainsString('行业蓝本给出的表单清单', $drill);
    }

    public function test_the_module_results_are_merged_into_one_tree(): void
    {
        $session = $this->readySession();
        $this->pushThreeModules();

        $this->outline()->generate($session);

        $blueprint = $this->blueprintOf($session);
        $columns = $blueprint->columns();

        // 3 个分组 + 8 张表单
        $this->assertCount(11, $columns);
        $this->assertCount(8, $blueprint->formColumns());

        // 父节点排在子节点前面，导入时才拿得到 parent_id
        $firstFormIndex = null;
        foreach ($columns as $index => $column) {
            if ($column['node_type'] !== 'group') {
                $firstFormIndex = $index;

                break;
            }
        }
        $this->assertNotNull($firstFormIndex);
        $this->assertSame('group', $columns[$firstFormIndex - 1]['node_type']);
    }

    public function test_a_missing_module_field_is_filled_in_rather_than_repaired(): void
    {
        $session = $this->readySession();

        // 模型漏填 module，这一轮本来就只在铺这一个模块，补上比回灌一轮便宜
        $payload = $this->moduleColumns('risk_control', '风险分级管控', [['风险点台账', 'form']]);
        unset($payload['columns'][1]['module']);
        $this->deepseek->pushJson($payload);

        $this->deepseek->pushJson($this->moduleColumns('special_work', '特殊作业管理', [['动火作业票', 'flow_form']]));
        $this->deepseek->pushJson($this->moduleColumns('custom_drill', '演练管理', [['演练记录', 'form']]));

        $this->outline()->generate($session);

        // 三次调用就够，没有触发第四次修正
        $this->assertCount(3, $this->deepseek->calls);

        $forms = $this->blueprintOf($session)->formColumns();
        $modules = array_column($forms, 'module');

        $this->assertContains('risk_control', $modules);
    }

    /** 一个模块挂了，剩下的树照样交付 —— 少两个模块能补，整棵树没了只能重来 */
    public function test_a_failed_module_only_warns(): void
    {
        $session = $this->readySession();

        $this->deepseek->pushJson($this->moduleColumns('risk_control', '风险分级管控', [['风险点台账', 'form']]));
        $this->deepseek->pushError(DeepSeekException::transport('连接超时'));
        $this->deepseek->pushJson($this->moduleColumns('custom_drill', '演练管理', [['演练记录', 'form']]));

        $this->outline()->generate($session);

        $blueprint = $this->blueprintOf($session);

        $this->assertCount(2, $blueprint->formColumns());

        $notes = $blueprint->get('outline_notes', []);
        $codes = array_column($notes, 'code');

        $this->assertContains('outline.module_failed', $codes);
        // 缺了 special_work 的覆盖度错误也要照实报出来，用户才知道要补
        $this->assertContains('outline.module_not_covered', $codes);
    }

    public function test_every_module_failing_marks_the_stage_failed(): void
    {
        $session = $this->readySession();

        for ($i = 0; $i < 3; $i++) {
            $this->deepseek->pushError(DeepSeekException::transport('连接超时'));
        }

        try {
            $this->outline()->generate($session);
            $this->fail('全部模块失败时不该当成生成成功。');
        } catch (GenerationFailedException) {
            // 抛出的异常信息是通用的，用户真正看到的是会话上的 last_error
        }

        $session->refresh();

        $this->assertSame(SessionStatus::Failed, $session->status);
        $this->assertStringContainsString('所有模块的栏目生成都失败了', (string) $session->last_error);
    }

    /** 大树不该被通用版的 60 栏目上限提示淹没 */
    public function test_a_large_tree_is_not_flagged(): void
    {
        // 精简档默认 15 张，这里看的是目录很大时的提示，把限额放开
        config(['ai_generation.outline_phase.lite' => 80, 'ai_generation.outline_phase.standard_min' => 80, 'ai_generation.outline_phase.standard_max' => 80]);
        $session = $this->readySession();

        foreach (['risk_control', 'special_work', 'custom_drill'] as $moduleKey) {
            $forms = [];
            for ($i = 0; $i < 25; $i++) {
                $forms[] = ['表单'.$moduleKey.$i, 'form'];
            }
            $this->deepseek->pushJson($this->moduleColumns($moduleKey, '分组'.$moduleKey, $forms));
        }

        $this->outline()->generate($session);

        $blueprint = $this->blueprintOf($session);

        $this->assertCount(75, $blueprint->formColumns());
        $this->assertNotContains('outline.many_columns', array_column($blueprint->get('outline_notes', []), 'code'));
    }

    /**
     * 没有专家、要的又是小东西（精简档）时还是一次要回整棵树。
     * 要「一套系统」时按模块分次调用，见 OutlinePhaseTest::test_generic_mode_builds_a_system_module_by_module（product/45 S7）
     */
    public function test_a_session_without_an_expert_still_asks_for_the_whole_tree_at_once(): void
    {
        $session = $this->app->make(SessionService::class)
            ->create(7, 42, '做个采购登记的小工具', SessionMode::Studio);

        $repo = $this->app->make(BlueprintRepository::class);
        $blueprint = $repo->latest($session)->withMerge([
            'domain' => 'scm',
            'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商', 'selected' => true]],
        ]);
        $record = $repo->save($session, Stage::Clarify, $blueprint, 'human', 42);
        $repo->confirm($record);
        $session->forceFill(['stage' => Stage::Outline->value])->save();

        $this->deepseek->pushJson($this->moduleColumns('supplier', '供应商管理', [['供应商档案', 'form']]));

        $this->outline()->generate($session->refresh());

        $this->assertCount(1, $this->deepseek->calls);
        $this->assertStringContainsString('总栏目数控制在 10~40 个之间', $this->deepseek->calls[0]['messages'][0]['content']);
    }
}
