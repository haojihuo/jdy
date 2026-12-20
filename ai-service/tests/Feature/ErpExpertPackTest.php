<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertService;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 内置 ERP 知识包的体检。
 *
 * 和安全生产那一份的差别在验收口径：ERP 的默认形态是**商贸底座**，不是制造。
 * 客户说「我们只买进卖出」时冒出 BOM 和工序报工，是这份知识包最致命的失败 ——
 * 它不会报错，只会让客户觉得这套系统不懂自己的生意。所以这里除了形状校验，
 * 还要钉死「默认出什么、答了才出什么」。
 */
class ErpExpertPackTest extends TestCase
{
    use RefreshDatabase;

    /** 制造链模块：只有客户答了相关问题才该展开 */
    private const MANUFACTURING_MODULES = [
        'product_engineering',
        'routing_resources',
        'production',
        'quality',
        'costing',
        'traceability',
    ];

    private function expert(): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'erp')->first();

        $this->assertNotNull($expert, '内置 ERP 专家没有被 seed 出来');

        return $expert;
    }

    public function test_seeded_pack_meets_the_acceptance_scale(): void
    {
        $pack = $this->expert()->knowledgePack();
        $stats = $pack->stats();

        // 批次 1 验收口径：≥14 模块 / ≥50 表单
        $this->assertGreaterThanOrEqual(14, $stats['modules']);
        $this->assertGreaterThanOrEqual(50, $stats['forms']);
        $this->assertGreaterThanOrEqual(15, $stats['questions']);
        $this->assertGreaterThanOrEqual(50, $stats['rules']);
        $this->assertGreaterThanOrEqual(15, count($pack->glossary()));
        $this->assertGreaterThanOrEqual(10, $stats['data_flows']);
    }

    /**
     * 不答任何问题时，默认形态必须正好是商贸底座。
     *
     * 对应验收用例 T01：「我们只买进卖出，不生产」不应该生成 BOM 和报工。
     * core + recommended 刻意只放了需求说明书里的商贸基线
     * （组织/基础资料/销售/采购/库存/结算/分析/集成）。
     */
    public function test_default_scope_is_the_trading_baseline(): void
    {
        $pack = $this->expert()->knowledgePack();
        $built = array_column($pack->modulesToBuild([]), 'key');

        sort($built);
        $this->assertSame([
            'analytics',
            'integration',
            'inventory',
            'master_data',
            'org_control',
            'purchasing',
            'sales',
            'settlement',
        ], $built, '默认展开的模块不等于商贸基线');

        foreach (self::MANUFACTURING_MODULES as $key) {
            $this->assertNotContains($key, $built, "没问过就冒出了制造模块：{$key}");
        }

        $forms = 0;
        foreach ($pack->modulesToBuild([]) as $module) {
            $forms += count($pack->moduleForms($module));
        }

        // 商贸闭环本身也要撑得住规模，不能只剩几张空壳表
        $this->assertGreaterThanOrEqual(30, $forms);
    }

    /** 答了制造相关问题之后，离散 MTO 那条链才整条出来（验收用例 T16） */
    public function test_manufacturing_chain_appears_only_when_answered(): void
    {
        $pack = $this->expert()->knowledgePack();

        $built = array_column($pack->modulesToBuild(self::MANUFACTURING_MODULES), 'key');

        foreach (self::MANUFACTURING_MODULES as $key) {
            $this->assertContains($key, $built, "答了之后仍然没有展开模块：{$key}");
        }

        $this->assertGreaterThanOrEqual(14, count($built));
    }

    /**
     * 形状体检：key 唯一、类型合法、选项只给支持选项的类型。
     *
     * 这些错在生成时都不会抛异常，只会让某张表单少一个字段或者多一个打不开的节点。
     */
    public function test_every_form_and_field_matches_the_contract(): void
    {
        $pack = $this->expert()->knowledgePack();

        $moduleKeys = array_column($pack->modules(), 'key');
        $this->assertSame(array_unique($moduleKeys), $moduleKeys, '模块 key 有重复');

        foreach ($pack->modules() as $module) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) $module['key']);
            $this->assertContains(
                $module['priority'] ?? '',
                ['core', 'recommended', 'optional'],
                "模块 {$module['key']} 的 priority 不合法",
            );
            $this->assertNotSame('', trim((string) ($module['purpose'] ?? '')), "模块 {$module['key']} 没有 purpose");
        }

        $formKeys = [];

        foreach ($pack->forms() as $form) {
            $key = $form['key'];

            $this->assertMatchesRegularExpression('/^frm_[a-z][a-z0-9_]*$/', $key);
            $this->assertNotContains($key, $formKeys, "表单 key 重复：{$key}");
            $formKeys[] = $key;

            $this->assertNotSame('', $form['name'], "表单 {$key} 没有名字");
            $this->assertContains($form['node_type'], ['form', 'flow_form']);
            $this->assertNotSame('', $form['purpose'], "表单 {$key} 没有 purpose，生成字段时缺上下文");

            $fields = $form['fields'];
            $this->assertGreaterThanOrEqual(5, count($fields), "表单 {$key} 的字段基线少于 5 个，起不到下限的作用");

            $codes = [];

            foreach ($fields as $field) {
                $code = $field['code'];
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code, "字段编码不合法：{$key}.{$code}");
                $this->assertNotContains($code, $codes, "字段编码重复：{$key}.{$code}");
                $codes[] = $code;

                $type = $field['type'];
                $this->assertTrue(
                    FieldTypeVocabulary::isValid($type),
                    "字段类型不在设计器词表里：{$key}.{$code} => {$type}",
                );

                if ($field['options'] !== []) {
                    $this->assertTrue(
                        FieldTypeVocabulary::supportsOptions($type),
                        "类型 {$type} 不支持选项，但 {$key}.{$code} 给了 options",
                    );
                }
            }
        }
    }

    /**
     * 每张交易单据都要有状态字段。
     *
     * 需求说明书第 9 章要求审批、执行、过账三类状态分开存。知识包管不了运行时，
     * 但至少能保证「会产生库存事件的单据」在字段基线里带着过账状态 ——
     * 少了它，生成出来的系统会把审批通过当成已入库。
     */
    public function test_stock_moving_documents_carry_a_post_status(): void
    {
        $pack = $this->expert()->knowledgePack();

        $stockMoving = [
            'frm_stock_in',
            'frm_stock_out',
            'frm_goods_receipt',
            'frm_delivery_note',
            'frm_material_issue',
            'frm_production_receipt',
        ];

        foreach ($stockMoving as $formKey) {
            $form = $pack->form($formKey);
            $this->assertNotNull($form, "表单不存在：{$formKey}");
            $this->assertContains(
                'post_status',
                array_column($form['fields'], 'code'),
                "会动库存的单据 {$formKey} 没有过账状态字段",
            );
        }
    }

    /** approval_hint / print_hint 必须指向真实存在的骨架编码 */
    public function test_hints_point_at_real_patterns(): void
    {
        $pack = $this->expert()->knowledgePack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $approvals = array_keys($catalog->approvalPatterns());
        $prints = array_keys($catalog->printPatterns());

        foreach ($pack->forms() as $form) {
            if ($form['approval_hint'] !== null) {
                $this->assertContains($form['approval_hint'], $approvals, "表单 {$form['key']} 的审批骨架不存在");
            }

            if ($form['print_hint'] !== null) {
                $this->assertContains($form['print_hint'], $prints, "表单 {$form['key']} 的打印骨架不存在");
            }

            // 带审批流的表单必须指定审批骨架，否则等于白标 flow_form
            if ($form['node_type'] === 'flow_form') {
                $this->assertNotNull($form['approval_hint'], "flow_form 表单 {$form['key']} 没有审批骨架建议");
            }
        }
    }

    /**
     * 每条数据流版式都要能在自己的数据源表单上展开成一张合法的图。
     *
     * 槽位写错字段名时生成不会报错，只会安静地少一条流，客户看到的是
     * 「怎么没有账龄分析」。所以拿字段基线把每条流都铺一遍。
     */
    public function test_every_expert_data_flow_expands_into_a_publishable_graph(): void
    {
        $pack = $this->expert()->knowledgePack();
        $flows = $pack->dataFlows();
        $builder = new DataFlowBuilder;

        $this->assertGreaterThanOrEqual(10, count($flows));

        $datasets = [];

        foreach ($flows as $code => $flow) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code);
            $this->assertNotSame('', trim((string) ($flow['name'] ?? '')), "数据流 {$code} 没有名字");
            $this->assertNotSame('', trim((string) ($flow['description'] ?? '')), "数据流 {$code} 没有说明，前端列表里等于一行空白");
            $this->assertContains($flow['kind'] ?? '', ['report', 'alert'], "数据流 {$code} 的 kind 不合法");
            $this->assertContains(
                $flow['schedule'] ?? '',
                DataFlowBuilder::SCHEDULES,
                "数据流 {$code} 的调度预设不在 datafactory 认的 preset_key 里",
            );
            $this->assertIsInt($flow['priority'] ?? null, "数据流 {$code} 没有 priority，额度不够时不知道砍谁");

            $formKey = (string) ($flow['source']['form_key'] ?? '');
            $form = $pack->form($formKey);
            $this->assertNotNull($form, "数据流 {$code} 的数据源表单不存在：{$formKey}");

            $baseline = array_column($form['fields'], 'code');
            foreach ((array) ($flow['source']['slots'] ?? []) as $slot => $spec) {
                $this->assertContains(
                    $spec['code'] ?? '',
                    $baseline,
                    "数据流 {$code} 的槽位 {$slot} 指向了 {$formKey} 里没有的字段",
                );
            }

            $fields = [];
            foreach ($form['fields'] as $i => $field) {
                $fields[] = [
                    'id' => 'f'.$i,
                    'code' => $field['code'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'parentId' => null,
                ];
            }

            $outcome = $builder->build($flow, [], $fields, 'col_'.$formKey, (string) $form['name']);

            $this->assertNotEmpty(
                $outcome['data']['nodes'],
                "数据流 {$code} 展开不出图：".json_encode(array_column($outcome['notes'], 'message'), JSON_UNESCAPED_UNICODE),
            );

            $report = DataFlowBuilder::validate($outcome['data'], (string) $flow['name']);
            $this->assertTrue(
                $report->passed(),
                "数据流 {$code} 展开后的图不合法：".json_encode(array_column($report->errors(), 'message'), JSON_UNESCAPED_UNICODE),
            );

            $this->assertNotEmpty(DataFlowBuilder::outputColumns($outcome['data']), "数据流 {$code} 一列输出都没有");

            $dataset = (string) ($flow['output']['dataset_name'] ?? '');
            $this->assertNotContains($dataset, $datasets, "两条数据流的输出数据集重名：{$dataset}");
            $datasets[] = $dataset;
        }
    }

    /** 完整度规则引用的模块与字段必须真的存在，否则永远算缺项、分数永远上不去 */
    public function test_completeness_rules_reference_existing_things(): void
    {
        $pack = $this->expert()->knowledgePack();
        $moduleKeys = array_column($pack->modules(), 'key');

        foreach ($pack->completenessRules() as $rule) {
            if ($rule['kind'] === 'module_required') {
                $this->assertContains($rule['module'], $moduleKeys, "完整度规则引用了不存在的模块：{$rule['module']}");

                continue;
            }

            $this->assertSame('field_required', $rule['kind']);
            $form = $pack->form($rule['form']);
            $this->assertNotNull($form, "完整度规则引用了不存在的表单：{$rule['form']}");
            $this->assertContains(
                $rule['code'],
                array_column($form['fields'], 'code'),
                "完整度规则引用了不存在的字段：{$rule['form']}.{$rule['code']}",
            );
        }
    }

    /**
     * field_required 只能挂在必出模块的表单上。
     *
     * completeness_rules 是静态的，挂在 optional 模块的表单上时，纯商贸客户会因为
     * 「没有生产领料单」被永远判为缺项 —— 分数一旦永远上不去，所有人都不再看它。
     * module_required 没有这个问题：CompletenessRule 对未选中的 optional 模块会跳过。
     */
    public function test_field_rules_never_depend_on_optional_modules(): void
    {
        $pack = $this->expert()->knowledgePack();

        $optionalForms = [];
        foreach ($pack->modules() as $module) {
            if (($module['priority'] ?? '') !== 'optional') {
                continue;
            }

            foreach ($pack->moduleForms($module) as $form) {
                $optionalForms[] = (string) $form['key'];
            }
        }

        foreach ($pack->completenessRules() as $rule) {
            if (($rule['kind'] ?? '') !== 'field_required') {
                continue;
            }

            $this->assertNotContains(
                $rule['form'],
                $optionalForms,
                "字段规则挂在了可选模块的表单 {$rule['form']} 上，商贸客户会被永远判为缺项",
            );
        }
    }

    /** 每个追问都要有推荐答案与理由，「一键采用推荐」才走得完 */
    public function test_every_question_carries_a_recommendation(): void
    {
        $pack = $this->expert()->knowledgePack();
        $moduleKeys = array_column($pack->modules(), 'key');
        $keys = [];

        foreach ($pack->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $this->assertNotSame('', $key);
            $this->assertNotContains($key, $keys, "追问 key 重复：{$key}");
            $keys[] = $key;

            $this->assertNotSame('', trim((string) ($question['title'] ?? '')));
            $this->assertContains($question['type'] ?? '', ['single', 'multiple'], "追问 {$key} 的类型不合法");
            $this->assertGreaterThanOrEqual(2, count($question['options'] ?? []), "追问 {$key} 的选项少于 2 个");
            $this->assertNotSame('', trim((string) ($question['why'] ?? '')), "追问 {$key} 没有推荐理由");

            $recommended = $question['recommended'] ?? null;
            $this->assertNotNull($recommended, "追问 {$key} 没有推荐答案");

            foreach (is_array($recommended) ? $recommended : [$recommended] as $choice) {
                $this->assertContains($choice, $question['options'], "追问 {$key} 的推荐答案不在选项里：{$choice}");
            }

            foreach ($question['affects'] ?? [] as $affected) {
                $this->assertContains($affected, $moduleKeys, "追问 {$key} 的 affects 指向不存在的模块：{$affected}");
            }
        }

        $this->assertCount(count($pack->questions()), $pack->recommendedAnswers());
    }

    /** 两个内置专家要能共存，重复 seed 不堆版本，也不顶掉手工改过的那版 */
    public function test_reseeding_keeps_both_builtin_experts_at_one_version(): void
    {
        $erp = $this->expert();

        $safety = AiExpert::query()->whereNull('company_id')->where('code', 'safety_production')->first();
        $this->assertNotNull($safety, '加了 ERP 专家之后，安全生产专家不该消失');

        $this->assertSame(1, $erp->currentPack()->version);
        $this->assertSame(1, $safety->currentPack()->version);

        $this->seed(AiExpertSeeder::class);

        $this->assertSame(1, $erp->refresh()->currentPack()->version);
        $this->assertSame(1, $safety->refresh()->currentPack()->version);

        // 模拟运维在平台上手工改了一版（created_by 非空）
        app(ExpertService::class)->publishPack($erp, ['modules' => []], 42);

        $this->seed(AiExpertSeeder::class);

        $current = $erp->refresh()->currentPack();
        $this->assertSame(2, $current->version, '手工修订过的知识包不该被 seed 覆盖');
        $this->assertSame(42, $current->created_by);
    }
}
