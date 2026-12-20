<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertService;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 内置安全生产知识包的体检。
 *
 * 这份 JSON 是手写的几千行，决定了「一句话生成安全生产管理系统」的上限。它一旦
 * 有形状错误（字段类型拼错、approval_hint 指向不存在的骨架、完整度规则引用了已经
 * 改名的表单），生成时不会报错，只会安静地少做一块 —— 而那正是最难发现的失败。
 *
 * 所以这里逐项对着契约验一遍，并钉住规模下限：验收标准是 ≥12 模块 / ≥45 表单，
 * 知识包本身要先撑得住这个量。
 */
class SafetyExpertPackTest extends TestCase
{
    use RefreshDatabase;

    private function expert(): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'safety_production')->first();

        $this->assertNotNull($expert, '内置安全生产专家没有被 seed 出来');

        return $expert;
    }

    public function test_seeded_pack_meets_the_acceptance_scale(): void
    {
        $pack = $this->expert()->knowledgePack();
        $stats = $pack->stats();

        // 验收口径：≥12 模块 / ≥45 表单
        $this->assertGreaterThanOrEqual(12, $stats['modules']);
        $this->assertGreaterThanOrEqual(45, $stats['forms']);
        $this->assertGreaterThanOrEqual(8, $stats['questions']);
        $this->assertGreaterThanOrEqual(30, $stats['rules']);
        $this->assertGreaterThanOrEqual(10, count($pack->glossary()));
        $this->assertGreaterThanOrEqual(6, $stats['print_templates']);
        $this->assertGreaterThanOrEqual(8, $stats['data_flows']);
    }

    /**
     * 只答「核心的都要」时也能撑住 12 个模块。
     *
     * optional 模块要靠客户答对问题才展开，所以规模下限必须由 core + recommended
     * 撑起来，不能指望客户一定选了涉化。
     */
    public function test_core_modules_alone_cover_the_acceptance_scale(): void
    {
        $pack = $this->expert()->knowledgePack();
        $built = $pack->modulesToBuild([]);

        $this->assertGreaterThanOrEqual(12, count($built));

        $forms = 0;
        foreach ($built as $module) {
            $forms += count($pack->moduleForms($module));
        }

        $this->assertGreaterThanOrEqual(45, $forms);
    }

    /** 涉化企业答完之后才拿到危化品模块，这是 optional 的意义 */
    public function test_optional_modules_appear_only_when_answered(): void
    {
        $pack = $this->expert()->knowledgePack();

        $without = array_column($pack->modulesToBuild([]), 'key');
        $with = array_column($pack->modulesToBuild(['hazchem_management']), 'key');

        $this->assertNotContains('hazchem_management', $without);
        $this->assertContains('hazchem_management', $with);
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
     * approval_hint / print_hint 必须指向真实存在的骨架编码。
     *
     * 指错了不会报错，只会让产物阶段退回默认选型 —— 于是精心挑的四级作业票审批
     * 就悄悄变成了一级审批。
     */
    public function test_hints_point_at_real_patterns(): void
    {
        $pack = $this->expert()->knowledgePack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $approvals = array_keys($catalog->approvalPatterns());
        $prints = array_keys($catalog->printPatterns());

        foreach ($this->expert()->knowledgePack()->forms() as $form) {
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
     * 行业版式必须真的能展开成一份可打印的网格。
     *
     * 告知卡如果被当成物料标签、协议如果被当成带明细的单据，印出来就是错的。
     * 这里用知识包里的字段基线去铺每一张行业纸，确认不会铺出空页。
     */
    public function test_industry_print_templates_actually_lay_out(): void
    {
        $pack = $this->expert()->knowledgePack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $builder = new PrintTemplateBuilder;

        $samples = [
            'risk_notice_card' => 'frm_risk_notice',
            'notice_board' => 'frm_risk_notice_board',
            'agreement_document' => 'frm_safety_agreement',
            'notice_letter' => 'frm_employee_risk_letter',
        ];

        foreach ($samples as $code => $formKey) {
            $pattern = $catalog->print($code);
            $this->assertNotNull($pattern, "行业版式 {$code} 没有进菜单");

            $form = $pack->form($formKey);
            $this->assertNotNull($form);
            $this->assertSame($code, $form['print_hint']);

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

            $outcome = $builder->build($pattern, [
                'titleText' => $form['name'],
                'headerFieldKeys' => array_column($fields, 'code'),
            ], $fields, $form['name']);

            $this->assertNotEmpty($outcome['data']['cells'], "{$code} 展开出来是空页");
            $this->assertTrue(
                PrintTemplateBuilder::validate($outcome['data'], $form['name'])->passed(),
                "{$code} 展开后的网格不合法",
            );
        }
    }

    /**
     * 每条数据流版式都要能在自己的数据源表单上展开成一张合法的图。
     *
     * 这一类错误特别阴：版式里把「复审到期日」写成「到期日」，生成时安安静静少一条流，
     * 客户看到的是「怎么没有证书到期预警」，而不是任何一条报错。所以拿字段基线把每条流
     * 都铺一遍，槽位对不上、列名在链路上接不住、sum 落在文本列上，都在这里拦住。
     */
    public function test_every_expert_data_flow_expands_into_a_publishable_graph(): void
    {
        $pack = $this->expert()->knowledgePack();
        $flows = $pack->dataFlows();
        $builder = new DataFlowBuilder;

        $this->assertGreaterThanOrEqual(8, count($flows));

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

            // 槽位给的 code 必须真的在字段基线里 —— 靠标签兜底能跑，但那是运气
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

            // 输出一列都没有的流建出来也是空表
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
     * 每个追问都要有推荐答案与理由。
     *
     * 「全部采用推荐」是这套交互的核心：客户根本不知道该选 ERP 还是离散型 ERP，
     * 少一个推荐答案就断在那一题上。
     */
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

            // 推荐答案必须是选项里的值，否则「一键采用」会填进一个不存在的答案
            $recommended = $question['recommended'] ?? null;
            $this->assertNotNull($recommended, "追问 {$key} 没有推荐答案");

            foreach (is_array($recommended) ? $recommended : [$recommended] as $choice) {
                $this->assertContains($choice, $question['options'], "追问 {$key} 的推荐答案不在选项里：{$choice}");
            }

            foreach ($question['affects'] ?? [] as $affected) {
                $this->assertContains($affected, $moduleKeys, "追问 {$key} 的 affects 指向不存在的模块：{$affected}");
            }
        }

        // 一键采用推荐要能一次答完所有问题
        $this->assertCount(count($pack->questions()), $pack->recommendedAnswers());
    }

    /** 重复 seed 不该堆版本，也不该把手工改过的那版顶掉 */
    public function test_reseeding_is_idempotent_and_respects_manual_edits(): void
    {
        $expert = $this->expert();
        $this->assertSame(1, $expert->currentPack()->version);

        $this->seed(AiExpertSeeder::class);
        $this->assertSame(1, $expert->refresh()->currentPack()->version);

        // 模拟运维在平台上手工改了一版（created_by 非空）
        app(ExpertService::class)->publishPack($expert, ['modules' => []], 42);

        $this->seed(AiExpertSeeder::class);

        $current = $expert->refresh()->currentPack();
        $this->assertSame(2, $current->version, '手工修订过的知识包不该被 seed 覆盖');
        $this->assertSame(42, $current->created_by);
    }
}
