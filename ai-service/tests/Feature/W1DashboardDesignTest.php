<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\Dashboard\DashboardDesigner;
use App\Domain\Generation\Artifacts\Dashboard\DashboardLayout;
use App\Domain\Generation\Artifacts\Dashboard\DashboardThemes;
use App\Domain\Generation\Artifacts\Dashboard\WidgetSpec;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ModifyHonesty;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Modify\ModifyScope;
use App\Domain\Generation\Modify\Ops\DashboardDescriber;
use App\Domain\Generation\Modify\Ops\DashboardDiff;
use App\Domain\Generation\Modify\Ops\DashboardOps;
use App\Domain\Generation\Modify\PatchRejectedException;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Publish\PageSchemaBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * W1：驾驶舱 / 看板由 AI 设计、多样化，并且能在对话里改（图表类型、主题、布局、加删图、口径）。
 *
 * 夹具是开发服会话 42（化工安全，60 张表单、9 块看板）已发布的真实蓝图（只读导出、裁掉了字段的大部分属性）。
 */
class W1DashboardDesignTest extends TestCase
{
    use RefreshDatabase;

    private const HAZARD_BOARD = 'frm_cockpit_hazard_investigation';

    private FakeDeepSeekClient $llm;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 404)]);
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->llm = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->llm);
    }

    private function s42(): Blueprint
    {
        $raw = json_decode((string) file_get_contents(base_path('tests/Fixtures/dashboard/session42-blueprint574.json')), true);

        return Blueprint::fromArray($raw);
    }

    private function board(Blueprint $bp, string $key): array
    {
        foreach ($bp->dashboards() as $board) {
            if ($board['__columnKey'] === $key) {
                return $board;
            }
        }

        $this->fail('没有看板 '.$key);
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);
    }

    // ---------- 规则底稿：不再千篇一律 ----------

    public function test_rule_boards_rotate_themes_number_widgets_and_vary_chart_kinds(): void
    {
        $bp = $this->s42();
        $built = (new PageBuilder)->build($bp, $bp->dataFlows());
        $boards = $built['dashboards'];

        $this->assertGreaterThanOrEqual(5, count($boards));
        $themes = array_column($boards, 'theme');
        $this->assertGreaterThanOrEqual(5, count(array_unique($themes)), '每块看板一个主题，不再一律白底蓝柱');
        $this->assertTrue(DashboardThemes::isDark($boards[0]['theme']), '总览驾驶舱是深色大屏感');

        $kinds = [];

        foreach ($boards as $board) {
            $ids = array_column($board['widgets'], 'id');
            $this->assertSame(count($ids), count(array_unique($ids)), '组件编号不重复');
            $this->assertStringStartsWith('w', $ids[0]);

            foreach ($board['widgets'] as $w) {
                $kinds[$w['kind']] = true;
            }
        }

        $this->assertArrayHasKey('ranking', $kinds, '按部门 / 人员分组的图换成排行');

        // 每块都能转成平台 schema：内置主题写进 globalSettings，图形变体写进 style
        $schemas = new PageSchemaBuilder;
        $fieldTypes = PageSchemaBuilder::fieldTypes($bp->toArray());

        foreach ($boards as $i => $board) {
            $schema = $schemas->dashboard(100 + $i, $board['name'], $board['widgets'], $this->columnIds($bp), $this->columnNames($bp), $board, $fieldTypes);
            $this->assertNotNull($schema, $board['name']);
            $this->assertSame(DashboardThemes::THEMES[$board['theme']][1], $schema['globalSettings']['themePreset']);
        }
    }

    // ---------- 对话里改看板 ----------

    public function test_chat_ops_add_change_move_theme_and_remove_widgets(): void
    {
        $bp = $this->s42();
        $before = $this->board($bp, self::HAZARD_BOARD);
        $firstId = DashboardOps::withIds($before['widgets'])[1]['id'];

        $out = $this->patcher()->apply($bp, [
            ['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'position' => 'first',
                'widget' => ['kind' => '面积图', 'title' => '隐患月度趋势', 'form' => 'frm_hazard_ledger',
                    'dimension' => ['field' => 'found_date', 'granularity' => 'year_month'], 'width' => 'full', 'height' => 'l']],
            ['op' => 'update_widget', 'dashboardKey' => '隐患排查治理看板', 'widgetId' => $firstId, 'set' => ['kind' => 'pie', 'variant' => 'donut', 'time_range' => 'this_month']],
            ['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD,
                'widget' => ['kind' => 'metric', 'title' => '本年整改投入', 'form' => 'frm_hazard_ledger', 'metric' => ['field' => 'rectify_cost', 'aggregation' => 'sum'], 'time_range' => 'this_year']],
            ['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'filter', 'form' => 'frm_hazard_ledger', 'field' => 'owner_dept']],
            ['op' => 'set_dashboard_theme', 'dashboardKey' => self::HAZARD_BOARD, 'theme' => '深色科技'],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(5, $out['applied']);
        $after = $this->board($out['blueprint'], self::HAZARD_BOARD);

        $this->assertSame('dark-tech', $after['theme']);
        $this->assertSame('chat', $after['__designed']);
        $this->assertSame('line', $after['widgets'][0]['kind'], '放到了第一个');
        $this->assertSame('area', $after['widgets'][0]['variant']);
        $this->assertSame('year_month', $after['widgets'][0]['dimension']['granularity']);
        $this->assertSame(60, $after['widgets'][0]['position']['w']);

        $changed = array_values(array_filter($after['widgets'], static fn (array $w): bool => $w['id'] === $firstId))[0];
        $this->assertSame('pie', $changed['kind']);
        $this->assertSame('donut', $changed['variant']);
        $this->assertSame('this_month', $changed['time_range']['preset']);
        $this->assertSame('found_date', $changed['time_range']['code'], '时间范围按单据上第一个日期项算');

        $this->assertNoOverlap($after['widgets']);

        // 平台 schema：深色主题、面积图、环形图、本月条件、筛选联动
        $schema = (new PageSchemaBuilder)->dashboard(9, $after['name'], $after['widgets'], $this->columnIds($bp), $this->columnNames($bp), $after,
            PageSchemaBuilder::fieldTypes($out['blueprint']->toArray()));
        $this->assertSame('dark-tech', $schema['globalSettings']['themePreset']);
        $byType = [];

        foreach ($schema['widgets'] as $w) {
            $byType[$w['widgetType']][] = $w;
        }

        $this->assertTrue((bool) ((array) $byType['line'][0]['style'])['lineArea']);
        $this->assertSame('donut', ((array) $byType['pie'][0]['style'])['pieType']);
        $this->assertContains('this_month', array_column($byType['pie'][0]['dataBinding']['filters'], 'operator'));
        $this->assertNotEmpty(((array) $byType['filter'][0]['style'])['targetWidgetIds']);

        // 改动说给用户听
        $diff = ChangeDiff::between($bp, $out['blueprint']);
        $kinds = array_column($diff->items, 'kind');
        $this->assertContains('dashboard_theme', $kinds);
        $this->assertContains('dashboard_widget_added', $kinds);
        $this->assertContains('dashboard_widget_changed', $kinds);
        $this->assertTrue(DashboardDiff::touched($bp, $out['blueprint']));

        // 改了看板：不再补「怎么改看板」那段；没改看板时才补，并且不再说「改不了」
        $review = ModifyHonesty::review($bp, $out['blueprint'], $diff, '驾驶舱颜色要多样，图表别只有蓝色');
        $this->assertNotContains(ProposalService::STYLING_NOTE, $review['unmet']);
        $this->assertStringNotContainsString('改不了', ProposalService::STYLING_NOTE);
        $this->assertStringContainsString('问数', ProposalService::STYLING_NOTE);

        // 删一个
        $removed = $this->patcher()->apply($out['blueprint'], [['op' => 'remove_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widgetId' => $firstId]]);
        $this->assertSame(1, $removed['applied']);
        $this->assertNotContains($firstId, array_column($this->board($removed['blueprint'], self::HAZARD_BOARD)['widgets'], 'id'));
    }

    public function test_impossible_requests_are_rejected_with_a_reason(): void
    {
        $bp = $this->s42();

        $cases = [
            // 内置主题下单张图另配色：平台运行态强制跟主题走
            [['op' => 'set_dashboard_theme', 'dashboardKey' => PageBuilder::DASHBOARD_KEY, 'theme' => 'deep-ocean', 'colorScheme' => 'warm-vibrant'], '配色'],
            // 文本项求和
            [['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'metric', 'form' => 'frm_hazard_ledger', 'metric' => ['field' => 'location', 'aggregation' => 'sum']]], '不是数字'],
            // 平台没有的图
            [['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'map', 'form' => 'frm_hazard_ledger']], ''],
            // 编的字段
            [['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'bar', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'nope']]], '没有「nope」'],
            // 编的看板
            [['op' => 'remove_widget', 'dashboardKey' => 'frm_cockpit_nope', 'widgetId' => 'w1'], '没有「frm_cockpit_nope」'],
        ];

        foreach ($cases as [$op, $needle]) {
            try {
                DashboardOps::apply($bp, (string) $op['op'], $op);
                $this->fail('应当驳回：'.json_encode($op, JSON_UNESCAPED_UNICODE));
            } catch (PatchRejectedException $e) {
                if ($needle !== '') {
                    $this->assertStringContainsString($needle, $e->getMessage());
                }
            }
        }
    }

    public function test_chat_edits_survive_the_rule_rebuild_and_removed_boards_stay_removed(): void
    {
        $bp = $this->s42();
        $out = $this->patcher()->apply($bp, [
            ['op' => 'set_dashboard_theme', 'dashboardKey' => self::HAZARD_BOARD, 'theme' => 'warm-sand'],
            ['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'text', 'content' => '隐患治理']],
            ['op' => 'remove_dashboard', 'dashboardKey' => 'frm_cockpit_risk_control'],
            ['op' => 'add_dashboard', 'name' => '承包商看板', 'theme' => 'clean', 'widgets' => [
                ['kind' => 'bar', 'variant' => 'horizontal', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'owner_dept'], 'colorScheme' => 'warm-vibrant'],
            ]],
        ]);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $patched = $out['blueprint'];
        $this->assertContains('frm_cockpit_risk_control', $patched->get('dashboards_removed'));
        $this->assertNull($patched->findColumn('frm_cockpit_risk_control'));
        $newKey = 'frm_cockpit_c1';
        $this->assertSame('dashboard', $patched->findColumn($newKey)['node_type']);
        $this->assertSame(PageBuilder::COCKPIT_GROUP_KEY, $patched->findColumn($newKey)['parent_key']);

        // 改字段 / 加报表触发的重新展开（PageBuilder 底稿）不能把对话里的改动冲掉
        $rebuilt = $patched->withMerge((new PageBuilder)->build($patched, $patched->dataFlows()));
        $keys = array_column($rebuilt->dashboards(), '__columnKey');
        $this->assertNotContains('frm_cockpit_risk_control', $keys, '删掉的看板不长回来');
        $this->assertNull($rebuilt->findColumn('frm_cockpit_risk_control'));
        $this->assertContains($newKey, $keys, '新建的看板留着');
        $this->assertNotNull($rebuilt->findColumn($newKey));
        $hazard = $this->board($rebuilt, self::HAZARD_BOARD);
        $this->assertSame('warm-sand', $hazard['theme']);
        $this->assertSame('text', end($hazard['widgets'])['kind']);
        $this->assertSame('warm-vibrant', $this->board($rebuilt, $newKey)['widgets'][0]['color_scheme']);

        // 图上用到的字段没了：重新展开时那张图跟着走；新看板上只有这一张图，整块退场
        $forms = $rebuilt->forms();
        $forms['frm_hazard_ledger']['fieldSchema'] = array_values(array_filter(
            $forms['frm_hazard_ledger']['fieldSchema'],
            static fn (array $f): bool => ($f['code'] ?? '') !== 'owner_dept',
        ));
        $withoutDept = $rebuilt->with('forms', $forms);
        $again = $withoutDept->withMerge((new PageBuilder)->build($withoutDept, $withoutDept->dataFlows()));

        foreach ($this->board($again, self::HAZARD_BOARD)['widgets'] as $w) {
            $this->assertNotContains('owner_dept', WidgetSpec::codesOf($w));
        }

        $this->assertNotContains($newKey, array_column($again->dashboards(), '__columnKey'));
    }

    public function test_dashboard_selection_scopes_board_ops(): void
    {
        $bp = $this->s42();
        $scope = ModifyScope::fromSelection($bp, ['kind' => 'column', 'ids' => [self::HAZARD_BOARD]]);
        $this->assertSame(ModifyScope::IN_SCOPE, $scope->judge($bp, ['op' => 'update_widget', 'dashboardKey' => self::HAZARD_BOARD], 'update_widget'));
        $this->assertSame(ModifyScope::OUT_OF_SCOPE, $scope->judge($bp, ['op' => 'update_widget', 'dashboardKey' => PageBuilder::DASHBOARD_KEY], 'update_widget'));

        $detail = DashboardDescriber::selectionDetail($bp, self::HAZARD_BOARD);
        $this->assertStringContainsString('dashboardKey='.self::HAZARD_BOARD, $detail);
        $this->assertStringContainsString('w1 ', $detail);
        $this->assertStringContainsString('found_date', $detail, '取数字段带 code');

        $overview = DashboardDescriber::overview($bp, '驾驶舱换个颜色');
        $this->assertStringContainsString(PageBuilder::DASHBOARD_KEY, $overview);
        $this->assertStringContainsString('组件：', $overview, '说到看板外观时给组件明细');

        // 看板操作写进输出格式（不管能不能挂 AI 小工具）
        $this->assertStringContainsString('"op": "add_widget"', ModifyOps::outputSpec(true));
        $this->assertStringContainsString('"op": "set_dashboard_theme"', ModifyOps::outputSpec(false));
        $this->assertStringNotContainsString('bind_ai_tool', ModifyOps::outputSpec(false));
    }

    // ---------- 建系统时 AI 设计 ----------

    public function test_designer_applies_a_valid_design_and_keeps_rules_for_bad_boards(): void
    {
        $bp = $this->s42();
        $json = ['boards' => [
            ['key' => self::HAZARD_BOARD, 'theme' => 'dark-tech', 'widgets' => [
                ['kind' => 'text', 'content' => '隐患治理', 'width' => 'full'],
                ['kind' => 'metric', 'title' => '本月新增隐患', 'form' => 'frm_hazard_ledger', 'metric' => ['aggregation' => 'count'], 'time_range' => 'this_month', 'width' => '1/4'],
                ['kind' => 'metric', 'title' => '整改投入', 'form' => 'frm_hazard_ledger', 'metric' => ['field' => 'rectify_cost', 'aggregation' => 'sum'], 'width' => '1/4'],
                ['kind' => 'line', 'variant' => 'area', 'title' => '隐患月度趋势', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'found_date', 'granularity' => 'year_month'], 'width' => '2/3', 'height' => 'l'],
                ['kind' => 'ranking', 'variant' => 'podium', 'title' => '部门排行', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'owner_dept'], 'limit' => 10, 'width' => '1/3', 'height' => 'l'],
                ['kind' => 'pie', 'title' => '按日期的饼图（不合理）', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'found_date']],
                ['kind' => 'bar', 'form' => 'frm_not_exists', 'dimension' => ['field' => 'x']],
            ]],
            // 只有一个能用的组件：不用模型的设计，保留底稿，只换主题
            ['key' => 'frm_cockpit_risk_control', 'theme' => 'teal-ops', 'widgets' => [
                ['kind' => 'metric', 'form' => 'frm_risk_point'],
            ]],
        ]];

        $result = DashboardDesigner::apply($bp, $json);
        $this->assertSame(1, $result['designed']);
        $this->assertCount(2, $result['dropped']);
        $hazard = $this->board($result['blueprint'], self::HAZARD_BOARD);
        $this->assertSame('ai', $hazard['__designed']);
        $this->assertSame(['text', 'metric', 'metric', 'line', 'ranking'], array_column($hazard['widgets'], 'kind'));
        $this->assertSame(['w1', 'w2', 'w3', 'w4', 'w5'], array_column($hazard['widgets'], 'id'));
        $this->assertNoOverlap($hazard['widgets']);

        $risk = $this->board($result['blueprint'], 'frm_cockpit_risk_control');
        $this->assertArrayNotHasKey('__designed', $risk);
        $this->assertSame('teal-ops', $risk['theme']);
        $this->assertSame($this->board($bp, 'frm_cockpit_risk_control')['widgets'], $risk['widgets']);
    }

    public function test_designer_calls_the_model_once_and_falls_back_on_failure(): void
    {
        config(['ai_generation.dashboard_designer' => true]);
        $session = app(SessionService::class)->create(1, 42, '化工安全', SessionMode::Studio);
        $bp = $this->s42();
        $prompts = [];
        $this->llm->respondWith(function (array $messages) use (&$prompts): array {
            $prompts[] = (string) ($messages[1]['content'] ?? '');

            return ['boards' => [['key' => PageBuilder::DASHBOARD_KEY, 'theme' => 'deep-ocean', 'widgets' => [
                ['kind' => 'metric', 'form' => 'frm_accident_report', 'metric' => ['aggregation' => 'count'], 'time_range' => 'this_year'],
                ['kind' => 'bar', 'variant' => 'horizontal', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'owner_dept']],
                ['kind' => 'line', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'found_date', 'granularity' => 'year_week']],
            ]]]];
        });

        $designed = app(DashboardDesigner::class)->design($session, $bp);
        $this->assertCount(1, $prompts, '全部看板一次调用');
        $this->assertStringContainsString(self::HAZARD_BOARD, $prompts[0]);
        $this->assertStringContainsString('found_date', $prompts[0]);
        $this->assertSame('ai', $this->board($designed, PageBuilder::DASHBOARD_KEY)['__designed']);
        $this->assertSame('year_week', $this->board($designed, PageBuilder::DASHBOARD_KEY)['widgets'][2]['dimension']['granularity']);

        // 模型出错：原样返回（规则底稿）
        $this->llm->respondWith(static fn (): array => throw new \RuntimeException('模型不可用'));
        $fallback = app(DashboardDesigner::class)->design($session, $bp);
        $this->assertSame($bp->dashboards(), $fallback->dashboards());

        // 关掉时不调模型
        config(['ai_generation.dashboard_designer' => false]);
        $this->assertSame($bp->dashboards(), app(DashboardDesigner::class)->design($session, $bp)->dashboards());
    }

    // ---------- 计划模式 ----------

    public function test_plan_diff_shows_changed_boards_with_widget_entries(): void
    {
        $bp = $this->s42();
        $cand = $this->patcher()->apply($bp, [
            ['op' => 'set_dashboard_theme', 'dashboardKey' => self::HAZARD_BOARD, 'theme' => 'graphite-pro'],
            ['op' => 'add_widget', 'dashboardKey' => self::HAZARD_BOARD, 'widget' => ['kind' => 'pie', 'variant' => 'donut', 'form' => 'frm_hazard_ledger', 'dimension' => ['field' => 'hazard_level']]],
        ])['blueprint'];

        $diff = PlanDiff::compute($bp, $cand, ReferenceIndex::of($bp), ReferenceIndex::of($cand), false);
        $this->assertArrayHasKey(self::HAZARD_BOARD, $diff['forms']);
        $page = $diff['forms'][self::HAZARD_BOARD];
        $this->assertSame('dashboard', $page['kind']);
        $this->assertSame('changed', $page['state']);
        $this->assertSame('graphite-pro', $page['theme']['key']);
        $added = array_values(array_filter($page['fields'], static fn (array $f): bool => $f['status'] === 'add'));
        $this->assertCount(1, $added);
        $this->assertSame('pie', $added[0]['widget']['kind']);
        $this->assertNotNull($added[0]['widget']['position']);
        $this->assertArrayNotHasKey(PageBuilder::DASHBOARD_KEY, $diff['forms'], '没改的看板不进原型');

        $card = array_values(array_filter($diff['cards'], static fn (array $c): bool => $c['form'] === self::HAZARD_BOARD))[0];
        $this->assertSame(1, $card['counts']['add']);
    }

    // ---------- 布局 ----------

    public function test_layout_packs_rows_without_overlap(): void
    {
        $widgets = DashboardLayout::pack([
            ['kind' => 'metric'], ['kind' => 'metric'], ['kind' => 'metric'],
            ['kind' => 'bar', 'size' => DashboardLayout::size('bar', '2/3')],
            ['kind' => 'pie'],
            ['kind' => 'text'],
            ['kind' => 'table'],
        ]);

        $this->assertNoOverlap($widgets);
        $this->assertSame(0, $widgets[3]['position']['x']);
        $this->assertSame(60, $widgets[4]['position']['x'] + $widgets[4]['position']['w'], '有图的一行撑满');
        $this->assertSame(60, $widgets[6]['position']['w']);
    }

    // ---------- 工具 ----------

    private function assertNoOverlap(array $widgets): void
    {
        foreach ($widgets as $i => $a) {
            foreach ($widgets as $j => $b) {
                if ($i >= $j) {
                    continue;
                }

                $pa = $a['position'];
                $pb = $b['position'];
                $apart = $pa['x'] + $pa['w'] <= $pb['x'] || $pb['x'] + $pb['w'] <= $pa['x']
                    || $pa['y'] + $pa['h'] <= $pb['y'] || $pb['y'] + $pb['h'] <= $pa['y'];
                $this->assertTrue($apart, '组件 '.$i.' 和 '.$j.' 叠在一起了');
            }
        }
    }

    /** @return array<string, int> */
    private function columnIds(Blueprint $bp): array
    {
        $ids = [];

        foreach ($bp->columns() as $i => $c) {
            $ids[(string) $c['key']] = 1000 + $i;
        }

        return $ids;
    }

    /** @return array<string, string> */
    private function columnNames(Blueprint $bp): array
    {
        $names = [];

        foreach ($bp->columns() as $c) {
            $names[(string) $c['key']] = (string) $c['name'];
        }

        return $names;
    }
}
