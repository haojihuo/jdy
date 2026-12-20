<?php

namespace Tests\Feature;

use App\Billing\GenerationEstimate;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\FormConcept;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Expert\UserWish;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\Rules\CompletenessRule;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Stages\RelationsService;
use App\Domain\Generation\Turn\TurnStream;
use App\Http\Presenters\GenerationPresenter;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Jobs\RunOutlineJob;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BillingFake;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 目录分期：第一期只放核心表单，其余记成「可以继续加的内容」。
 *
 * 用内置的三份真实蓝本测 —— 限额、依赖这些事，拿两三张表的假蓝本看不出问题。
 */
class OutlinePhaseTest extends TestCase
{
    use RefreshDatabase;

    /** 精简档的说法：分期、15 张、later 这些老用例都按精简档钉（product/45：要「一套系统」默认是标准档） */
    private const LITE = '帮我先搭个精简版';

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    // ---------- 读懂客户的话 ----------

    #[DataProvider('sayings')]
    public function test_the_wish_is_read_from_the_customers_words(array $said, ?int $count, bool $full): void
    {
        $wish = new UserWish($said);

        $this->assertSame([$count, $full], [$wish->count, $wish->full], implode(' / ', $said));
    }

    public static function sayings(): array
    {
        return [
            [['把 CRM、ERP 和安全生产整合成一套'], null, false],
            [['只要两张表：一张表记设备，一张表记维修'], 2, false],
            [['就做一个台账'], 1, false],
            [['做一个台账管理系统'], null, false],
            [['大概二十张表单就行'], 20, false],
            [['先做10张核心表单'], 10, false],
            [['客户要 3 张表，订单要 4 张表'], 7, false],
            [['不要超过 30 张表'], 30, false],
            [['我们现在有 50 张表格在用，想搬到线上'], null, false],
            [['第3张表改一下'], null, false],
            [['设备管理，一张表里要能看到全部记录'], null, false],
            [['要一套完整的安全生产系统'], null, true],
            [['ERP，模块全部都要'], null, true],
            [['现在的资料不完整，想整理一下'], null, false],
            [['要完整的 ERP', '算了，先做 12 张表'], 12, false],
            [['先做 12 张表', '还是全部都要吧'], null, true],
        ];
    }

    public function test_named_and_refused_forms(): void
    {
        $wish = new UserWish(['要有隐患排查记录和设备定期点检，不要销售报价单，不要漏掉采购订单。客户管理也要'], ['危险化学品台账']);

        $this->assertTrue($wish->names('隐患排查记录'));
        $this->assertTrue($wish->names('采购订单'));
        $this->assertTrue($wish->names('危险化学品台账'), '附件里有的表算点名');
        $this->assertFalse($wish->names('销售报价单'));
        $this->assertTrue($wish->refuses('销售报价单'));
        $this->assertFalse($wish->names('客户档案'));
        $this->assertTrue($wish->touches('客户档案'));
    }

    // ---------- 选哪些 ----------

    #[DataProvider('singles')]
    public function test_a_single_domain_stays_within_the_limit(string $code): void
    {
        $session = $this->ready([$code]);
        $plan = $this->planOf($session);

        $this->assertLessThanOrEqual(15, count($this->pickedOf($session, $plan)));
        $this->assertGreaterThanOrEqual(12, count($this->pickedOf($session, $plan)), '名额不该空着一大半');
        $this->assertNoMissingDependency($session, $plan);
    }

    public static function singles(): array
    {
        return [['erp'], ['safety_production'], ['safety_assessment'], ['mfg_quality']];
    }

    /**
     * 三份内置蓝本的第一期名单，一字不差地钉住。改了排序规则这里会红，
     * 请人看过新名单再改：天天要填的单据和它们的基础资料要在，业务链不能断。
     */
    #[DataProvider('firstPhases')]
    public function test_the_first_phase_of_each_builtin_pack(string $code, array $expected, array $later): void
    {
        $session = $this->ready([$code]);
        $picked = array_column($this->pickedOf($session, $this->planOf($session)), 'name');

        $this->assertSame($expected, $picked);
        $this->assertSame([], array_intersect($later, $picked), '计划、制度、统计类留到以后');
    }

    public static function firstPhases(): array
    {
        return [
            'erp' => ['erp', [
                '组织与工厂', '物料档案', '客户档案', '供应商档案', '仓库与库位',
                '销售订单', '发货单', '采购订单', '到货收货单', '入库单', '出库单',
                '应收单', '应付单', '收付款单', '异常待办',
            ], ['审批策略', '价格与折扣策略', '经营指标口径', '供应商评价']],
            'safety_production' => ['safety_production', [
                '特种作业人员资质台账', '安全培训记录', '新员工三级安全教育卡', '风险单元清单', '风险点台账',
                '隐患登记台账', '隐患整改通知单', '隐患整改验收记录', '动火作业许可证', '设备设施台账',
                '职业健康体检记录', '应急预案台账', '应急演练记录', '事故事件报告', '综合安全检查记录',
            ], ['安全生产目标', '年度安全培训计划', '隐患排查计划', '安全生产制度台账', '安全生产管理机构']],
            'safety_assessment' => ['safety_assessment', [
                '客户主体', '厂区与装置', '线索与商机', '跟进记录', '合同', '到账与核销', '评价项目', '资料与版本登记',
                '工作方案与现场计划', '现场勘验记录', '评价单元', '问题与对策建议', '整改反馈与复核', '报告编制与版本', '报告签发',
            ], ['机构资质', '项目计划与节点', '评价方法选择', '项目预算']],
            // 制造业质量管理（product/48）：抽样规则 → 检验单 → 不合格与围堵 → 处置 → 纠正措施，客诉一条线，计量设备卡打底
            'mfg_quality' => ['mfg_quality', [
                '物料档案', '客户档案', '供应商档案', '缺陷代码库', '抽样规则与连续批履历', '来料检验单', '首件确认单', '检验批与抽样执行',
                '包装与出货核准单', '不合格与围堵单', '不合格品处置', '纠正预防措施', '客诉与退回单', '计量设备卡', '批次档案',
            ], ['管理评审', '质量目标与经营指标', '过程控制计划', '立铣刀检验记录']],
        ];
    }

    public function test_a_team_keeps_the_daily_documents_of_every_domain(): void
    {
        $session = $this->ready(['erp', 'safety_production', 'safety_assessment'], '把 CRM、ERP 和安全生产整合成一套，先做精简版');
        $picked = array_column($this->pickedOf($session, $this->planOf($session)), 'name');

        $this->assertSame([], array_diff([
            '销售订单', '采购订单', '入库单', '出库单',
            '隐患登记台账', '隐患整改通知单', '动火作业许可证', '安全培训记录', '设备设施台账',
            '合同', '评价项目', '报告签发', '问题与对策建议', '整改反馈与复核',
        ], $picked));
        $this->assertNotContains('隐患排查计划', $picked);
    }

    // ---------- 问题卡里自己选的 ----------

    /** @param  array<int, string>  $in  第一期里必须有的 */
    #[DataProvider('answers')]
    public function test_only_what_the_customer_picked_himself_counts_as_named(array $steps, array $in, array $out): void
    {
        $session = $this->ready(['safety_production']);
        $question = ['key' => 'work', 'title' => '现场会发生哪些特殊作业？', 'type' => 'multiple', 'required' => false, 'options' => array_map(
            static fn (string $label, int $i): array => ['key' => 'o'.$i, 'label' => $label, 'recommended' => $i <= 4],
            ['动火作业', '受限空间作业', '高处作业', '吊装作业', '临时用电', '盲板抽堵', '断路作业'],
            range(0, 6),
        )];
        $service = $this->app->make(ClarifyService::class);
        $repo = $this->app->make(BlueprintRepository::class);
        $repo->save($session, Stage::Clarify, $repo->latest($session)->with('questions', [$question]), 'ai', 42);
        $session->forceFill(['stage' => Stage::Clarify->value])->save();
        $modules = $this->blueprint($session)->selectedModuleKeys();

        foreach ($steps as $step) {
            $step === 'adopt'
                ? $service->adoptRecommended($session->refresh(), false, 42)
                : $service->submitAnswers($session->refresh(), $modules, ['work' => $step], false, 42);
        }

        $picked = array_column($this->pickedOf($session->refresh(), $this->planOf($session)), 'name');
        $full = static fn (array $names): array => array_map(static fn (string $n): string => $n.'许可证', $names);

        $this->assertSame([], array_diff($full($in), $picked));
        $this->assertSame([], array_intersect($full($out), $picked));
        $this->assertLessThanOrEqual(15, count($picked));
    }

    public static function answers(): array
    {
        $all = ['o0', 'o1', 'o2', 'o3', 'o4'];
        $others = ['受限空间作业', '高处作业', '吊装作业', '临时用电作业'];

        return [
            '点按推荐来' => [['adopt'], ['动火作业'], $others],
            '默认勾选原样提交' => [[$all], ['动火作业'], $others],
            '只留下两项' => [[['o1', 'o2']], ['受限空间作业', '高处作业'], ['吊装作业', '临时用电作业']],
            '在默认之外多勾一项' => [[[...$all, 'o6']], ['断路作业'], $others],
            '先按推荐、再自己改' => [['adopt', ['o2', 'o4']], ['高处作业', '临时用电作业'], ['吊装作业']],
            '自己选过、追问时原样带回' => [[['o1', 'o2'], ['o1', 'o2']], ['受限空间作业', '高处作业'], ['吊装作业']],
            '自己选过、后来点了按推荐来' => [[['o1', 'o2'], 'adopt'], ['动火作业'], $others],
            '自己填的' => [[[...$all, 'custom:还有动土作业许可证要管']], ['动土作业'], $others],
        ];
    }

    public function test_option_wording_never_changes_the_scale(): void
    {
        $wish = new UserWish(['搭一套 ERP'], [], ['要完整总账与财务报表', '暂不做检验记录', '外部专家支持']);

        $this->assertNull($wish->count);
        $this->assertFalse($wish->full);
        $this->assertTrue($wish->names('外部专家支持'));
        $this->assertFalse($wish->names('检验记录'), '否定的选项不算点名');
    }

    // ---------- 预计点数 ----------

    public function test_the_outline_carries_the_estimated_points(): void
    {
        $billing = BillingFake::install();
        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => '']);
        $session = $this->ready(['safety_production']);
        $get = fn (string $path): array => $this->withHeaders(['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->getJson("/api/v1/ai/sessions/{$session->id}/{$path}")->assertOk()->json('data');

        $this->assertNull($get('outline')['outline']['estimate'], '还没有目录');

        $columns = array_map(static fn (int $i): array => ['key' => 'frm_'.$i, 'name' => '表单'.$i, 'node_type' => 'form', 'parent_key' => null], range(1, 40));
        $repo = $this->app->make(BlueprintRepository::class);
        $repo->save($session, Stage::Outline, $repo->latest($session)->with('columns', $columns), 'ai', 42);

        // 每月 200 点，做不完 40 张：只提示，目录照给
        $outline = $get('outline')['outline'];
        $this->assertSame(['points' => 240, 'remaining' => 200, 'enough' => false], $outline['estimate']);
        $this->assertCount(40, $outline['columns']);
        $this->assertEquals($outline['estimate'], $get('studio')['estimate']);

        $estimate = function (array $meter, array $extra = []) use ($billing, $session): ?array {
            $billing->company(7, ['ai_points' => $meter], [], $extra);
            Cache::flush();

            return $this->app->make(GenerationEstimate::class)->for(7, $this->blueprint($session));
        };

        $this->assertSame([300.0, true], array_values(array_slice($estimate(['limit' => 500, 'used' => 200]), 1)));
        $this->assertSame([null, true], array_values(array_slice($estimate(['limit' => -1]), 1)), '不限额');
        $this->assertSame([null, true], array_values(array_slice($estimate(['limit' => 200], ['overage_enabled' => true]), 1)), '开了余额续用');

        config(['ai_generation.estimate.points_per_form' => 7.5]);
        $this->assertSame(300, $estimate(['limit' => 200])['points']);

        // 问不到额度：当不知道，不影响看目录
        $billing->down = true;
        Cache::flush();
        $this->assertNull($get('outline')['outline']['estimate']['remaining']);
        $this->assertTrue($get('outline')['outline']['estimate']['enough']);

        // 生成过字段就不再报预计
        $done = $this->blueprint($session)->with('forms', ['frm_1' => ['fieldSchema' => [['id' => 'a']]]]);
        $this->assertNull($this->app->make(GenerationEstimate::class)->for(7, $done));
    }

    public function test_a_team_stays_within_forty_and_the_lead_has_the_most(): void
    {
        $session = $this->ready(['erp', 'safety_production', 'safety_assessment'], '把 CRM、ERP 和安全生产整合成一套，先做精简版');
        $plan = $this->planOf($session);
        $share = array_count_values(array_column($this->pickedOf($session, $plan), 'expert_id'));
        [$lead, $a, $b] = array_column(ExpertTeam::roster($session), 'expert_id');

        $this->assertLessThanOrEqual(40, array_sum($share));
        $this->assertGreaterThanOrEqual(30, array_sum($share));
        $this->assertGreaterThanOrEqual(6, $share[$a]);
        $this->assertLessThanOrEqual(10, $share[$a]);
        $this->assertGreaterThanOrEqual(6, $share[$b]);
        $this->assertLessThanOrEqual(10, $share[$b]);
        $this->assertGreaterThan(max($share[$a], $share[$b]), $share[$lead]);
        $this->assertNoMissingDependency($session, $plan);
    }

    public function test_named_forms_are_always_in_even_from_an_optional_module(): void
    {
        $named = ['重大隐患挂牌督办', '断路作业许可证', '安全生产费用投入台账', '重大危险源档案'];
        $session = $this->ready(['safety_production'], '安全生产系统，要有'.implode('、', $named).'，先做精简版');
        $picked = array_column($this->pickedOf($session, $plan = $this->planOf($session)), 'name');

        $this->assertSame([], array_diff($named, $picked));
        $this->assertContains('隐患登记台账', $picked, '点名的表单要用到的资料也得有');
        $this->assertLessThanOrEqual(15, count($picked));
        $this->assertContains('hazchem_management', array_column(array_filter($plan->modules(), static fn (array $m): bool => $m['selected']), 'key'));
    }

    public function test_a_module_the_customer_unticked_does_not_come_back(): void
    {
        $session = $this->ready(['safety_production'], '要动火作业许可证', ['special_work' => false]);

        $this->assertSame(0, $this->planOf($session)->quota('special_work'));
    }

    public function test_asking_for_everything_is_capped_at_eighty(): void
    {
        $session = $this->ready(['erp', 'safety_production', 'safety_assessment'], '三块都要完整的');
        $count = count($this->pickedOf($session, $this->planOf($session)));

        $this->assertLessThanOrEqual(80, $count);
        $this->assertGreaterThan(70, $count);
    }

    public function test_limits_come_from_the_config(): void
    {
        config(['ai_generation.outline_phase.lite' => 8]);
        $session = $this->ready(['erp']);

        $this->assertLessThanOrEqual(8, count($this->pickedOf($session, $this->planOf($session))));
    }

    // ---------- 规划目录 ----------

    public function test_the_outline_is_phased_and_the_rest_is_kept_by_module(): void
    {
        $session = $this->ready(['erp', 'safety_production'], '把 ERP 和安全生产整合成一套，先做精简版');
        $this->obedient();

        $this->outline($session);
        $blueprint = $this->blueprint($session);
        $later = OutlinePhase::later($blueprint);

        $this->assertLessThanOrEqual(40, count($blueprint->formColumns()));
        $this->assertNotEmpty($later);
        $this->assertLessThan(25, count($this->deepseek->calls), '一张都没排上的模块不该再调模型');

        $names = array_merge(...array_map(static fn (array $m): array => array_column($m['forms'], 'name'), $later));
        $this->assertContains('设备定期点检记录', $names);
        $this->assertSame([], array_intersect($names, array_column($blueprint->formColumns(), 'name')));
        $this->assertSame($later, $this->app->make(GenerationPresenter::class)->outline($blueprint)['later']);

        // 没放进来的不算缺项，否则「让专家补齐」会一口气全加回来
        $rule = new CompletenessRule($session->refresh()->knowledgePack());
        $rule->check($blueprint, new PrecheckReport);
        $this->assertSame([], array_intersect(array_column($rule->missing(), 'label'), [...$names, ...array_column($later, 'name')]));
    }

    public function test_extra_forms_from_the_model_are_moved_to_later(): void
    {
        $session = $this->ready(['safety_production'], '安全生产系统，要有应急值班表，先做精简版');
        $this->obedient(static fn (string $module): array => [$module.'多出来的甲', $module.'多出来的乙', ...($module === 'emergency_management' ? ['应急值班表'] : [])]);

        $this->outline($session);
        $blueprint = $this->blueprint($session);
        $names = array_column($blueprint->formColumns(), 'name');
        $later = array_merge(...array_map(static fn (array $m): array => array_column($m['forms'], 'name'), OutlinePhase::later($blueprint)));

        $this->assertLessThanOrEqual(16, count($names));
        $this->assertNotEmpty(array_filter($later, static fn (string $n): bool => str_contains($n, '多出来的')));

        foreach ($blueprint->columns() as $column) {
            if ($column['node_type'] === 'group') {
                $this->assertContains($column['key'], array_column($blueprint->formColumns(), 'parent_key'), '收走表单后不能留空分组');
            }
        }
    }

    public function test_two_tables_means_two_tables(): void
    {
        $session = $this->ready(['safety_production'], '只要两张表：设备台账和维修记录');
        // 计划模式真实试用 B1 起「只要两张表：A和B」认出点名的 A、B：模型照蓝本多铺的（隐患那几张）按范围裁掉
        $this->obedient(static fn (): array => ['设备台账', '维修记录']);
        $this->outline($session);

        $this->assertCount(2, $this->blueprint($session)->formColumns());
        $this->assertSame(['设备台账', '维修记录'], array_column($this->blueprint($session)->formColumns(), 'name'));
        $this->assertStringContainsString('一共要 2 张表单', $this->deepseek->calls[0]['messages'][1]['content']);
    }

    public function test_generic_mode_is_limited_but_the_wizard_is_not(): void
    {
        $columns = [['key' => 'grp_a', 'name' => '业务', 'node_type' => 'group', 'parent_key' => null]];

        foreach (range(1, 20) as $i) {
            $columns[] = ['key' => 'frm_'.$i, 'name' => '业务单'.$i, 'node_type' => 'form', 'parent_key' => 'grp_a', 'module' => 'a'];
        }

        foreach ([[SessionMode::Studio, 15], [SessionMode::Wizard, 20]] as [$mode, $expected]) {
            $session = $this->app->make(SessionService::class)->create(7, 42, '管业务', $mode);
            $this->readyForOutline($session, [['key' => 'a', 'name' => '业务', 'selected' => true]]);
            $this->deepseek->calls = [];
            $this->deepseek->pushJson(['columns' => $columns, 'later' => [['module' => 'a', 'name' => '业务周报'], ['module' => ['x'], 'name' => ['坏值'], 'purpose' => []]]]);
            $this->outline($session);

            $blueprint = $this->blueprint($session);
            $prompt = $this->deepseek->calls[0]['messages'][1]['content'];
            $this->assertCount($expected, $blueprint->formColumns());
            $this->assertSame($mode === SessionMode::Studio, str_contains($prompt, '第一期'));
            $this->assertSame($mode === SessionMode::Studio ? 6 : 0, count(OutlinePhase::later($blueprint)[0]['forms'] ?? []));
        }
    }

    public function test_an_outline_made_before_is_left_alone(): void
    {
        $session = $this->ready(['safety_production']);
        $columns = [['key' => 'grp_a', 'name' => '安全', 'node_type' => 'group', 'parent_key' => null]];

        foreach (range(1, 50) as $i) {
            $columns[] = ['key' => 'frm_'.$i, 'name' => '表单'.$i, 'node_type' => 'form', 'parent_key' => 'grp_a', 'module' => 'risk_control'];
        }

        $all = $this->blueprint($session)->modules();
        $this->readyForOutline($session, array_values(array_filter($all, static fn (array $m): bool => $m['key'] === 'risk_control')));
        $blueprint = $this->blueprint($session)->with('columns', $columns);
        $this->assertSame([], OutlinePhase::later($blueprint));
        $this->assertSame('', OutlinePhase::sentence($blueprint));

        // 手工改目录也不裁
        $this->app->make(OutlineService::class)->updateColumns($session->refresh(), $columns, null, false, 42);
        $this->assertCount(50, $this->blueprint($session)->formColumns());
    }

    public function test_editing_a_phased_outline_does_not_demand_the_postponed_modules(): void
    {
        $session = $this->ready(['safety_production']);
        $this->obedient();
        $this->outline($session);
        $blueprint = $this->blueprint($session);

        $record = $this->app->make(OutlineService::class)->updateColumns($session->refresh(), $blueprint->columns(), null, false, 42);

        $this->assertNotNull($record);
        $this->assertNotEmpty(OutlinePhase::later($this->blueprint($session)));
    }

    // ---------- 告诉客户、以后再加 ----------

    public function test_the_reply_says_what_can_be_added(): void
    {
        $session = $this->ready(['erp']);
        $this->obedient();
        $stream = TurnStream::begin($session, 'outline');
        RunOutlineJob::planOutline($stream, $session, $this->app->make(OutlineService::class));

        $blueprint = $this->blueprint($session);
        $said = $session->messages()->where('role', 'assistant')->orWhere(fn ($q) => $q->where('session_id', $session->id)->where('content', 'like', '%核心表单%'))->pluck('content')->implode("\n");

        $this->assertMatchesRegularExpression('/先搭了 '.count($blueprint->formColumns()).' 张核心表单，还有「.+」等 \d+ 项可以继续加，直接告诉我就行。/u', $said);
    }

    public function test_adding_a_postponed_form_in_chat_uses_the_expert_material(): void
    {
        $session = $this->ready(['safety_production']);
        $this->obedient();
        $this->outline($session);
        $blueprint = $this->blueprint($session);

        $text = ExpertTeam::chatKnowledge($session->refresh(), '把设备巡检加上');
        $this->assertStringContainsString('可以继续加的内容', $text);
        $this->assertStringContainsString('设备定期点检记录', $text);
        $this->assertLessThan(mb_strpos($text, '目标责任与制度：'), mb_strpos($text, '设备设施与检维修：'), '说到的排前面');
        $this->assertSame('', ExpertTeam::teamKnowledge($session, '把名称改成标题'));

        // 加进来之后：字段照专家资料来，清单里自动少一项
        $before = OutlinePhase::later($blueprint);
        $columns = [...$blueprint->columns(), ['key' => 'frm_new_1', 'name' => '设备定期点检记录', 'node_type' => 'form', 'parent_key' => null]];
        $after = $blueprint->with('columns', $columns);

        $this->assertTrue(OutlinePhase::postponed($blueprint, '设备定期点检记录'));
        $this->assertFalse(OutlinePhase::postponed($after, '设备定期点检记录'));
        $this->assertNotSame($before, OutlinePhase::later($after));
        $this->assertNotEmpty(ExpertTeam::forForm($session, 'frm_new_1', $after)['baseline_fields']);
    }

    public function test_a_chat_edit_really_adds_the_postponed_form(): void
    {
        $session = $this->ready(['safety_production']);
        $this->obedient();
        $this->outline($session);
        $count = count($this->blueprint($session)->formColumns());

        $prompts = [];
        $this->deepseek->respondWith(static function (array $messages) use (&$prompts): array {
            $prompts[] = $messages[1]['content'];

            return ['reply' => '已加上设备巡检。', 'ops' => [['op' => 'add_form', 'key' => 'frm_check', 'name' => '设备定期点检记录', 'nodeType' => 'form', 'parentKey' => 'grp_equipment_maintenance']]];
        });
        $this->app->make(ModifyService::class)->modify($session->refresh(), '把设备巡检加上', [], 42);

        $blueprint = $this->blueprint($session);
        $this->assertStringContainsString('设备定期点检记录', $prompts[0]);
        $this->assertCount($count + 1, $blueprint->formColumns(), '加一张就是一张，不重新裁');
        $this->assertFalse(OutlinePhase::postponed($blueprint, '设备定期点检记录'));
        $this->assertNotEmpty(OutlinePhase::later($blueprint));
    }

    public function test_a_link_to_a_postponed_form_becomes_text(): void
    {
        $session = $this->ready(['safety_production']);
        $field = ['id' => 'f1', 'code' => 'contractor', 'label' => '施工单位', 'type' => 'select_data', 'required' => true, 'specialSettings' => ['__targetFormKey' => 'frm_contractor']];
        $data = [
            'columns' => [['key' => 'frm_job', 'name' => '检维修作业单', 'node_type' => 'form', 'parent_key' => null]],
            'forms' => ['frm_job' => ['fieldSchema' => [$field]]],
            'later' => [['module' => 'c', 'name' => '相关方管理', 'forms' => [['name' => '相关方档案', 'node_type' => 'form', 'purpose' => '', 'needs' => []]]]],
        ];
        $repo = $this->app->make(BlueprintRepository::class);
        $repo->confirm($repo->save($session, Stage::Fields, $repo->latest($session)->withMerge($data), 'human', 42));
        $session->forceFill(['stage' => Stage::Relations->value])->save();

        $this->app->make(RelationsService::class)->resolve($session->refresh());
        $result = $this->blueprint($session);

        $this->assertSame('input_text', $result->fields('frm_job')[0]['type']);
        $this->assertTrue($result->fields('frm_job')[0]['required']);
        $this->assertArrayNotHasKey('__targetFormKey', $result->fields('frm_job')[0]['specialSettings']);
        $this->assertSame([], $result->get('relations'));
    }

    // ---------- 规模三档（product/45） ----------

    /** @param array{0: ?int, 1: string, 2: ?string} $expected  张数、张数的意思、规模档 */
    #[DataProvider('scales')]
    public function test_the_scale_is_read_from_the_customers_words(string $said, array $expected): void
    {
        $wish = new UserWish([$said]);

        $this->assertSame($expected, [$wish->count, $wish->countMode, $wish->size], $said);
    }

    public static function scales(): array
    {
        return [
            // 改造前开发服会话 9/11/12/13/15 和今天会话 39 的原话：都是「一套系统」
            '会话 9' => ['帮我搭建一套安全生产管理系统', [null, '', 'standard']],
            '会话 11' => ['帮我做一个安全生产管理系统', [null, '', 'standard']],
            '会话 12' => ['做一个安全生产管理系统', [null, '', 'standard']],
            '会话 13' => ['帮我做一款安全生产管理系统', [null, '', 'standard']],
            '会话 15 / 39' => ['帮我生成一个安全生产管理系统', [null, '', 'standard']],
            '用户原话' => ['不要只搭建核心表单，比如说，大项目，40张表单左右，甚至起步', [40, 'floor', 'standard']],
            '起步' => ['做一套 ERP，40 张表起步', [40, 'floor', 'standard']],
            '至少' => ['安全管理平台，至少 50 张表单', [50, 'floor', 'standard']],
            '多' => ['仓库系统要二十多张表单', [20, 'floor', 'standard']],
            '最多' => ['安全生产系统，最多 30 张表', [30, 'cap', 'standard']],
            '以内' => ['30 张表单以内的进销存系统', [30, 'cap', 'standard']],
            '就要' => ['就要 12 张表', [12, 'exact', null]],
            '一共' => ['一共 5 张表单', [5, 'exact', null]],
            '完整' => ['要一套完整的安全生产管理系统', [null, '', 'full']],
            '精简' => ['安全生产系统，先做精简版', [null, '', 'lite']],
            '小工具' => ['做个消防巡检打卡的小工具', [null, '', 'lite']],
            '一个台账' => ['帮我做一个台账', [null, '', 'lite']],
            '看不出来' => ['管一下设备', [null, '', null]],
        ];
    }

    public function test_a_system_is_built_by_the_whole_industry_baseline(): void
    {
        $session = $this->ready(['safety_production'], '帮我生成一个安全生产管理系统');
        $plan = $this->planOf($session);
        $picked = $this->pickedOf($session, $plan);

        $this->assertSame('standard', $plan->size);
        $this->assertSame(60, $plan->limit, '勾上的 12 个模块蓝本 61 张，夹在 40~60');
        $this->assertCount(60, $picked);
        $this->assertTrue($plan->broad());
        $this->assertFalse($plan->counted());
        $this->assertNoMissingDependency($session, $plan);

        foreach (array_filter($plan->modules(), static fn (array $m): bool => $m['selected']) as $module) {
            $this->assertGreaterThan(0, $plan->quota($module['key']), '标准档不能有整块模块消失：'.$module['name']);
        }

        // 完整档：默认没勾的可选模块（危险化学品管理）也建
        $full = $this->planOf($this->ready(['safety_production'], '要一套完整的安全生产管理系统'));
        $this->assertSame('full', $full->size);
        $this->assertCount(66, $this->pickedOf($session, $full));
        $this->assertGreaterThan(0, $full->quota('hazchem_management'));
    }

    public function test_a_number_with_floor_or_cap_is_not_a_hard_count(): void
    {
        $floor = $this->planOf($this->ready(['safety_production'], '大项目，40张表单左右，甚至起步'));
        $this->assertSame([60, false], [$floor->limit, $floor->counted()], '「40 张起步」至少 40，蓝本更多照蓝本补');
        $this->assertSame(['floor', 40], $floor->bound());

        $cap = $this->planOf($this->ready(['safety_production'], '安全生产管理系统，最多 30 张表'));
        $this->assertSame(30, $cap->limit);
        $this->assertFalse($cap->counted());

        $exact = $this->planOf($this->ready(['safety_production'], '安全生产管理系统，就要 12 张表'));
        $this->assertSame([12, true], [$exact->limit, $exact->counted()]);

        $this->assertSame(40, OutlinePhase::limitFor(new UserWish(['做一套进销存系统']), false, 0, 'standard'), '没有专家资料时标准档取 40');
        $this->assertSame(80, OutlinePhase::limitFor(new UserWish(['要 100 张表起步']), false, 61, 'standard'), '再多也封顶 80');
    }

    public function test_a_team_system_stays_within_sixty(): void
    {
        $session = $this->ready(['erp', 'safety_production', 'safety_assessment'], '把 CRM、ERP 和安全生产整合成一套');
        $plan = $this->planOf($session);
        $share = array_count_values(array_column($this->pickedOf($session, $plan), 'expert_id'));
        [$lead, $a, $b] = array_column(ExpertTeam::roster($session), 'expert_id');

        $this->assertSame('standard', $plan->size);
        $this->assertLessThanOrEqual(60, array_sum($share));
        $this->assertGreaterThanOrEqual(45, array_sum($share));
        $this->assertGreaterThanOrEqual(8, $share[$a]);
        $this->assertLessThanOrEqual(14, $share[$a]);
        $this->assertGreaterThanOrEqual(8, $share[$b]);
        $this->assertLessThanOrEqual(14, $share[$b]);
        $this->assertGreaterThan(max($share[$a], $share[$b]), $share[$lead]);
        $this->assertNoMissingDependency($session, $plan);
    }

    /**
     * 改造前开发服会话 9/11/12/13/15 和今天会话 39 的同一句话（夹具从开发服只读导出：原话、勾选的模块、当时出了几张）。
     * 用听话的假模型跑一遍目录：改造前 60~78 张，改造后掉到 15 张；现在要回到 45 张以上、模块一个不少。
     */
    public function test_the_same_sentence_as_before_the_rework_gives_a_full_system_again(): void
    {
        $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/scale/safety-sessions.json')), true);

        foreach ($fixture['sessions'] as $case) {
            $session = $this->ready(['safety_production'], $case['intent'], array_fill_keys($case['unselected'], false) + array_fill_keys($case['selected'], true));
            $this->deepseek->calls = [];
            $this->obedient();
            $this->outline($session);

            $blueprint = $this->blueprint($session);
            $forms = $blueprint->formColumns();
            $label = '会话 '.$case['id'].'「'.$case['intent'].'」（改造前 '.$case['forms_before'].' 张）';

            $this->assertGreaterThanOrEqual(45, count($forms), $label);
            $this->assertLessThanOrEqual(60, count($forms), $label);
            $this->assertCount(count($case['selected']), array_unique(array_column($forms, 'module')), $label.'：勾上的模块一个不少');
            $this->assertSame('standard', $blueprint->get('outline_scale.size'), $label);
            $this->assertCount(count($case['selected']), $this->deepseek->calls, $label.'：一个模块一次调用');
            $this->assertStringContainsString('行业蓝本给出的表单清单。这些是**必须有**的', $this->deepseek->calls[0]['messages'][1]['content']);
            $this->assertStringContainsString('一个模块通常要 3~8 张表单', $this->deepseek->calls[0]['messages'][0]['content']);

            $scale = $this->app->make(GenerationPresenter::class)->outline($blueprint, $session->refresh())['scale'];
            $this->assertSame(['lite', 'standard', 'full'], array_column($scale['options'], 'size'));
            $standard = $scale['options'][1];
            $this->assertSame(count($forms), $standard['forms']);
            $this->assertGreaterThanOrEqual(70, $standard['pages'], $label.'：表单 + 看板 + 统计页');
            $this->assertSame(15, $scale['options'][0]['forms']);
            $this->assertGreaterThanOrEqual(count($forms), $scale['options'][2]['forms']);
            $this->assertMatchesRegularExpression('/^按(?:安全生产|行业)的完整体系搭了 \d+ 张表单，生成后连同看板和统计页约 \d+ 个页面。/u', OutlinePhase::sentence($blueprint));
        }
    }

    public function test_choosing_another_size_on_the_card_replans_only_the_outline(): void
    {
        $session = $this->ready(['safety_production'], '帮我生成一个安全生产管理系统');
        $this->obedient();
        $this->outline($session);
        $this->assertGreaterThanOrEqual(45, count($this->blueprint($session)->formColumns()));

        $this->deepseek->calls = [];
        $this->app->make(OutlineService::class)->generate($session->refresh(), 'lite');
        $blueprint = $this->blueprint($session);

        $this->assertLessThanOrEqual(15, count($blueprint->formColumns()));
        $this->assertSame(['size' => 'lite', 'chosen' => 'lite'], array_intersect_key($blueprint->get('outline_scale'), ['size' => 1, 'chosen' => 1]));
        $this->assertNotEmpty(OutlinePhase::later($blueprint));
        $this->assertLessThan(13, count($this->deepseek->calls), '只花目录这一段，排不上的模块不调模型');

        // 选过的档记在蓝图上，再规划一次（例如对话里说「重新排一下」）照旧
        $this->outline($session);
        $this->assertSame('lite', $this->blueprint($session)->get('outline_scale.size'));
    }

    public function test_short_balance_plans_the_lite_size_and_says_why(): void
    {
        $billing = BillingFake::install();
        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => '']);
        $billing->company(7, ['ai_points' => ['limit' => 200, 'used' => 0]]);
        $session = $this->ready(['safety_production'], '帮我生成一个安全生产管理系统');
        $this->obedient();
        $this->outline($session);

        $blueprint = $this->blueprint($session);
        $this->assertLessThanOrEqual(15, count($blueprint->formColumns()));
        $this->assertSame('lite', $blueprint->get('outline_scale.size'));
        $this->assertNull($blueprint->get('outline_scale.chosen'));
        $this->assertStringContainsString('本月还剩 200 点', (string) $blueprint->get('outline_scale.reason'));
        $this->assertStringStartsWith('本月还剩 200 点', OutlinePhase::sentence($blueprint));

        $scale = $this->app->make(GenerationPresenter::class)->outline($blueprint, $session->refresh())['scale'];
        $this->assertSame('lite', $scale['current']);
        $this->assertFalse($scale['options'][1]['enough']);
        $this->assertTrue($scale['options'][0]['enough']);
    }

    public function test_generic_mode_builds_a_system_module_by_module(): void
    {
        $session = $this->app->make(SessionService::class)->create(7, 42, '帮我做一套进销存管理系统', SessionMode::Studio);
        $modules = array_map(static fn (int $i): array => ['key' => 'm'.$i, 'name' => '业务'.$i, 'description' => '业务'.$i.'的说明', 'recommended' => true, 'selected' => true], range(1, 10));
        $this->readyForOutline($session, $modules);
        $this->deepseek->respondWith(static function (array $messages): array {
            preg_match('/本轮要铺的模块：(.+)（key=([a-z0-9_]+)）/u', $messages[1]['content'], $m);
            preg_match('/这个模块建 (\d+) 张左右/u', $messages[1]['content'], $n);
            $columns = [['key' => 'grp_'.$m[2], 'name' => $m[1], 'node_type' => 'group', 'parent_key' => null]];

            foreach (range(1, (int) ($n[1] ?? 1) + 1) as $i) {
                $columns[] = ['key' => "frm_{$m[2]}_{$i}", 'name' => $m[1].'单'.$i, 'node_type' => 'form', 'parent_key' => 'grp_'.$m[2], 'module' => $m[2]];
            }

            return ['columns' => $columns];
        });
        $this->outline($session);

        $blueprint = $this->blueprint($session);
        $this->assertCount(10, $this->deepseek->calls, '通用模式按体系建时也一个模块一次调用，防截断');
        $this->assertStringContainsString('一个模块通常要 3~8 张表单', $this->deepseek->calls[0]['messages'][0]['content']);
        $this->assertSame(40, count($blueprint->formColumns()));
        $this->assertCount(10, array_unique(array_column($blueprint->formColumns(), 'module')));
        $this->assertNotEmpty(OutlinePhase::later($blueprint), '模型多给的进「可以继续加」');
    }

    public function test_a_chemical_plant_ticks_the_hazchem_module(): void
    {
        $modules = [['key' => 'risk', 'name' => '风险分级管控', 'recommended' => true, 'selected' => true], ['key' => 'hazchem', 'name' => '危险化学品管理', 'recommended' => false, 'selected' => false]];

        $this->assertTrue(ClarifyService::tickIndustry($modules, '我是一家化工厂，要一套安全生产管理系统')[1]['selected']);
        $this->assertTrue(ClarifyService::tickIndustry($modules, '危化品仓库的安全管理')[1]['recommended']);
        $this->assertFalse(ClarifyService::tickIndustry($modules, '机械加工厂的安全生产管理系统')[1]['selected']);
        $this->assertFalse(ClarifyService::tickIndustry($modules, '我们不涉及危化品，要一套安全生产系统')[1]['selected']);
    }

    // ---------- 计划模式复测 N7：追问卡跟着客户点名的走 ----------

    public function test_the_clarify_card_ticks_every_table_the_customer_named(): void
    {
        $intent = '我们是连锁餐饮，要一个门店巡检整改的系统，就三张表：门店档案（门店名称、店长、地址）；巡检单（督导填：店名手打、巡检日期、检查项目明细、整改期限、备注、现场照片）；整改单（选对应的巡检单，自动带出店名和巡检备注，店长填整改情况、整改照片）。不要别的表，不要审批流程，其他都按你推荐的来，直接弄。';
        $modules = [
            ['key' => 'store', 'name' => '门店档案', 'recommended' => true, 'selected' => true],
            ['key' => 'inspect', 'name' => '巡检单', 'recommended' => false, 'selected' => false],
            ['key' => 'rectify', 'name' => '整改单', 'recommended' => false, 'selected' => false],
            ['key' => 'check_items', 'name' => '检查项清单', 'recommended' => true, 'selected' => true],
        ];

        $named = ClarifyService::onlyWhatTheyNamed($modules, $intent);
        $this->assertSame([true, true, true, false], array_column($named, 'selected'));
        $applied = \App\Domain\Requirements\ScopeLimits::fromSayings([$intent])->applyToModules($modules);
        $this->assertSame([true, true, true, false], array_column($applied, 'selected'));
        $this->assertSame([true, true, true, false], array_column($applied, 'recommended'));
    }

    public function test_recommended_answers_follow_what_the_customer_already_said(): void
    {
        $said = '巡检单（督导填：店名手打、巡检日期、整改期限）；整改单（选对应的巡检单，自动带出店名）';
        $question = static fn (string $title, array $labels, int $recommended): array => ['key' => 'q', 'title' => $title, 'type' => 'single', 'options' => array_map(
            static fn (string $label, int $i): array => ['key' => 'o'.$i, 'label' => $label, 'recommended' => $i === $recommended],
            $labels,
            array_keys($labels),
        )];

        $out = ClarifyService::alignWithWords([
            $question('巡检单上的店名是手打还是从门店档案里选？', ['从门店档案里选', '督导手打店名'], 0),
            $question('整改期限怎么定？', ['按问题等级自动算', '督导手填'], 0),
            $question('巡检多久一次？', ['每周一次', '每月一次'], 1),
        ], $said);

        $this->assertSame([false, true], array_column($out[0]['options'], 'recommended'), '客户说了店名手打');
        $this->assertSame([true, false], array_column($out[1]['options'], 'recommended'), '没说怎么定的照模型推荐');
        $this->assertSame([false, true], array_column($out[2]['options'], 'recommended'));

        $this->assertSame([true, false], array_column(ClarifyService::alignWithWords([$question('盘点频率', ['按月盘点', '按季盘点'], 1)], '仓库每个月底按月盘点一次')[0]['options'], 'recommended'), '选项原文就在原话里');
    }

    // ---------- 帮手 ----------

    /**
     * 停在目录阶段的工作台会话，蓝本里的非可选模块全勾上。
     *
     * @param  array<int, string>  $codes  第一个是主专家
     * @param  array<string, bool>  $selected
     */
    private function ready(array $codes, string $intent = self::LITE, array $selected = []): AiGenSession
    {
        $experts = array_map(function (string $code): AiExpert {
            $expert = AiExpert::query()->create(['company_id' => null, 'code' => $code, 'name' => $code.' 专家', 'persona' => 'x', 'status' => 'active']);
            $expert->packs()->create(['version' => 1, 'is_current' => true, 'pack_json' => json_decode((string) file_get_contents(resource_path("experts/{$code}.json")), true)]);

            return $expert;
        }, $codes);

        $session = $this->app->make(SessionService::class)->create(7, 42, $intent, SessionMode::Studio);
        $lead = array_shift($experts);
        $session->update(['expert_id' => $lead->id, 'expert_pack_version' => 1, 'routing_json' => ['team' => [
            'lead' => ['expert_id' => $lead->id, 'name' => $lead->name, 'version' => 1],
            'members' => array_map(static fn (AiExpert $m): array => ['expert_id' => $m->id, 'name' => $m->name, 'version' => 1, 'scope' => '', 'reason' => ''], $experts),
        ]]]);
        $session->refresh();

        $this->readyForOutline($session, array_map(static fn (array $m): array => [
            'key' => $m['key'], 'name' => $m['name'], 'expert_id' => $m['expert_id'] ?? $lead->id,
            'recommended' => $m['priority'] !== 'optional', 'selected' => $selected[$m['key']] ?? $m['priority'] !== 'optional',
        ], ExpertTeam::clarifyPack($session)->modules()));

        return $session->refresh();
    }

    private function readyForOutline(AiGenSession $session, array $modules): void
    {
        $repo = $this->app->make(BlueprintRepository::class);
        $repo->confirm($repo->save($session, Stage::Clarify, $repo->latest($session)->with('modules', $modules)->with('app', ['name' => '一体化管理']), 'human', 42));
        $session->forceFill(['stage' => Stage::Outline->value])->save();
    }

    private function planOf(AiGenSession $session): OutlinePhase
    {
        $blueprint = $this->blueprint($session);

        return OutlinePhase::plan($session, $blueprint, ExpertTeam::pack($session, $blueprint));
    }

    /** @return array<int, array<string, mixed>> */
    private function pickedOf(AiGenSession $session, OutlinePhase $plan): array
    {
        $lead = ExpertTeam::lead($session)['expert_id'];

        return array_merge(...array_map(
            static fn (array $m): array => array_map(static fn (array $f): array => $f + ['expert_id' => $lead], $plan->forms($m['key'])),
            ExpertTeam::pack($session)->modules(),
        ));
    }

    /** 关联字段指得到的资料表都在第一期里 */
    private function assertNoMissingDependency(AiGenSession $session, OutlinePhase $plan): void
    {
        $picked = $this->pickedOf($session, $plan);
        $bases = array_map(static fn (array $f): string => FormConcept::base($f['name']), $picked);
        $all = array_map(static fn (array $f): string => FormConcept::base($f['name']), ExpertTeam::pack($session)->forms());

        foreach ($picked as $form) {
            foreach ($form['fields'] ?? [] as $field) {
                $core = (string) preg_replace('/^(?:对应|所属|关联)/u', '', (string) $field['label']);

                if ($field['type'] === 'select_data' && in_array($core, $all, true)) {
                    $this->assertContains($core, $bases, $form['name'].' 要关联的「'.$core.'」没在第一期里');
                }
            }
        }
    }

    /** 听话的模型：清单给什么就出什么；参考清单时也照出。$extra 用来模拟它多给 */
    private function obedient(?callable $extra = null): void
    {
        $this->deepseek->respondWith(static function (array $messages) use ($extra): array {
            $user = $messages[1]['content'];
            preg_match('/本轮要铺的模块：(.+)（key=([a-z0-9_]+)）/u', $user, $m);
            $baseline = preg_match('/(?:不要再加别的|听客户的）|在此基础上补充)：\n((?:- .+\n?)+)/u', $user, $b) === 1 ? $b[1] : '';
            preg_match_all('/^- (.+?)（(form|flow_form)/mu', $baseline, $forms, PREG_SET_ORDER);
            $rows = array_map(static fn (array $f): array => [$f[1], $f[2]], $forms);

            foreach ($extra === null ? [] : $extra($m[2]) as $name) {
                $rows[] = [$name, 'form'];
            }

            $columns = [['key' => 'grp_'.$m[2], 'name' => $m[1], 'node_type' => 'group', 'parent_key' => null]];

            foreach ($rows as $i => [$name, $type]) {
                $columns[] = ['key' => "frm_{$m[2]}_{$i}", 'name' => $name, 'node_type' => $type, 'parent_key' => 'grp_'.$m[2], 'module' => $m[2]];
            }

            return ['columns' => $columns];
        });
    }

    private function outline(AiGenSession $session): void
    {
        $this->app->make(OutlineService::class)->generate($session->refresh());
    }

    private function blueprint(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session->refresh());
    }
}
