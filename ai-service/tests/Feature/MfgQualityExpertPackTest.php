<?php

namespace Tests\Feature;

use App\Domain\Expert\AnswerLimits;
use App\Domain\Expert\ExpertRouter;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\TeamPackComposer;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\FieldsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 制造业质量管理专家（QMS · 切削刀具制造细分）知识包体检，设计见 product/48。
 *
 * 这份包的要害不在形状，在三件事：
 *  1. 判定交给系统 —— 检验明细带上下限，实测值进来就出单项判定和整单判定，公式必须过得了 FormulaNormalizer；
 *  2. 刀具细分按需出 —— 只说「制造企业要 QMS」不出刀具模块，说到铣刀、丝锥、刀具厂才勾上；
 *  3. 和 ERP 组队不重复建主数据 —— 物料、客户、供应商、批次这些与 ERP 同名同 key。
 */
class MfgQualityExpertPackTest extends TestCase
{
    use RefreshDatabase;

    /** 刀具细分的可选模块（名字都以「刀具」开头，ClarifyService::tickIndustry 靠它勾） */
    private const TOOL_MODULES = ['tool_inspection', 'tool_outsourcing', 'tool_cutting_test', 'tool_regrind'];

    /** 与 ERP 专家同名同 key 的表单：组队时只建一份 */
    private const SHARED_WITH_ERP = [
        'frm_material' => '物料档案',
        'frm_customer' => '客户档案',
        'frm_supplier' => '供应商档案',
        'frm_supplier_evaluation' => '供应商评价',
        'frm_batch' => '批次档案',
        'frm_trace_link' => '追溯关系',
        'frm_inspection_standard' => '检验标准',
        'frm_nonconformance' => '不合格品处置',
        'frm_corrective_action' => '纠正预防措施',
    ];

    /** @var array<string, string> 表单 key => 名称，校验 target_form_key 用 */
    private array $formNames = [];

    private function expert(string $code = 'mfg_quality'): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', $code)->first();
        $this->assertNotNull($expert, "内置专家 {$code} 没有被 seed 出来");

        return $expert;
    }

    private function pack(): KnowledgePack
    {
        return $this->expert()->knowledgePack();
    }

    public function test_expert_is_seeded_as_a_generic_qms_with_a_cutting_tool_specialization(): void
    {
        $expert = $this->expert();

        $this->assertSame('制造业质量管理专家（QMS）', $expert->name);
        $this->assertSame('quality', $expert->domain);
        // 用户原话：铣刀、铰刀只是举例 —— 名字不能叫「铣刀铰刀」
        $this->assertStringNotContainsString('铣刀铰刀', $expert->name);

        $hints = $expert->routing_hints_json;
        foreach (['质量管理', 'QMS', '来料检验', '8D', 'SPC', 'MSA', '刀具厂', '工具厂', '刃具',
            '铣刀', '铰刀', '钻头', '丝锥', '车刀', '刀片', '镗刀', '拉刀', '锯片', '成形刀具', '可转位', 'PCD', 'CBN'] as $word) {
            $this->assertContains($word, $hints['keywords'], "路由关键词缺「{$word}」");
        }
        $this->assertNotEmpty($hints['not_for']);
        $this->assertContains('刀具制造质量管理系统', $hints['system_types']);

        // ERP 那边要知道整套 QMS 不归它
        $erp = AiExpert::query()->whereNull('company_id')->where('code', 'erp')->first();
        $this->assertNotEmpty(array_filter($erp->routing_hints_json['not_for'], static fn (string $s): bool => str_contains($s, '制造业质量管理专家')));
    }

    public function test_scale_fits_the_standard_tier(): void
    {
        $pack = $this->pack();
        $stats = $pack->stats();

        $this->assertGreaterThanOrEqual(18, $stats['modules']);
        $this->assertGreaterThanOrEqual(55, $stats['forms']);
        $this->assertGreaterThanOrEqual(8, $stats['questions']);
        $this->assertGreaterThanOrEqual(15, count($pack->glossary()));
        $this->assertGreaterThanOrEqual(12, $stats['data_flows']);
        $this->assertGreaterThanOrEqual(7, count($pack->printTemplates()), '手册 P01~P07 七套版式');

        // 不答题时（一般制造企业）core + recommended 正好落在标准档 40~60 张
        $forms = 0;
        foreach ($pack->modulesToBuild([]) as $module) {
            $forms += count($pack->moduleForms($module));
        }
        $this->assertGreaterThanOrEqual(40, $forms);
        $this->assertLessThanOrEqual(50, $forms, '留出刀具细分的余量，勾上后也不超过 60');

        // 刀具细分全勾上仍在 60 以内
        $withTools = 0;
        foreach ($pack->modulesToBuild(self::TOOL_MODULES) as $module) {
            $withTools += count($pack->moduleForms($module));
        }
        $this->assertLessThanOrEqual(60, $withTools);
    }

    public function test_tool_modules_are_optional_and_only_appear_when_ticked(): void
    {
        $pack = $this->pack();
        $default = array_column($pack->modulesToBuild([]), 'key');

        foreach (self::TOOL_MODULES as $key) {
            $module = $pack->module($key);
            $this->assertNotNull($module, "缺刀具细分模块 {$key}");
            $this->assertSame('optional', $module['priority']);
            $this->assertStringStartsWith('刀具', $module['name']);
            $this->assertNotContains($key, $default, "没说做刀具就冒出了 {$key}");
        }

        foreach (['incoming_qc', 'process_qc', 'inspection_lot', 'final_qc', 'nonconformance', 'capa', 'measurement', 'customer_quality'] as $core) {
            $this->assertSame('core', $pack->module($core)['priority'] ?? null, "{$core} 应是核心模块");
        }
    }

    public function test_tool_words_tick_the_tool_modules(): void
    {
        $modules = array_map(static fn (array $m): array => [
            'key' => $m['key'], 'name' => $m['name'],
            'recommended' => $m['priority'] !== 'optional', 'selected' => $m['priority'] !== 'optional',
        ], $this->pack()->modules());
        $selected = static fn (array $ms): array => array_column(array_filter($ms, static fn (array $m): bool => $m['selected']), 'key');

        // 全品类说法都认，不只铣刀铰刀
        foreach (['我们是刀具厂，要一套质量管理系统', '做丝锥和板牙的工具厂要 QMS', '生产可转位刀片', '做 PCD 和 CBN 超硬刀具', '锯片厂质量管理', '镗刀、拉刀都做'] as $intent) {
            $this->assertContains('tool_inspection', $selected(ClarifyService::tickIndustry($modules, $intent)), $intent);
        }

        $ticked = $selected(ClarifyService::tickIndustry($modules, '我们做铣刀、铰刀、钻头，涂层和热处理外协，客户要试切报告，也接重磨'));
        foreach (self::TOOL_MODULES as $key) {
            $this->assertContains($key, $ticked);
        }
        $this->assertNotContains('apqp', $ticked);
        $this->assertContains('apqp', $selected(ClarifyService::tickIndustry($modules, '给汽车主机厂供货，要过 IATF16949')));

        // 一般制造企业：一个都不勾；「没有涂层」是排除
        $this->assertSame([], array_values(array_intersect(self::TOOL_MODULES, $selected(ClarifyService::tickIndustry($modules, '机械零部件厂要一套质量管理系统')))));
        $this->assertNotContains('tool_outsourcing', $selected(ClarifyService::tickIndustry($modules, '我们做钻头，产品没有涂层')));
    }

    public function test_every_form_and_field_matches_the_contract(): void
    {
        $pack = $this->pack();
        $moduleKeys = array_column($pack->modules(), 'key');
        $this->assertSame(array_unique($moduleKeys), $moduleKeys);

        $this->formNames = array_column($pack->forms(), 'name', 'key');
        $formKeys = [];
        $formNames = [];
        foreach ($pack->forms() as $form) {
            $key = $form['key'];
            $this->assertMatchesRegularExpression('/^frm_[a-z][a-z0-9_]*$/', $key);
            $this->assertNotContains($key, $formKeys, "表单 key 重复：{$key}");
            $this->assertNotContains($form['name'], $formNames, "表单名重复：{$form['name']}");
            $formKeys[] = $key;
            $formNames[] = $form['name'];
            // 公式按字段标题解析：同一张表里标题重名，公式会被忽略
            $labels = [];
            foreach ($form['fields'] as $field) {
                $labels[] = $field['label'];
                foreach ($field['children'] ?? [] as $child) {
                    $labels[] = $child['label'];
                }
            }
            $this->assertSame(array_unique($labels), $labels, "表单 {$form['name']} 有重名字段标题");
            $this->assertContains($form['node_type'], ['form', 'flow_form']);
            $this->assertNotSame('', $form['purpose']);
            $this->assertGreaterThanOrEqual(5, count($form['fields']), "表单 {$key} 的字段基线少于 5 个");
            $this->assertFieldsValid($key, $form['fields'], false);
        }
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function assertFieldsValid(string $formKey, array $fields, bool $child): void
    {
        $codes = [];
        foreach ($fields as $field) {
            $code = $field['code'];
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code, "{$formKey}.{$code}");
            $this->assertNotContains($code, $codes, "字段编码重复：{$formKey}.{$code}");
            $codes[] = $code;
            $this->assertTrue(FieldTypeVocabulary::isValid($field['type']), "{$formKey}.{$code} => {$field['type']}");
            $this->assertStringNotContainsString('/', implode('', $field['options']), "{$formKey}.{$code} 的选项里有「/」，提示词里会被当成分隔符");

            if ($field['options'] !== []) {
                $this->assertTrue(FieldTypeVocabulary::supportsOptions($field['type']), "{$formKey}.{$code} 不支持选项");
            }

            // 自检会拦「选项字段少于 2 个选项」（field.options_missing）
            if (in_array($field['type'], ['select', 'multi_select', 'radio', 'checkbox'], true)) {
                $this->assertGreaterThanOrEqual(2, count($field['options']), "{$formKey}.{$code} 是选项字段却不到 2 个选项");
            }

            if (isset($field['target_form_key'])) {
                $this->assertArrayHasKey($field['target_form_key'], $this->formNames, "{$formKey}.{$code} 关联到不存在的表单 {$field['target_form_key']}");
                $this->assertSame($this->formNames[$field['target_form_key']], $field['target_form_name'] ?? null);
            }

            if ($child) {
                $this->assertTrue(FieldTypeVocabulary::canBeSubformChild($field['type']), "{$formKey}.{$code} 不能放进子表单");
            }

            if (isset($field['children'])) {
                $this->assertSame('subform', $field['type'], "{$formKey}.{$code} 带 children 却不是子表单");
                $this->assertGreaterThanOrEqual(2, count($field['children']));
                $this->assertFieldsValid($formKey.'.'.$code, $field['children'], true);
            }
        }
    }

    /**
     * 判定公式都要能被 FormulaNormalizer 原样翻译：一条翻不过去，系统判定那一列就是空的，
     * 检验员会以为「系统没判」而自己拍脑袋。
     */
    public function test_every_baseline_formula_translates_cleanly(): void
    {
        $pack = $this->pack();
        $withFormula = 0;

        foreach ($pack->forms() as $form) {
            $raw = json_encode($form['fields']);
            if (! str_contains($raw, '"formula"')) {
                continue;
            }
            $withFormula++;

            $result = (new FieldNormalizer)->normalize($form['fields']);
            $bad = array_filter($result['notes'], static fn (array $n): bool => str_starts_with($n['code'], 'field.formula.') && $n['level'] !== 'info');
            $this->assertSame([], array_values($bad), "表单 {$form['name']} 的公式翻译不过：".json_encode(array_column($bad, 'message'), JSON_UNESCAPED_UNICODE));

            $formulas = array_filter($result['fields'], static fn (array $f): bool => ($f['specialSettings']['defaultMode'] ?? '') === 'formula');
            $this->assertNotEmpty($formulas, "表单 {$form['name']} 的公式一条都没落到字段上");
        }

        $this->assertGreaterThanOrEqual(15, $withFormula);
    }

    public function test_key_inspection_forms_judge_against_tolerance(): void
    {
        $pack = $this->pack();
        $toolForms = ['frm_insp_drill', 'frm_insp_tap', 'frm_insp_endmill', 'frm_insp_reamer', 'frm_insp_insert', 'frm_insp_boring', 'frm_insp_broach', 'frm_insp_hob', 'frm_insp_superhard'];

        foreach (array_merge(['frm_incoming_inspection', 'frm_first_article', 'frm_patrol_inspection', 'frm_measurement'], $toolForms) as $key) {
            $form = $pack->form($key);
            $this->assertNotNull($form, "缺表单 {$key}");
            $byCode = array_column($form['fields'], null, 'code');

            $items = $byCode['items'] ?? null;
            $this->assertSame('subform', $items['type'] ?? null, "{$key} 没有检验明细子表单");
            $children = array_column($items['children'], null, 'code');
            foreach (['lower_limit', 'upper_limit', 'measured', 'item_result'] as $col) {
                $this->assertArrayHasKey($col, $children, "{$key} 的检验明细缺 {$col}");
            }
            $this->assertStringContainsString('[lower_limit]', $children['item_result']['formula']);
            $this->assertStringContainsString('[upper_limit]', $children['item_result']['formula']);
            // 漏测不能当合格
            $this->assertStringContainsString('待补测', $children['item_result']['formula']);
            $this->assertSame('SUM([fail_flag])', $byCode['fail_count']['formula']);
            $this->assertStringContainsString('[fail_count]', $byCode['system_judgement']['formula']);
        }

        // 人工结论和系统判定分开存
        foreach (['frm_incoming_inspection' => 'conclusion', 'frm_first_article' => 'start_decision', 'frm_patrol_inspection' => 'abnormal_action'] as $key => $code) {
            $this->assertArrayHasKey($code, array_column($pack->form($key)['fields'], null, 'code'));
        }

        $iqc = array_column($pack->form('frm_incoming_inspection')['fields'], null, 'code');
        $this->assertStringContainsString('[ac]', $iqc['aql_judgement']['formula']);
        $this->assertSame('[received_qty]-[allocated_qty]', $iqc['unallocated_qty']['formula']);

        // 实测单：应测位置数减已测位置数 =「这齿没数」，缺位置不能判合格
        $measure = array_column($pack->form('frm_measurement')['fields'], null, 'code');
        $this->assertSame('SUM([present_flag])', $measure['measured_points']['formula']);
        $this->assertStringContainsString('[missing_positions]', $measure['sample_result']['formula']);

        $eval = array_column($pack->form('frm_supplier_evaluation')['fields'], null, 'code');
        $this->assertStringContainsString('0.45', $eval['total_score']['formula']);

        $spc = array_column($pack->form('frm_spc_monitor')['fields'], null, 'code');
        $this->assertArrayHasKey('formula', $spc['cpk']);

        $msa = array_column($pack->form('frm_msa_study')['fields'], null, 'code');
        $this->assertStringContainsString('SQRT', $msa['grr']['formula']);

        $endmill = array_column($pack->form('frm_insp_endmill')['fields'], null, 'code');
        $this->assertSame('MAX([runout_reading])', $endmill['max_reading']['formula']);
        $this->assertStringContainsString('[teeth_missing]', $endmill['runout_result']['formula']);

        // 双刃钻：合成顶角合格、半角差超限也要拦（手册 4.1 现场验证）
        $drill = array_column($pack->form('frm_insp_drill')['fields'], null, 'code');
        $this->assertStringContainsString('[half_angle_diff]>[half_angle_tol]', $drill['point_check']['formula']);

        // 丝锥：试攻螺纹合格不代表本体合格，中径没测是「本体待检」
        $tap = array_column($pack->form('frm_insp_tap')['fields'], null, 'code');
        $this->assertStringContainsString('丝锥本体待检', $tap['pd_result']['formula']);

        $outsource = array_column($pack->form('frm_coating_outsource')['fields'], null, 'code');
        $lines = array_column($outsource['lines']['children'], null, 'code');
        $this->assertStringStartsWith('[send_qty]-', $lines['open_qty']['formula']);

        // 九类刀具检验记录：矩阵项目做下拉，编码前缀对得上手册第 04 章
        foreach (['frm_insp_drill' => 'DR', 'frm_insp_tap' => 'TP', 'frm_insp_endmill' => 'EM', 'frm_insp_reamer' => 'RM', 'frm_insp_insert' => 'IN',
            'frm_insp_boring' => 'BO', 'frm_insp_broach' => 'BR', 'frm_insp_hob' => 'HB', 'frm_insp_superhard' => 'SH'] as $key => $prefix) {
            $items = array_column(array_column($pack->form($key)['fields'], null, 'code')['items']['children'], null, 'code');
            $this->assertSame('select', $items['item_name']['type']);
            $this->assertGreaterThanOrEqual(13, count($items['item_name']['options']));
            foreach ($items['item_name']['options'] as $option) {
                $this->assertStringStartsWith($prefix, $option);
            }
        }
    }

    /** GB/T 2828.1：字码、Re、应抽 n、组结论、批结论由系统算；方案行从手册表导入 */
    public function test_sampling_follows_gbt_2828_1(): void
    {
        $pack = $this->pack();
        $lot = array_column($pack->form('frm_inspection_lot')['fields'], null, 'code');
        // 1000 支、一般Ⅱ → J（手册快速示例）：501~1200 这段在一般Ⅱ下是 J
        $this->assertStringContainsString('[lot_size]<=1200,"J"', $lot['code_letter']['formula']);
        $this->assertStringContainsString('[inspection_level]="一般Ⅱ"', $lot['code_letter']['formula']);
        $this->assertStringContainsString('[code_letter]="J",80', $lot['orig_n']['formula']);
        $groups = array_column($lot['groups']['children'], null, 'code');
        $this->assertSame('IF(ISEMPTY([ac]),0,[ac]+1)', $groups['re']['formula']);
        $this->assertStringContainsString('[eff_n]>=[lot_size]', $groups['required_n']['formula'], '有效 n ≥ N 转全检');
        $this->assertStringContainsString('拒收', $groups['group_result']['formula']);
        $this->assertSame('IF([reject_groups]>0,"拒收",IF([open_groups]>0,"待判","接收"))', $lot['lot_result']['formula']);

        $rule = array_column($pack->form('frm_sampling_plan')['fields'], null, 'code');
        foreach (['"加严"', '"放宽"', '"暂停"', '>=30', '>=5'] as $piece) {
            $this->assertStringContainsString($piece, $rule['next_severity']['formula']);
        }
        $history = array_column($rule['history']['children'], null, 'code');
        $this->assertStringContainsString('"加3分"', $history['score_action']['formula']);

        // 方案行导入数据：三张表 × 16 字码 × 4 个 AQL
        $csv = array_map('str_getcsv', file(resource_path('experts/tools/mfg_quality_aql_plan_rows.csv'), FILE_IGNORE_NEW_LINES));
        $this->assertCount(1 + 3 * 16 * 4, $csv);
        $this->assertContains(['正常', 'J', '80', '0.65', '80', '1', '2'], $csv);
    }

    /** 往上审批用内置骨架；告知确认、向下发起靠 flow_hint；生成规则的来源、目标、带过去的字段都对得上 */
    public function test_flow_hints_and_doc_generation_follow_the_manual(): void
    {
        $forms = [];
        foreach ($this->pack()->forms() as $form) {
            $forms[$form['key']] = $form;
        }
        $codes = static function (array $form): array {
            $out = [];
            foreach ($form['fields'] as $field) {
                $out[] = $field['code'];
                foreach ($field['children'] ?? [] as $child) {
                    $out[] = $child['code'];
                }
            }

            return $out;
        };

        $pairs = [];
        foreach ($forms as $key => $form) {
            if (isset($form['flow_hint'])) {
                $this->assertContains($form['flow_hint']['direction'], ['up', 'down', 'peer']);
                $this->assertContains($form['flow_hint']['kind'], ['approve', 'notify', 'handle']);
                $this->assertNotSame('', trim($form['flow_hint']['until_r4']), "表单 {$key} 没写 R4 上线前怎么兜底");
            }
            foreach ($form['doc_gen'] ?? [] as $rule) {
                $this->assertArrayHasKey($rule['target'], $forms, "{$key} 的生成目标不存在");
                $this->assertContains($rule['trigger'], ['approved', 'rejected', 'manual']);
                if ($rule['trigger'] !== 'manual') {
                    $this->assertSame('flow_form', $form['node_type'], "{$key} 审批触发的生成规则要求来源是流程表单");
                }
                foreach ($rule['carry'] as [$from, $to]) {
                    $this->assertContains($from, $codes($form), "{$key} 带出的字段 {$from} 不存在");
                    $this->assertContains($to, $codes($forms[$rule['target']]), "{$rule['target']} 没有字段 {$to}");
                }
                $pairs[] = $key.'>'.$rule['target'];
            }
        }

        // 冻结即时生效、向下告知确认；返工返修向下发起办理
        $this->assertSame(['down', 'notify'], [$forms['frm_quality_hold']['flow_hint']['direction'], $forms['frm_quality_hold']['flow_hint']['kind']]);
        $this->assertSame(['down', 'handle'], [$forms['frm_rework']['flow_hint']['direction'], $forms['frm_rework']['flow_hint']['kind']]);
        // 处置是技术＋质量并签
        $this->assertSame('peer', $forms['frm_nonconformance']['flow_hint']['direction']);

        foreach (['frm_ncr>frm_quality_hold', 'frm_ncr>frm_nonconformance', 'frm_ncr>frm_corrective_action', 'frm_inspection_lot>frm_ncr',
            'frm_nonconformance>frm_rework', 'frm_nonconformance>frm_concession', 'frm_nonconformance>frm_scrap_writeoff',
            'frm_final_inspection>frm_outgoing_inspection', 'frm_outgoing_inspection>frm_delivery_doc', 'frm_customer_complaint>frm_corrective_action',
            'frm_control_plan>frm_inspection_standard', 'frm_process_report>frm_first_article', 'frm_calibration>frm_quality_hold'] as $pair) {
            $this->assertContains($pair, $pairs, "缺少生成规则场景 {$pair}");
        }
    }

    /** 追问卡按刀具品类裁剪：没选的品类，名字带它的检验记录不建 */
    public function test_tool_category_answers_trim_the_matching_inspection_forms(): void
    {
        $pack = $this->pack();
        $names = array_column($pack->forms(), 'name');
        $question = $pack->questions()[0];
        $expected = ['钻头' => '钻头检验记录', '丝锥（含挤压丝锥）' => '丝锥检验记录', '立铣刀' => '立铣刀检验记录', '铰刀' => '铰刀检验记录',
            '可转位刀片（含车刀片）' => '可转位刀片检验记录', '镗刀（含镗刀杆、微调镗头）' => '镗刀检验记录', '拉刀' => '拉刀检验记录',
            '齿轮滚刀' => '齿轮滚刀检验记录', '超硬刀具（PCD、CBN、PCBN）' => '超硬刀具检验记录'];

        foreach ($expected as $option => $formName) {
            $this->assertContains($option, $question['options']);
            $term = AnswerLimits::term($option);
            $this->assertNotNull($term, $option);
            $this->assertStringStartsWith($term, $formName);
            // 这个词只命中自己那张检验记录，不误伤别的表
            $hits = array_values(array_filter($names, static fn (string $n): bool => mb_strpos($n, $term) !== false));
            $this->assertSame([$formName], $hits, "没选「{$option}」会裁掉：".implode('、', $hits));
        }
        // 「其他铣刀」没选也裁不到任何表；「不做刀具」不是排除词
        $other = (string) AnswerLimits::term('其他铣刀（面铣刀、成形铣刀）');
        $this->assertSame([], array_values(array_filter($names, static fn (string $n): bool => $other !== '' && str_contains($n, $other))));
        $this->assertNull(AnswerLimits::term('不做刀具，是其他机械零部件'));
    }

    public function test_hints_point_at_real_patterns_and_print_templates_build(): void
    {
        $pack = $this->pack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $approvals = array_keys($catalog->approvalPatterns());
        $prints = array_keys($catalog->printPatterns());

        foreach ($pack->forms() as $form) {
            if ($form['approval_hint'] !== null) {
                $this->assertContains($form['approval_hint'], $approvals, "表单 {$form['key']} 的审批骨架不存在");
            }
            $this->assertContains($form['print_hint'], $prints, "表单 {$form['key']} 的打印骨架不存在");
            if ($form['node_type'] === 'flow_form') {
                $this->assertTrue($form['approval_hint'] !== null || isset($form['flow_hint']), "流程表单 {$form['key']} 既没有审批骨架也没有流转说明");
            }
        }

        // 手册 P01~P07 七套版式都能在对应表单上铺出合法模板
        foreach (['inspection_report' => 'frm_measurement', 'quality_certificate' => 'frm_delivery_doc',
            'nc_disposition_sheet' => 'frm_nonconformance', 'first_article_report' => 'frm_first_article', 'eight_d_report' => 'frm_corrective_action',
            'material_label' => 'frm_incoming_inspection', 'finished_label' => 'frm_batch'] as $code => $formKey) {
            $form = $pack->form($formKey);
            $this->assertSame($code, $form['print_hint']);
            $fields = (new FieldNormalizer)->normalize($form['fields'])['fields'];
            $outcome = (new PrintTemplateBuilder)->build($catalog->print($code), [], $fields, (string) $form['name']);
            $this->assertTrue(
                PrintTemplateBuilder::validate($outcome['data'], (string) $form['name'])->passed(),
                "打印版式 {$code} 铺不出合法模板",
            );
        }
    }

    public function test_every_expert_data_flow_expands_into_a_publishable_graph(): void
    {
        $pack = $this->pack();
        $flows = $pack->dataFlows();
        $builder = new DataFlowBuilder;
        $datasets = [];

        foreach (['iqc_pass_rate_by_supplier', 'first_article_pass_rate', 'defect_pareto', 'customer_ppm', 'supplier_score_ranking',
            'spc_trend_report', 'quality_cost_report', 'gauge_calibration_due_alert', 'ncr_overdue_alert', 'capa_overdue_alert'] as $must) {
            $this->assertArrayHasKey($must, $flows, "缺核心报表 / 预警 {$must}");
        }

        foreach ($flows as $code => $flow) {
            $this->assertContains($flow['kind'] ?? '', ['report', 'alert']);
            $this->assertContains($flow['schedule'] ?? '', DataFlowBuilder::SCHEDULES, "数据流 {$code} 的调度不合法");
            $this->assertIsInt($flow['priority'] ?? null);

            $form = $pack->form((string) $flow['source']['form_key']);
            $this->assertNotNull($form, "数据流 {$code} 的数据源表单不存在");
            $this->assertSame($form['name'], $flow['source']['form_name']);

            $baseline = array_column($form['fields'], 'code');
            foreach ($flow['source']['slots'] as $slot => $spec) {
                $this->assertContains($spec['code'], $baseline, "数据流 {$code} 的槽位 {$slot} 指向了不存在的字段");
            }

            $fields = [];
            foreach ($form['fields'] as $i => $field) {
                $fields[] = ['id' => 'f'.$i, 'code' => $field['code'], 'label' => $field['label'], 'type' => $field['type'], 'parentId' => null];
            }

            $outcome = $builder->build($flow, [], $fields, 'col_'.$form['key'], (string) $form['name']);
            $this->assertNotEmpty($outcome['data']['nodes'], "数据流 {$code} 展开不出图：".json_encode(array_column($outcome['notes'], 'message'), JSON_UNESCAPED_UNICODE));

            $report = DataFlowBuilder::validate($outcome['data'], (string) $flow['name']);
            $this->assertTrue($report->passed(), "数据流 {$code} 不合法：".json_encode(array_column($report->errors(), 'message'), JSON_UNESCAPED_UNICODE));
            $this->assertNotEmpty(DataFlowBuilder::outputColumns($outcome['data']));
            // 平台求值器不认 DATEDIFF / TODAY，展开后必须已改写
            $this->assertStringNotContainsString('DATEDIFF', json_encode($outcome['data'], JSON_UNESCAPED_UNICODE), $code);

            $dataset = (string) $flow['output']['dataset_name'];
            $this->assertNotContains($dataset, $datasets);
            $datasets[] = $dataset;
        }
    }

    public function test_completeness_rules_and_questions_are_consistent(): void
    {
        $pack = $this->pack();
        $moduleKeys = array_column($pack->modules(), 'key');
        $optionalForms = [];
        foreach ($pack->modules() as $module) {
            if ($module['priority'] === 'optional') {
                $optionalForms = array_merge($optionalForms, array_column($pack->moduleForms($module), 'key'));
            }
        }

        foreach ($pack->completenessRules() as $rule) {
            if ($rule['kind'] === 'module_required') {
                $this->assertContains($rule['module'], $moduleKeys);
                $this->assertNotSame('optional', $pack->module($rule['module'])['priority'], '可选模块不该是必需');

                continue;
            }

            $this->assertSame('field_required', $rule['kind']);
            $this->assertNotContains($rule['form'], $optionalForms);
            $this->assertContains($rule['code'], array_column($pack->form($rule['form'])['fields'], 'code'));
        }

        $keys = array_column($pack->questions(), 'key');
        // 追问卡第一题就问做哪几类刀具，按回答裁剪
        $this->assertSame('tool_categories', $keys[0]);
        $first = $pack->questions()[0];
        $this->assertSame('multiple', $first['type']);
        foreach (['钻头', '立铣刀', '铰刀', '拉刀', '齿轮滚刀', '锯片', '其他铣刀（面铣刀、成形铣刀）'] as $family) {
            $this->assertContains($family, $first['options']);
        }
        foreach (['company_scale', 'outsourced_process', 'sampling_basis', 'data_capture', 'certification', 'inspection_equipment'] as $must) {
            $this->assertContains($must, $keys, "追问缺 {$must}");
        }

        foreach ($pack->questions() as $question) {
            $this->assertContains($question['type'], ['single', 'multiple']);
            $this->assertNotSame('', trim($question['why']));
            foreach ((array) $question['recommended'] as $choice) {
                $this->assertContains($choice, $question['options'], "追问 {$question['key']} 的推荐答案不在选项里");
            }
            foreach ($question['affects'] as $affected) {
                $this->assertContains($affected, $moduleKeys);
            }
        }
        $this->assertCount(count($pack->questions()), $pack->recommendedAnswers());
    }

    /** 和 ERP 组队：主数据、批次、检验标准、不合格品处置只建一份 */
    public function test_team_with_erp_shares_master_data_instead_of_duplicating_it(): void
    {
        $this->seed(AiExpertSeeder::class);
        $erp = AiExpert::query()->whereNull('company_id')->where('code', 'erp')->first()->knowledgePack();
        $qms = AiExpert::query()->whereNull('company_id')->where('code', 'mfg_quality')->first()->knowledgePack();

        foreach (self::SHARED_WITH_ERP as $key => $name) {
            $this->assertSame($name, $erp->form($key)['name'] ?? null, "ERP 里 {$key} 不叫「{$name}」了，两边会各建一份");
            $this->assertSame($name, $qms->form($key)['name'] ?? null);
            $this->assertSame($erp->form($key)['node_type'], $qms->form($key)['node_type'], "{$name} 两边一个带审批一个不带，合不到一起");
        }

        $team = TeamPackComposer::compose([
            ['expert_id' => 1, 'name' => 'ERP 经营管理专家', 'role' => 'lead', 'pack' => $erp],
            ['expert_id' => 2, 'name' => '制造业质量管理专家（QMS）', 'role' => 'member', 'pack' => $qms],
        ]);

        $names = array_column($team->forms(), 'name');
        foreach (self::SHARED_WITH_ERP as $name) {
            $this->assertCount(1, array_keys($names, $name, true), "组队后「{$name}」建了不止一份");
        }
        $shared = array_column($team->sharedForms(), 'name');
        foreach (['物料档案', '客户档案', '供应商档案'] as $name) {
            $this->assertContains($name, $shared);
        }
        // 同名模块（基础资料、批次与序列追溯）合成一个
        $moduleNames = array_column($team->modules(), 'name');
        $this->assertCount(1, array_keys($moduleNames, '基础资料', true));
        $this->assertCount(1, array_keys($moduleNames, '批次与序列追溯', true));
        // QMS 独有的检验单仍在
        $this->assertContains('来料检验单', $names);
        $this->assertContains('检验批与抽样执行', $names);
        $this->assertContains('逐支逐齿实测单', $names);
    }

    /** 路由：候选描述里带上全品类刀具说法；模型选了谁就是谁，组队时 ERP 是成员 */
    public function test_router_offers_the_expert_and_accepts_a_team_with_erp(): void
    {
        $this->seed(AiExpertSeeder::class);
        $fake = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $fake);

        $fake->pushJson([
            'expert_code' => 'mfg_quality', 'confidence' => 0.9, 'system_type' => '质量管理系统（QMS）', 'reason' => '刀具厂要质量管理',
        ]);
        $single = $this->app->make(ExpertRouter::class)->route(7, '我们是做钻头和丝锥的工具厂，要一套质量管理系统');
        $this->assertSame('mfg_quality', $single['expert_code']);
        $this->assertSame([], $single['members']);

        $prompt = json_encode($fake->calls[0]['messages'], JSON_UNESCAPED_UNICODE);
        foreach (['mfg_quality', '制造业质量管理专家', '刀具厂', '丝锥', '锯片', 'not_for'] as $word) {
            $this->assertStringContainsString($word, $prompt, "路由候选里没有「{$word}」");
        }

        $fake->pushJson([
            'expert_code' => 'erp', 'confidence' => 0.88, 'system_type' => 'ERP 管理系统', 'reason' => '主体是进销存生产',
            'members' => [['expert_code' => 'mfg_quality', 'confidence' => 0.82, 'scope' => '质量管理', 'reason' => '还要来料检验、8D 和计量']],
        ]);
        $team = $this->app->make(ExpertRouter::class)->route(7, '刀具厂要一套 ERP，采购销售库存生产都管，质量这块要按 IATF 做检验、8D 和计量校准');
        $this->assertSame('erp', $team['expert_code']);
        $this->assertSame(['mfg_quality'], array_column($team['members'], 'code'));
    }

    /** 字段阶段：子表单的列和判定公式都要送进提示词，否则模型只能现编 */
    public function test_baseline_text_carries_subform_columns_and_formulas(): void
    {
        $pack = $this->pack();
        $method = new ReflectionMethod(FieldsService::class, 'baselineFieldsText');
        $method->setAccessible(true);
        $text = $method->invoke($this->app->make(FieldsService::class), $pack, 'frm_x', '首件确认单');

        $this->assertStringContainsString('- 检验项目明细（code=items，type=subform，必填）', $text);
        $this->assertStringContainsString('  - 实测值（code=measured，type=number）', $text);
        $this->assertStringContainsString('，公式：SUM([fail_flag])', $text);
        $this->assertMatchesRegularExpression('/^  - 单项判定（code=item_result，type=input_text），公式：IF\(/mu', $text);

        // 没有公式、没有子表单的包，输出和原来一模一样
        $plain = KnowledgePack::fromArray(['modules' => [['key' => 'm', 'name' => '模块', 'priority' => 'core', 'forms' => [[
            'key' => 'frm_a', 'name' => '甲表', 'node_type' => 'form', 'fields' => [
                ['code' => 'a', 'label' => '名称', 'type' => 'input_text', 'required' => true, 'options' => []],
                ['code' => 'b', 'label' => '状态', 'type' => 'select', 'required' => false, 'options' => ['启用', '停用']],
            ]]]]]]);
        $this->assertSame(
            "- 名称（code=a，type=input_text，必填）\n- 状态（code=b，type=select），选项：启用/停用",
            $method->invoke($this->app->make(FieldsService::class), $plain, 'frm_a', '甲表'),
        );
    }

    public function test_no_form_trespasses_on_platform_features(): void
    {
        foreach ($this->pack()->forms() as $form) {
            $this->assertDoesNotMatchRegularExpression('/用户账号|账号管理|用户管理|角色管理|角色权限|权限矩阵|权限分配|数据权限|组织架构|登录/u', $form['name']);
        }
    }
}
