<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\GenericDataFlows;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PlatformFormula;
use App\Domain\Generation\Artifacts\ReportInference;
use App\Domain\Generation\Artifacts\ReportSpec;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\DataQuestion;
use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\DemoData\DemoDataPlan;
use App\Domain\Generation\DemoData\DemoDataShaper;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Modify\Ops\ReportIntent;
use DateTimeImmutable;
use Tests\TestCase;

/**
 * W2：统计报表和数据变聪明。
 * 用会话 42（化工厂安全，60 张表）发布时的真实蓝图（tests/Fixtures/dashboard/session42-blueprint574.json，只读导出），
 * 假模型的输入是用户的 4 句原话：以前这 4 条同意后都被说成「这条同意后也不会生效（没有对应的改动）」。
 */
class W2ReportsTest extends TestCase
{
    private const SAID = [
        'hazard_level_monthly' => '隐患统计按等级和部门都看得到',
        'cert_expiry_alert' => '证书到期预警按作业类别分开看',
        'incident_monthly_stats' => '事故统计把等级和损失一起算进去',
        'training_coverage_stats' => '培训统计按部门和类型分开看',
    ];

    // =====================================================================
    // 用户的 4 句话：真的改到报表上，方案对账不再说「不会生效」
    // =====================================================================

    public function test_hazard_report_gets_level_and_department(): void
    {
        [$after, $flow] = $this->applyOne(['op' => 'set_report', 'flowCode' => 'hazard_level_monthly', 'say' => self::SAID['hazard_level_monthly']], 'hazard_level_monthly');
        $d = ReportSpec::describe($flow);

        $this->assertContains('隐患等级', $d['dimensions']);
        $this->assertContains('整改责任部门', $d['dimensions']);
        // 原来的口径（隐患数、已闭环数）保留
        $this->assertContains('隐患数', $d['measures']);
        $this->assertContains('已闭环数', $d['measures']);
        $this->assertSame('frm_hazard_ledger', $flow['__columnKey']);
        $this->assertContains('owner_dept', $flow['data']['nodes'][0]['config']['select_field_codes']);
        $this->assertIsArray($flow['params']['definition']);
    }

    public function test_cert_alert_by_category_adds_a_grouped_companion_and_keeps_the_list(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [['op' => 'set_report', 'flowCode' => 'cert_expiry_alert', 'say' => self::SAID['cert_expiry_alert']]]);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $after = $r['blueprint'];

        // 清单原样
        $old = $this->flow($before, 'cert_expiry_alert');
        $this->assertEquals($old, $this->flow($after, 'cert_expiry_alert'));

        $added = array_values(array_filter($after->dataFlows(), static fn (array $f): bool => ReportSpec::isCustom((string) $f['pattern_code'])));
        $this->assertCount(1, $added);
        $d = ReportSpec::describe($added[0]);
        $this->assertSame(['作业类别'], $d['dimensions']);
        $this->assertContains('已过期数', $d['measures']);
        $this->assertCount(2, $d['measures']);
        $this->assertSame('report', $added[0]['kind']);
        $this->assertStringContainsString('作业类别', $added[0]['name']);

        // 剩余天数不再用平台没有的 DATEDIFF / TODAY
        $json = json_encode($added[0]['data'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('DATEDIFF', $json);
        $this->assertStringNotContainsString('TODAY', $json);
    }

    public function test_incident_report_adds_level_and_keeps_loss(): void
    {
        [, $flow] = $this->applyOne(['op' => 'set_report', 'flowCode' => 'incident_monthly_stats', 'say' => self::SAID['incident_monthly_stats']], 'incident_monthly_stats');
        $d = ReportSpec::describe($flow);

        $this->assertContains('事故等级', $d['dimensions']);
        $this->assertContains('事件类型', $d['dimensions']);
        $this->assertContains('直接损失合计', $d['measures']);
        $this->assertContains('事件起数', $d['measures']);
    }

    public function test_training_report_by_department_adds_a_department_field_honestly(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [['op' => 'set_report', 'flowCode' => 'training_coverage_stats', 'say' => self::SAID['training_coverage_stats']]]);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $after = $r['blueprint'];

        $dept = array_values(array_filter($after->fields('frm_safety_training_record'), static fn (array $f): bool => ($f['parentId'] ?? null) === null && $f['type'] === 'department_picker'));
        $this->assertCount(1, $dept, '培训记录主表上原来没有部门（只在参培人员明细里），要先加一项');
        $this->assertFalse((bool) ($dept[0]['required'] ?? false));

        $d = ReportSpec::describe($this->flow($after, 'training_coverage_stats'));
        $this->assertContains((string) $dept[0]['label'], $d['dimensions']);
        $this->assertContains('培训类型', $d['dimensions']);

        $notes = implode("\n", array_column($r['notes'] ?? [], 'message'));
        $this->assertStringContainsString('以前的记录这一项是空的', $notes.json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_four_sentences_are_no_longer_reported_as_without_effect(): void
    {
        $before = $this->fixture();
        $ops = [];
        $items = [];

        foreach (self::SAID as $code => $said) {
            $ops[] = ['op' => 'set_report', 'flowCode' => $code, 'say' => $said];
            $items[] = ['title' => $said, 'detail' => ''];
        }

        $r = $this->patcher()->apply($before, $ops);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $after = $r['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        foreach (self::SAID as $said) {
            $this->assertTrue(ExecutionReport::covered($said, $diff, $after), '应算做到了：'.$said);
        }

        $report = ExecutionReport::build($before, $after, $diff, implode('；', self::SAID), $items);
        $this->assertSame([], array_values(array_filter($report['audit']['unmet'], static fn (string $l): bool => str_contains($l, '没有对应的改动'))));
    }

    public function test_report_item_is_not_covered_by_an_unrelated_report_change(): void
    {
        $before = $this->fixture();
        $after = $this->patcher()->apply($before, [['op' => 'set_report', 'flowCode' => 'hazard_level_monthly', 'say' => self::SAID['hazard_level_monthly']]])['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        $this->assertFalse(ExecutionReport::covered('培训统计按部门和类型分开看', $diff, $after));
    }

    public function test_report_is_found_without_flow_code(): void
    {
        [, $flow] = $this->applyOne(['op' => 'set_report', 'say' => self::SAID['hazard_level_monthly']], 'hazard_level_monthly');

        $this->assertContains('整改责任部门', ReportSpec::describe($flow)['dimensions']);
    }

    public function test_new_report_with_sum_duration_ratio_and_top_n(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [[
            'op' => 'set_report', 'formKey' => 'frm_hazard_ledger',
            'say' => '按部门看隐患数、整改投入合计和平均整改用时，算超期率，前10名',
        ]]);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));

        $added = array_values(array_filter($r['blueprint']->dataFlows(), static fn (array $f): bool => ReportSpec::isCustom((string) $f['pattern_code'])));
        $this->assertCount(1, $added, '给了 formKey、说的是新统计：新建一张，不去改「隐患整改超期预警」');
        $d = ReportSpec::describe($added[0]);
        $this->assertSame(['整改责任部门'], $d['dimensions']);
        $this->assertContains('超期率', $d['measures']);
        $this->assertTrue((bool) array_filter($d['measures'], static fn (string $m): bool => str_contains($m, '合计')));
        $this->assertTrue((bool) array_filter($d['measures'], static fn (string $m): bool => str_contains($m, '用时')));
        $this->assertSame(['sort' => 'desc', 'limit' => 10], array_intersect_key(ReportSpec::viewOf($added[0]), ['sort' => 1, 'limit' => 1]));

        $this->assertTrue(DataFlowBuilder::validate($added[0]['data'], 'x')->passed());
    }

    public function test_add_a_new_report_without_form_key(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [['op' => 'set_report', 'say' => '加一张按部门统计隐患数的报表']]);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));

        $added = array_values(array_filter($r['blueprint']->dataFlows(), static fn (array $f): bool => ReportSpec::isCustom((string) $f['pattern_code'])));
        $this->assertCount(1, $added);
        $this->assertSame('frm_hazard_ledger', $added[0]['__columnKey']);
        $this->assertSame(['整改责任部门'], ReportSpec::describe($added[0])['dimensions']);
        // 原有的报表一张没动
        $this->assertEquals($before->dataFlows(), array_values(array_filter($r['blueprint']->dataFlows(), static fn (array $f): bool => ! ReportSpec::isCustom((string) $f['pattern_code']))));
    }

    public function test_alert_window_is_changed_in_place(): void
    {
        [, $flow] = $this->applyOne(['op' => 'set_report', 'flowCode' => 'cert_expiry_alert', 'say' => '证书到期预警改成提前30天'], 'cert_expiry_alert');
        $json = json_encode($flow['data'], JSON_UNESCAPED_UNICODE);

        $this->assertSame('alert', $flow['kind']);
        $this->assertMatchesRegularExpression('/"value":"30"/', $json);
        $this->assertStringNotContainsString('"value":"60"', $json);
        $this->assertStringNotContainsString('DATEDIFF', $json);
    }

    public function test_quarter_grain_and_filter(): void
    {
        [, $flow] = $this->applyOne(['op' => 'set_report', 'flowCode' => 'hazard_level_monthly', 'say' => '隐患统计改成按季度看，只看重大隐患'], 'hazard_level_monthly');
        $json = json_encode($flow['data'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString("'-Q'", $json);
        $this->assertStringContainsString('重大隐患', $json);
        $this->assertNotEmpty(ReportSpec::describe($flow)['filters']);
    }

    public function test_numeric_measure_on_text_field_is_refused_not_faked(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [[
            'op' => 'set_report', 'formKey' => 'frm_hazard_ledger', 'name' => '隐患描述合计',
            'dimensions' => [['field' => 'owner_dept']], 'measures' => [['func' => 'sum', 'field' => 'hazard_level']],
        ]]);
        $text = json_encode($r, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('不是数字', $text);
    }

    public function test_unknown_report_target_is_rejected_with_a_hint(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [['op' => 'set_report', 'say' => '加个统计']]);

        $this->assertFalse($r['validation']->passed());
        $this->assertMatchesRegularExpression('/flowCode|dimensions/', json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_set_report_is_registered_and_documented(): void
    {
        $this->assertContains('set_report', ModifyOps::ALLOWED);
        $this->assertStringContainsString('"op": "set_report"', ModifyOps::outputSpec(false));
        $this->assertStringContainsString('"op": "set_report"', ModifyOps::outputSpec(true));
    }

    // =====================================================================
    // 平台公式：知识包里的 DATEDIFF / TODAY 平台没有，展开时改写
    // =====================================================================

    public function test_pack_datediff_formulas_are_rewritten_when_expanded(): void
    {
        $bp = $this->fixture();
        $flow = $this->flow($bp, 'cert_expiry_alert');
        $definition = $this->catalog()->get('cert_expiry_alert');
        $out = (new DataFlowBuilder)->build($definition, [], $bp->fields('frm_special_worker_cert'), 'frm_special_worker_cert', '特种作业人员资质台账');
        $json = json_encode($out['data'], JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('DATEDIFF', json_encode($flow['data'], JSON_UNESCAPED_UNICODE), '老的蓝图里是坏公式');
        $this->assertStringNotContainsString('DATEDIFF', $json);
        $this->assertStringNotContainsString('TODAY', $json);
        $this->assertStringContainsString('YEAR(NOW())', $json);
    }

    public function test_platform_formula_shapes(): void
    {
        $this->assertSame("DATE_FORMAT([d],'%Y-%m')", PlatformFormula::grain('[d]', 'month'));
        $this->assertStringContainsString("'-Q'", PlatformFormula::grain('[d]', 'quarter'));
        $this->assertSame("IF(OR([s]='已闭环',[s]='已完成'),'1','0')", PlatformFormula::flag('[s]', ['已闭环', '已完成']));
        $this->assertSame('('.PlatformFormula::daysUntil('[x]').')', PlatformFormula::rewrite('DATEDIFF([x],TODAY())'));
        $this->assertSame('('.PlatformFormula::daysSince('[x]').')', PlatformFormula::rewrite('DATEDIFF(TODAY(),[x])'));
        // 天数精确到天：日序号相减，不再按 365.25 / 30.44 近似（开发服真实求值器穷举核对见交接单）
        $this->assertStringNotContainsString('365.25', PlatformFormula::daysUntil('[x]'));
        $this->assertStringNotContainsString('30.44', PlatformFormula::daysBetween('[a]', '[b]'));
        $this->assertStringContainsString('FLOOR((14-MONTH([x]))/12)', PlatformFormula::serial('[x]'));
        $this->assertLessThan(4000, strlen(PlatformFormula::rewrite("IFS(DATEDIFF([d],TODAY())<0,'已过期',DATEDIFF([d],TODAY())<=30,'紧急',TRUE(),'关注')")), '平台公式长度上限 4000');
    }

    // =====================================================================
    // 建系统时按字段推断报表
    // =====================================================================

    public function test_inference_gives_every_business_form_useful_reports(): void
    {
        $bp = $this->fixture();
        $defs = GenericDataFlows::definitions($bp);

        $this->assertGreaterThanOrEqual(8, count($defs));
        $this->assertLessThanOrEqual(GenericDataFlows::limitFor(count($bp->formColumns())), count($defs));

        $hazard = ReportInference::forForm($bp, $bp->findColumn('frm_hazard_ledger'), 500);
        $main = reset($hazard);
        $this->assertSame('generic_'.substr(sha1('frm_hazard_ledger'), 0, 10), array_key_first($hazard), '主报表沿用原来的 code');

        $built = (new DataFlowBuilder)->build($main, [], $bp->fields('frm_hazard_ledger'), 'frm_hazard_ledger', '隐患登记台账');
        $d = ReportSpec::describe(['data' => $built['data']]);
        $this->assertContains('隐患等级', $d['dimensions']);
        $this->assertContains('整改责任部门', $d['dimensions']);
        $measures = implode('、', $d['measures']);
        $this->assertStringContainsString('合计', $measures);
        $this->assertStringContainsString('闭环率', $measures);

        foreach ($defs as $code => $def) {
            $key = (string) $def['source']['form_key'];
            $out = (new DataFlowBuilder)->build($def, [], $bp->fields($key), $key, (string) $def['source']['form_name']);
            $this->assertTrue(DataFlowBuilder::validate($out['data'], (string) $def['name'])->passed(), $code);
            $this->assertStringNotContainsString('DATEDIFF', json_encode($out['data'], JSON_UNESCAPED_UNICODE));
        }

        // 到期预警：资质台账有复审到期日
        $cert = ReportInference::forForm($bp, $bp->findColumn('frm_special_worker_cert'), 500);
        $this->assertTrue((bool) array_filter(array_keys($cert), static fn (string $c): bool => str_ends_with($c, '_due')));
    }

    public function test_supplement_covers_modules_without_pack_reports(): void
    {
        $bp = $this->fixture();
        $pack = json_decode((string) file_get_contents(base_path('resources/experts/safety_production.json')), true)['data_flows'];
        $extra = ReportInference::supplement($bp, $pack, 8);

        $this->assertLessThanOrEqual(8, count($extra));

        foreach ($extra as $code => $def) {
            $this->assertStringStartsWith('infer_', $code);
            $this->assertNotContains($def['source']['form_key'], array_column(array_column($pack, 'source'), 'form_key'));
        }
    }

    // =====================================================================
    // 演示数据：报表要用的列分布像样
    // =====================================================================

    public function test_demo_rows_are_shaped_for_dashboards(): void
    {
        $plan = DemoDataPlan::build($this->fixture());
        $form = array_values(array_filter($plan['forms'], static fn (array $f): bool => $f['key'] === 'frm_hazard_ledger'))[0];
        $this->assertNotEmpty($form['report_fields']);

        $today = new DateTimeImmutable('2026-12-17');
        $rows = [];

        for ($i = 0; $i < 10; $i++) {
            // 模型的典型毛病：全是一般隐患、全在同一天、全是已闭环
            $rows[] = ['values' => ['hazard_level' => '一般隐患', 'found_date' => '2026-12-10', 'rectify_finish_date' => '2026-12-14', 'status_field' => '已闭环', 'due_date' => '2027-06-01'], 'subforms' => []];
        }

        $shaped = DemoDataShaper::shape($form, $rows, $today);
        $levels = array_count_values(array_column(array_column($shaped, 'values'), 'hazard_level'));
        $status = array_count_values(array_column(array_column($shaped, 'values'), 'status_field'));
        $months = array_unique(array_map(static fn (array $r): string => substr($r['values']['found_date'], 0, 7), $shaped));

        $this->assertCount(2, $levels);
        $this->assertGreaterThan($levels['重大隐患'], $levels['一般隐患']);
        $this->assertGreaterThanOrEqual(3, count($status));
        $this->assertLessThanOrEqual(7, max($status));
        $this->assertGreaterThanOrEqual(4, count($months));

        foreach ($shaped as $r) {
            $this->assertLessThanOrEqual('2026-12-17', $r['values']['found_date']);
            // 整改完成日跟着平移，不会早于发现日
            $this->assertGreaterThanOrEqual($r['values']['found_date'], $r['values']['rectify_finish_date']);
        }

        // 确定性：再整理一次结果一样
        $this->assertSame($shaped, DemoDataShaper::shape($form, $rows, $today));
    }

    public function test_demo_due_dates_include_expired_and_soon(): void
    {
        $form = ['key' => 'frm_cert', 'report_fields' => ['review_due_date'], 'fields' => [
            ['code' => 'review_due_date', 'label' => '复审到期日', 'type' => 'date_time', 'format' => 'YYYY-MM-DD'],
        ]];
        $rows = array_fill(0, 8, ['values' => ['review_due_date' => '2027-08-01'], 'subforms' => []]);
        $shaped = DemoDataShaper::shape($form, $rows, new DateTimeImmutable('2026-12-17'));
        $dates = array_column(array_column($shaped, 'values'), 'review_due_date');

        $this->assertNotEmpty(array_filter($dates, static fn (string $d): bool => $d < '2026-12-17'));
        $this->assertNotEmpty(array_filter($dates, static fn (string $d): bool => $d >= '2026-12-17' && $d <= '2027-01-16'));
    }

    // =====================================================================
    // 对话里问数：引到 AI 问数
    // =====================================================================

    public function test_data_questions_are_recognised(): void
    {
        foreach (['这个月哪个部门隐患最多', '上个月事故损失一共多少', '现在有几张证书快到期', '哪个车间超期的整改最多？'] as $q) {
            $this->assertTrue(DataQuestion::detect($q), $q);
        }

        // 小白用例：这些是在提「要做这个统计」的需求，不是问现在的数（XiaobaiRoutingTest S1-8、S3-9、S6-4，XiaobaiSayingsTest）
        foreach (['隐患统计按等级和部门都看得到', '能不能按部门统计隐患', '加一个按部门统计的报表', '隐患登记表一共多少个字段', '审批要几步',
            '每个月自动给我出个数，哪个店问题最多', '每个月看看各部门花了多少', '花了多少钱要跟预算对一下', '哪个店问题最多'] as $q) {
            $this->assertFalse(DataQuestion::detect($q), $q);
        }

        $intent = app(IntentRouter::class)->byRules(['instruction' => '这个月哪个部门隐患最多']);
        $this->assertSame(Intent::QUESTION, $intent->kind);
        $this->assertSame(IntentRouter::DATA_QUESTION, $intent->reason);
    }

    public function test_data_question_reply_points_to_ai_insight_and_related_reports(): void
    {
        $reply = DataQuestion::reply('这个月哪个部门隐患最多', $this->fixture(), true);

        $this->assertStringContainsString('AI问数', $reply);
        $this->assertStringContainsString('AI 系统设置', $reply);
        $this->assertStringContainsString('隐患', $reply);
        $this->assertStringContainsString('「隐患', $reply, '列出已有的隐患报表');

        $this->assertStringContainsString('还没发布', DataQuestion::reply('这个月哪个部门隐患最多', null, false));
    }

    public function test_report_intent_parses_colloquial_sentences(): void
    {
        $fields = $this->fixture()->fields('frm_accident_report');
        $i = ReportIntent::parse('事故统计把等级和损失一起算进去', $fields);
        $dims = array_map(static fn ($d): string => is_array($d) ? (string) $d['field'] : (string) $d, $i['dimensions']);
        $funcs = array_map(static fn (array $m): string => $m['func'].':'.($m['field'] ?? ''), $i['measures']);

        $this->assertContains('accident_level', $dims);
        $this->assertContains('sum:direct_loss', $funcs);
    }

    // ---------- 辅助 ----------

    /** @return array{0: Blueprint, 1: array} */
    private function applyOne(array $op, string $code): array
    {
        $r = $this->patcher()->apply($this->fixture(), [$op]);
        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));

        return [$r['blueprint'], $this->flow($r['blueprint'], $code)];
    }

    private function flow(Blueprint $bp, string $code): array
    {
        foreach ($bp->dataFlows() as $f) {
            if ($f['pattern_code'] === $code) {
                return $f;
            }
        }

        $this->fail('没有报表 '.$code);
    }

    private function fixture(): Blueprint
    {
        static $data = null;
        $data ??= json_decode((string) file_get_contents(base_path('tests/Fixtures/dashboard/session42-blueprint574.json')), true);

        return Blueprint::fromArray($data);
    }

    private function catalog(): DataFlowCatalog
    {
        $pack = json_decode((string) file_get_contents(base_path('resources/experts/safety_production.json')), true);

        return (new DataFlowCatalog)->withExpertFlows(array_column($pack['data_flows'], null, 'code'));
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), $this->catalog());
    }
}
