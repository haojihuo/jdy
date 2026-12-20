<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\PrecheckService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 数据工厂产物在整条链路上的行为。
 *
 * SafetyExpertPackTest 保证每一条版式单独拿出来都能展开成合法的图；这里管的是
 * 它们怎么进出一套真实的系统：初次生成时自动铺、用户删掉之后不许自己长回来、
 * 工作台拉得到画布、对话里能重生成。
 */
class ExpertDataFlowTest extends TestCase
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

    /**
     * 照知识包里数据流用到的那几张表单原样造一套系统。
     *
     * 不手写字段清单：版式的槽位指着哪些 code 是知识包说了算的，手抄一份在这里
     * 只会在下次改版式时变成一堆假红。
     */
    private function fixture(AiExpert $expert): array
    {
        $pack = $expert->knowledgePack();
        $columns = [];
        $forms = [];

        foreach ($pack->dataFlows() as $flow) {
            $formKey = (string) ($flow['source']['form_key'] ?? '');
            $form = $pack->form($formKey);

            if ($form === null || isset($forms[$formKey])) {
                continue;
            }

            $columns[] = [
                'key' => $formKey,
                'name' => $form['name'],
                'node_type' => 'form',
                'parent_key' => null,
                'module' => (string) ($form['__moduleKey'] ?? ''),
                'purpose' => '',
                'needs_print' => false,
                'depth' => 0,
            ];

            $schema = [];

            foreach ($form['fields'] as $i => $field) {
                $schema[] = [
                    'id' => $formKey.'_f'.$i,
                    'code' => $field['code'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'parentId' => null,
                    'required' => (bool) ($field['required'] ?? false),
                    'specialSettings' => [],
                ];
            }

            $forms[$formKey] = ['title' => $form['name'], 'fieldSchema' => $schema];
        }

        return ['columns' => $columns, 'forms' => $forms];
    }

    private function sessionAt(Stage $stage, ?SessionPhase $phase = null): AiGenSession
    {
        $expert = $this->safetyExpert();
        $fixture = $this->fixture($expert);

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

    /** 模型这一轮只关心审批流和打印模板，数据流交给知识包铺 */
    private function pushEmptyArtifacts(): void
    {
        // 审批打印 8 张表单一批：报表补到 18 条后，夹具里的数据源表单有 16 张，要两批（product/45 S5）
        $batches = intdiv(count($this->fixture($this->safetyExpert())['columns']) + 7, 8);

        for ($i = 0; $i < $batches; $i++) {
            $this->deepseek->pushJson(['approval_flows' => [], 'print_templates' => []]);
        }
    }

    /** @return array<int, string> */
    private function flowCodes(AiGenSession $session): array
    {
        return array_map(
            static fn (array $flow): string => (string) $flow['pattern_code'],
            $this->blueprintOf($session)->dataFlows(),
        );
    }

    // ---------- 自动铺 ----------

    public function test_generation_seeds_the_expert_data_flows(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();

        $this->app->make(ArtifactsService::class)->generate($session);

        $flows = $this->blueprintOf($session)->dataFlows();
        $this->assertGreaterThanOrEqual(6, count($flows), '安全生产这一单应该自带一批核心报表');
        $this->assertLessThanOrEqual(ArtifactsService::MAX_DATA_FLOWS, count($flows));

        // 按 priority 排好，额度不够时从尾巴上砍才砍得对
        $priorities = array_column($flows, 'priority');
        $sorted = $priorities;
        sort($sorted);
        $this->assertSame($sorted, $priorities);

        foreach ($flows as $flow) {
            $this->assertNotSame('', (string) $flow['name']);
            $this->assertContains($flow['schedule'], DataFlowBuilder::SCHEDULES);
            $this->assertNotEmpty($flow['data']['nodes']);
            $this->assertTrue(DataFlowBuilder::validate($flow['data'], (string) $flow['name'])->passed());

            // 数据源要留成占位符：CUBE 数据源是导入时才注册的，这会儿还没有真 code
            $input = $flow['data']['nodes'][0];
            $this->assertSame('input', $input['type']);
            $this->assertSame(
                sprintf(DataFlowBuilder::CUBE_PLACEHOLDER, $flow['__columnKey']),
                $input['config']['dataset_code'],
            );
        }
    }

    public function test_a_deleted_data_flow_does_not_grow_back_on_reexpand(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $before = $this->flowCodes($session);
        $doomed = $before[0];

        $repo = $this->app->make(BlueprintRepository::class);
        $kept = array_values(array_filter(
            $repo->latest($session)->dataFlows(),
            static fn (array $flow): bool => $flow['pattern_code'] !== $doomed,
        ));
        $repo->confirm($repo->save(
            $session,
            Stage::Relations,
            $repo->latest($session)->with('data_flows', $kept),
            'human',
            42,
        ));
        $session->refresh()->forceFill(['stage' => Stage::Artifacts->value, 'status' => 'active'])->save();

        $this->app->make(ArtifactsService::class)->reexpand($session->refresh(), 42);

        // 重展开会把图重新算一遍，但不该把用户删掉的那条重新种回来
        $this->assertNotContains($doomed, $this->flowCodes($session));
        $this->assertCount(count($before) - 1, $this->flowCodes($session));
    }

    /**
     * 加了一张流程表单之后产物阶段会再问一次模型；分批时根本不问数据流，模型回来的
     * JSON 里一条报表都没有。这不等于「报表都不要了」—— 之前铺好的报表、驾驶舱、
     * 聚合页和它们的分组必须原样还在。
     */
    public function test_a_rerun_without_model_data_flows_keeps_the_existing_reports_and_pages(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $before = $this->blueprintOf($session);
        $this->assertNotEmpty($before->dataFlows());
        $this->assertNotEmpty($before->dashboards());

        $session->refresh()->forceFill(['stage' => Stage::Artifacts->value, 'status' => 'active'])->save();
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session->refresh());

        $after = $this->blueprintOf($session);

        $this->assertSame($this->flowCodesOf($before), $this->flowCodesOf($after), '重跑不该把铺好的报表清光');
        $this->assertCount(count($before->dashboards()), $after->dashboards());
        $this->assertCount(count($before->aggregatePages()), $after->aggregatePages());
        $this->assertArrayHasKey(PageBuilder::COCKPIT_GROUP_KEY, $after->columnsByKey());
        $this->assertArrayHasKey(PageBuilder::ANALYTICS_GROUP_KEY, $after->columnsByKey());
    }

    /** @return array<int, string> */
    private function flowCodesOf(Blueprint $blueprint): array
    {
        return array_map(static fn (array $flow): string => (string) $flow['pattern_code'], $blueprint->dataFlows());
    }

    public function test_seeded_flows_pass_the_precheck(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $session->refresh()->forceFill(['stage' => Stage::Precheck->value, 'status' => 'active'])->save();
        $this->app->make(PrecheckService::class)->run($session->refresh(), 42);

        $precheck = $this->blueprintOf($session)->toArray()['precheck'] ?? [];
        $dataFlowIssues = array_values(array_filter(
            $precheck['issues'] ?? [],
            static fn (array $issue): bool => ($issue['category'] ?? '') === 'data_flow',
        ));

        $this->assertSame([], $dataFlowIssues, json_encode($dataFlowIssues, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThanOrEqual(6, $precheck['stats']['data_flows'] ?? 0);
    }

    // ---------- 工作台读得到 ----------

    public function test_the_studio_lists_the_flows_and_serves_one_canvas(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $payload = $this->getJson("/api/v1/ai/sessions/{$session->id}/artifacts", $this->headers())
            ->assertOk()
            ->json('data');

        $list = $payload['artifacts'];
        $this->assertSame(count($list['data_flows']), $list['counts']['data_flows']);
        // 版式菜单也要带上，前端「换一条报表」的下拉框指着它
        $this->assertNotEmpty($payload['patterns']['data_flow']);

        $first = $list['data_flows'][0];
        $this->assertNotSame('', $first['name']);
        $this->assertContains($first['kind'], ['report', 'alert']);
        $this->assertGreaterThan(0, $first['node_count']);
        // 摘要里就要能看见这张报表出哪几列，不然用户得点开每一条才知道是不是他要的
        $this->assertNotEmpty($first['output_columns']);
        // 但整张画布不跟着列表走
        $this->assertArrayNotHasKey('data', $first);

        $canvas = $this->getJson("/api/v1/ai/sessions/{$session->id}/artifacts/data-flow/0", $this->headers())
            ->assertOk()
            ->json('data');

        $this->assertSame($first['pattern_code'], $canvas['pattern_code']);
        $this->assertCount($first['node_count'], $canvas['data']['nodes']);
        $this->assertNotEmpty($canvas['data']['edges']);
        $this->assertNotEmpty($canvas['slots']);

        $this->getJson("/api/v1/ai/sessions/{$session->id}/artifacts/data-flow/999", $this->headers())
            ->assertNotFound()
            ->assertJsonPath('code', 'DATA_FLOW_NOT_FOUND');
    }

    // ---------- 对话里改 ----------

    public function test_modify_can_drop_and_rebuild_a_data_flow(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);
        $session->refresh()->forceFill([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'status' => 'active',
        ])->save();

        $codes = $this->flowCodes($session->refresh());
        $doomed = $codes[0];
        $rebuilt = $codes[1];
        $before = count($this->deepseek->calls);

        $this->deepseek->pushJson([
            'reply' => '已调整。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'remove_data_flow', 'flowCode' => $doomed],
                ['op' => 'regenerate_data_flow', 'flowCode' => $rebuilt, 'schedule' => 'hourly'],
            ],
        ]);

        $result = $this->app->make(ModifyService::class)->modify(
            $session,
            '第一张报表不要了，第二张改成每小时算一次',
            ['kind' => 'data_flow', 'flowCode' => $doomed, 'ids' => []],
            42,
        );

        $this->assertFalse($result['needs_clarification']);
        // 一次就过：ops 被拒会重问一轮，而这两条都是合法的
        $this->assertCount($before + 1, $this->deepseek->calls);

        $after = $this->blueprintOf($session)->dataFlows();
        $this->assertNotContains($doomed, array_column($after, 'pattern_code'));

        $touched = null;

        foreach ($after as $flow) {
            if ($flow['pattern_code'] === $rebuilt) {
                $touched = $flow;
            }
        }

        $this->assertNotNull($touched, '重生成不该把这条流弄丢');
        $this->assertSame('hourly', $touched['schedule']);
        $this->assertTrue(DataFlowBuilder::validate($touched['data'], (string) $touched['name'])->passed());
    }

    public function test_removing_the_source_form_takes_its_data_flows_with_it(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);
        $session->refresh()->forceFill([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'status' => 'active',
        ])->save();

        $flows = $this->blueprintOf($session)->dataFlows();
        $columnKey = (string) $flows[0]['__columnKey'];
        $orphans = array_values(array_filter(
            $flows,
            static fn (array $flow): bool => (string) $flow['__columnKey'] === $columnKey,
        ));
        $this->assertNotEmpty($orphans);

        $this->deepseek->pushJson([
            'reply' => '已删除。',
            'needs_clarification' => false,
            'ops' => [['op' => 'remove_column', 'key' => $columnKey]],
        ]);

        $this->app->make(ModifyService::class)->modify($session, '这张表单不要了', [], 42);

        // 数据源没了，挂在上面的报表留着也只会在预检里报红
        foreach ($this->blueprintOf($session)->dataFlows() as $flow) {
            $this->assertNotSame($columnKey, (string) $flow['__columnKey']);
        }
    }

    // ---------- 仪表盘与报表页 ----------

    public function test_generation_also_lays_out_a_cockpit_and_one_page_per_report(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $blueprint = $this->blueprintOf($session);
        $dashboards = $blueprint->dashboards();
        $pages = $blueprint->aggregatePages();

        $this->assertNotEmpty($dashboards, '一套系统至少要有一张驾驶舱');
        $this->assertNotEmpty($pages, '算出来的报表要有地方看');

        // 第一张永远是跨业务域的总览，后面才是分域看板
        $this->assertSame(PageBuilder::DASHBOARD_KEY, (string) $dashboards[0]['__columnKey']);

        // 每个页面在目录树上都得有自己的栏目，否则同步进系统之后没有入口
        $byKey = $blueprint->columnsByKey();

        foreach (array_merge($dashboards, $pages) as $page) {
            $key = (string) $page['__columnKey'];
            $this->assertArrayHasKey($key, $byKey, "页面 {$key} 没有对应的栏目");
            $this->assertContains($byKey[$key]['node_type'], ['dashboard', 'aggregate']);
            $this->assertLessThanOrEqual(20, mb_strlen((string) $byKey[$key]['name']));
        }

        // 老板要先看到看板：两个页面分组必须排在所有业务栏目前面，
        // 导入时 sort_no 就是按这个数组顺序递增的
        $topLevel = array_values(array_filter(
            $blueprint->columns(),
            static fn (array $c): bool => ($c['parent_key'] ?? null) === null,
        ));

        $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, (string) $topLevel[0]['key'], '驾驶舱分组要排第一');
        $this->assertSame(PageBuilder::ANALYTICS_GROUP_KEY, (string) $topLevel[1]['key'], '数据分析分组要排第二');

        // 页面挂在分组下面，而不是顶层平铺
        foreach ($dashboards as $dashboard) {
            $this->assertSame(
                PageBuilder::COCKPIT_GROUP_KEY,
                $byKey[(string) $dashboard['__columnKey']]['parent_key'],
            );
        }

        foreach ($pages as $page) {
            $this->assertSame(
                PageBuilder::ANALYTICS_GROUP_KEY,
                $byKey[(string) $page['__columnKey']]['parent_key'],
            );
        }

        // 页面栏目不是表单：字段那一格绝不能把它们算进去，否则会去给一张仪表盘生成字段
        foreach ($blueprint->formColumns() as $column) {
            $this->assertContains($column['node_type'], ['form', 'flow_form']);
        }

        // 报表页勾的是报表输出的那几列，取数后按列名对齐
        foreach ($pages as $page) {
            $this->assertContains($page['pattern_code'], $this->flowCodes($session));
            $this->assertNotEmpty($page['fields']);
        }

        // 每张看板上的每个组件都得绑到一张真表单的真字段上
        foreach ($dashboards as $dashboard) {
            $this->assertNotEmpty($dashboard['widgets'], "看板 {$dashboard['__columnKey']} 是空的");

            foreach ($dashboard['widgets'] as $widget) {
                $this->assertTrue($blueprint->isFormColumn((string) $widget['column_key']));
                $codes = array_column($blueprint->fields((string) $widget['column_key']), 'code');

                foreach ([$widget['dimension'] ?? null, $widget['metric'] ?? null] as $ref) {
                    if (is_array($ref)) {
                        $this->assertContains($ref['code'], $codes);
                    }
                }

                $this->assertGreaterThan(0, (int) ($widget['position']['w'] ?? 0));
            }
        }
    }

    public function test_the_pages_survive_the_precheck_and_reach_the_studio(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);

        $session->refresh()->forceFill(['stage' => Stage::Precheck->value, 'status' => 'active'])->save();
        $this->app->make(PrecheckService::class)->run($session->refresh(), 42);

        // 页面栏目是平台支持的类型，预检不该把它们当成非法栏目
        $issues = array_values(array_filter(
            $this->blueprintOf($session)->toArray()['precheck']['issues'] ?? [],
            static fn (array $issue): bool => str_starts_with((string) ($issue['code'] ?? ''), 'outline.node_type'),
        ));
        $this->assertSame([], $issues, json_encode($issues, JSON_UNESCAPED_UNICODE));

        $artifacts = $this->getJson("/api/v1/ai/sessions/{$session->id}/artifacts", $this->headers())
            ->assertOk()
            ->json('data.artifacts');

        $this->assertSame(count($artifacts['pages']), $artifacts['counts']['pages']);
        $this->assertSame('dashboard', $artifacts['pages'][0]['page_type']);
        $this->assertGreaterThan(0, $artifacts['pages'][0]['widget_count']);
    }

    public function test_deleting_a_report_takes_its_page_with_it(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);
        $session->refresh()->forceFill([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'status' => 'active',
        ])->save();

        $doomed = (string) $this->blueprintOf($session)->aggregatePages()[0]['pattern_code'];

        $this->deepseek->pushJson([
            'reply' => '已删除。',
            'needs_clarification' => false,
            'ops' => [['op' => 'remove_data_flow', 'flowCode' => $doomed]],
        ]);

        $this->app->make(ModifyService::class)->modify($session, '第一张报表不要了', [], 42);

        $blueprint = $this->blueprintOf($session);
        $codes = array_column($blueprint->aggregatePages(), 'pattern_code');
        $this->assertNotContains($doomed, $codes, '报表没了，报表页也不该留着');

        // 栏目也要跟着走，否则目录里留下一个点开没数据的入口
        $this->assertArrayNotHasKey(
            'frm_view_'.$doomed,
            $blueprint->columnsByKey(),
        );

        // 还剩别的报表，装它们的分组得留着
        $this->assertArrayHasKey(PageBuilder::ANALYTICS_GROUP_KEY, $blueprint->columnsByKey());
    }

    public function test_deleting_every_report_takes_the_analytics_group_with_them(): void
    {
        $session = $this->sessionAt(Stage::Artifacts);
        $this->pushEmptyArtifacts();
        $this->app->make(ArtifactsService::class)->generate($session);
        $session->refresh()->forceFill([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'status' => 'active',
        ])->save();

        $before = $this->blueprintOf($session);
        $this->assertArrayHasKey(PageBuilder::ANALYTICS_GROUP_KEY, $before->columnsByKey());

        $ops = [];

        foreach ($before->dataFlows() as $flow) {
            $ops[] = ['op' => 'remove_data_flow', 'flowCode' => (string) $flow['pattern_code']];
        }

        $this->deepseek->pushJson([
            'reply' => '都删了。',
            'needs_clarification' => false,
            'ops' => $ops,
        ]);

        $this->app->make(ModifyService::class)->modify($session, '这些报表都不要了', [], 42);

        $byKey = $this->blueprintOf($session)->columnsByKey();

        $this->assertArrayNotHasKey(
            PageBuilder::ANALYTICS_GROUP_KEY,
            $byKey,
            '报表删光了，装它们的分组不该在目录最上面留一个点开什么都没有的空壳',
        );

        // 驾驶舱绑的是表单不是报表，表单还在就不该跟着被清掉
        $this->assertArrayHasKey(PageBuilder::COCKPIT_GROUP_KEY, $byKey);
    }

    /** @return array<string, string> 网关透传的租户上下文 */
    private function headers(): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '7', 'X-User-Id' => '42'];
    }
}
