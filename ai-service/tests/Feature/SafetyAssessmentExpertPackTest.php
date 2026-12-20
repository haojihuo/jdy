<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 内置「安全评价机构与CRM」知识包的体检。
 *
 * 和前两份的差别在验收口径（需求说明书第 22 章）：
 *  - T01 一句话只说「安评机构加 CRM」时，给的是机构经营与项目交付的骨架，
 *    化学品 SDS、投标框架、项目成本、历史迁移这些条件模块不该冒出来；
 *  - T02 本机构人员一律引用平台成员 / 部门组件，客户联系人与外部专家是外部对象，
 *    不能做成成员字段，也不能反过来把编制人、审核人做成文本框；
 *  - 不自造审批 / 打印骨架编码。
 */
class SafetyAssessmentExpertPackTest extends TestCase
{
    use RefreshDatabase;

    /** 条件模块：客户答了相关问题才展开 */
    private const CONDITIONAL_MODULES = ['chemicals_sds', 'bidding_framework', 'project_cost', 'legacy_migration'];

    /** 通用业务链：一句话需求就该出现 */
    private const BASELINE_MODULES = [
        'crm_customer', 'crm_pipeline', 'contract_billing', 'intake_project', 'project_plan', 'qualification',
        'document_collection', 'drawings', 'site_survey', 'basis_methods', 'hazard_analysis',
        'findings_rectification', 'report_authoring', 'issuance_delivery', 'quality_improvement',
        'archives', 'disclosure', 'customer_service',
    ];

    private function expert(): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'safety_assessment')->first();

        $this->assertNotNull($expert, '内置安全评价机构专家没有被 seed 出来');

        return $expert;
    }

    public function test_seeded_pack_meets_the_acceptance_scale(): void
    {
        $pack = $this->expert()->knowledgePack();
        $stats = $pack->stats();

        // 需求说明书：20 个业务模块 / 40 张表单基线 / 45 条完整度规则
        $this->assertGreaterThanOrEqual(20, $stats['modules']);
        $this->assertGreaterThanOrEqual(40, $stats['forms']);
        $this->assertGreaterThanOrEqual(20, $stats['questions']);
        $this->assertGreaterThanOrEqual(45, $stats['rules']);
        $this->assertGreaterThanOrEqual(15, count($pack->glossary()));
        $this->assertGreaterThanOrEqual(8, $stats['data_flows']);
    }

    /** 验收用例 T01：一句话需求给业务骨架，不展开条件模块 */
    public function test_default_scope_is_the_agency_delivery_baseline(): void
    {
        $pack = $this->expert()->knowledgePack();
        $built = array_column($pack->modulesToBuild([]), 'key');

        sort($built);
        $expected = self::BASELINE_MODULES;
        sort($expected);
        $this->assertSame($expected, $built, '默认展开的模块不等于机构经营与交付的通用业务链');

        foreach (self::CONDITIONAL_MODULES as $key) {
            $this->assertNotContains($key, $built, "没问过就冒出了条件模块：{$key}");
        }

        $forms = 0;
        foreach ($pack->modulesToBuild([]) as $module) {
            $forms += count($pack->moduleForms($module));
        }

        $this->assertGreaterThanOrEqual(40, $forms, '通用业务链本身要撑得住 40 张表单的规模');
    }

    public function test_conditional_modules_appear_only_when_answered(): void
    {
        $pack = $this->expert()->knowledgePack();
        $built = array_column($pack->modulesToBuild(self::CONDITIONAL_MODULES), 'key');

        foreach (self::CONDITIONAL_MODULES as $key) {
            $this->assertContains($key, $built, "答了之后仍然没有展开模块：{$key}");
        }

        // 每个条件模块都要有追问能把它点亮
        foreach (self::CONDITIONAL_MODULES as $key) {
            $asked = false;
            foreach ($pack->questions() as $question) {
                if (in_array($key, $question['affects'] ?? [], true)) {
                    $asked = true;
                    break;
                }
            }
            $this->assertTrue($asked, "条件模块 {$key} 没有任何追问指向它，客户永远选不到");
        }
    }

    /** 形状体检：key 唯一、类型合法、选项只给支持选项的类型 */
    public function test_every_form_and_field_matches_the_contract(): void
    {
        $pack = $this->expert()->knowledgePack();

        $moduleKeys = array_column($pack->modules(), 'key');
        $this->assertSame(array_unique($moduleKeys), $moduleKeys, '模块 key 有重复');

        foreach ($pack->modules() as $module) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) $module['key']);
            $this->assertContains($module['priority'] ?? '', ['core', 'recommended', 'optional'], "模块 {$module['key']} 的 priority 不合法");
            $this->assertNotSame('', trim((string) ($module['purpose'] ?? '')), "模块 {$module['key']} 没有 purpose");
            $this->assertNotEmpty($module['regulation_refs'] ?? [], "模块 {$module['key']} 没有依据出处");
        }

        $formKeys = [];

        foreach ($pack->forms() as $form) {
            $key = $form['key'];

            $this->assertMatchesRegularExpression('/^frm_[a-z][a-z0-9_]*$/', $key);
            $this->assertNotContains($key, $formKeys, "表单 key 重复：{$key}");
            $formKeys[] = $key;

            $this->assertNotSame('', $form['name'], "表单 {$key} 没有名字");
            $this->assertContains($form['node_type'], ['form', 'flow_form']);
            $this->assertNotSame('', $form['purpose'], "表单 {$key} 没有 purpose");
            $this->assertGreaterThanOrEqual(5, count($form['fields']), "表单 {$key} 的字段基线少于 5 个");

            $codes = [];

            foreach ($form['fields'] as $field) {
                $code = $field['code'];
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code, "字段编码不合法：{$key}.{$code}");
                $this->assertNotContains($code, $codes, "字段编码重复：{$key}.{$code}");
                $codes[] = $code;

                $type = $field['type'];
                $this->assertTrue(FieldTypeVocabulary::isValid($type), "字段类型不在设计器词表里：{$key}.{$code} => {$type}");

                if ($field['options'] !== []) {
                    $this->assertTrue(FieldTypeVocabulary::supportsOptions($type), "类型 {$type} 不支持选项，但 {$key}.{$code} 给了 options");
                    $this->assertGreaterThanOrEqual(2, count($field['options']), "{$key}.{$code} 的选项少于 2 个");
                } elseif (FieldTypeVocabulary::supportsOptions($type)) {
                    $this->fail("选择型字段 {$key}.{$code} 没有给选项");
                }
            }
        }
    }

    /**
     * 验收用例 T02：本机构人员用成员组件，外部对象不用。
     *
     * 需求说明书反复强调「客户联系人、外部专家是外部业务对象，不混同内部成员」，
     * 以及「编制、校核、复核、签发代表专业责任，直接引用已有成员组件」。
     */
    public function test_internal_roles_use_member_components_and_external_parties_do_not(): void
    {
        $pack = $this->expert()->knowledgePack();

        $internalLabels = ['项目负责人', '法定项目组组长', '项目成员', '编制人', '复核人', '审查人', '签发人', '勘验', '到场人员', '跟进成员', '催收责任人', '归档人', '验收人'];
        $memberTypes = ['member_picker', 'member_multi'];

        foreach ($pack->forms() as $form) {
            foreach ($form['fields'] as $field) {
                $label = (string) $field['label'];
                $type = (string) $field['type'];

                // 客户方与外部专家的人名字段绝不能是成员组件
                if (str_contains($label, '客户') && (str_contains($label, '联系人') || str_contains($label, '收件人'))) {
                    $this->assertNotContains($type, $memberTypes, "{$form['key']}.{$field['code']}「{$label}」是客户方的人，不能用成员组件");
                }

                if ($field['code'] === 'expert_name') {
                    $this->assertSame('input_text', $type, '外部专家不是平台成员');
                }

                // 本机构的专业责任角色必须是成员组件
                foreach ($internalLabels as $word) {
                    if ($label === $word || ($word === '勘验' && $label === '实际到场人员')) {
                        $this->assertContains($type, $memberTypes, "{$form['key']}.{$field['code']}「{$label}」是本机构人员，必须用成员单选/多选");
                    }
                }
            }
        }

        // 承办部门用部门组件
        $project = $pack->form('frm_project');
        $this->assertNotNull($project);
        $department = collect($project['fields'])->firstWhere('code', 'department');
        $this->assertSame('department_picker', $department['type'] ?? null, '承办部门要用部门单选');
        $leader = collect($project['fields'])->firstWhere('code', 'legal_leader');
        $this->assertSame('member_picker', $leader['type'] ?? null, '法定项目组组长要单独关联成员');
    }

    /** approval_hint / print_hint 必须指向真实存在的骨架编码；本包不自造打印版式 */
    public function test_hints_point_at_real_patterns_and_no_invented_templates(): void
    {
        $pack = $this->expert()->knowledgePack();

        $this->assertSame([], $pack->printTemplates(), '需求说明书要求不虚构打印骨架编码，本包不应自带 print_templates');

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

            if ($form['node_type'] === 'flow_form') {
                $this->assertNotNull($form['approval_hint'], "flow_form 表单 {$form['key']} 没有审批骨架建议");
            }
        }
    }

    /**
     * 收费五类事实、整改四层、资料三类状态、报告版本这些「分开记」的要求，
     * 必须落在字段基线上，否则生成出来的系统又会用一个「已完成」把它们合并。
     */
    public function test_separated_facts_are_modelled_as_separate_fields(): void
    {
        $pack = $this->expert()->knowledgePack();

        $expect = [
            'frm_contract' => ['signing_party', 'assessed_party', 'paying_party', 'scope_lines'],
            'frm_receivable_plan' => ['planned_amount', 'due_amount', 'settled_amount', 'ar_status'],
            'frm_receipt' => ['allocations', 'unallocated_amount'],
            'frm_invoice' => ['red_flag', 'linked_receivable'],
            'frm_document_request' => ['necessity', 'provide_status'],
            'frm_document_review' => ['review_status', 'correction_status'],
            'frm_site_survey' => ['attendees', 'uncovered_areas', 'uncover_reason'],
            'frm_finding' => ['status', 'verification_method', 'target_state'],
            'frm_rectification_feedback' => ['customer_contact', 'reviewer', 'review_method', 'review_conclusion'],
            'frm_review_comment' => ['reviewed_version', 'modification_evidence', 'verifier', 'status'],
            'frm_report' => ['version_label', 'version_no', 'document_snapshot'],
            'frm_report_correction' => ['superseded_version', 'new_version', 'notify_targets'],
            'frm_archive_acceptance' => ['consistency_check', 'acceptance_result'],
            'frm_material' => ['quantity_assessed', 'quantity_basis'],
            'frm_hazard_parameter' => ['conflict_flag', 'resolution', 'source_location'],
        ];

        foreach ($expect as $formKey => $codes) {
            $form = $pack->form($formKey);
            $this->assertNotNull($form, "表单不存在：{$formKey}");
            $actual = array_column($form['fields'], 'code');

            foreach ($codes as $code) {
                $this->assertContains($code, $actual, "{$formKey} 缺字段 {$code}");
            }
        }

        // 整改状态要能分层显示：承诺、提交、待复核、通过、残余分别是不同状态值
        $status = collect($pack->form('frm_finding')['fields'])->firstWhere('code', 'status');
        foreach (['客户整改中', '反馈已提交', '待复核', '复核通过', '仍有残余问题'] as $value) {
            $this->assertContains($value, $status['options'], "问题状态少了「{$value}」这一层");
        }

        // 审校意见：仅回复「已修改」不能算关闭
        $commentStatus = collect($pack->form('frm_review_comment')['fields'])->firstWhere('code', 'status');
        $this->assertContains('已回复待复核', $commentStatus['options']);
        $this->assertContains('已关闭', $commentStatus['options']);
    }

    /** 每条数据流版式都要能在自己的数据源表单上展开成一张合法的图 */
    public function test_every_expert_data_flow_expands_into_a_publishable_graph(): void
    {
        $pack = $this->expert()->knowledgePack();
        $flows = $pack->dataFlows();
        $builder = new DataFlowBuilder;

        $this->assertGreaterThanOrEqual(8, count($flows));

        $datasets = [];

        foreach ($flows as $code => $flow) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code);
            $this->assertNotSame('', trim((string) ($flow['name'] ?? '')));
            $this->assertNotSame('', trim((string) ($flow['description'] ?? '')));
            $this->assertContains($flow['kind'] ?? '', ['report', 'alert']);
            $this->assertContains($flow['schedule'] ?? '', DataFlowBuilder::SCHEDULES, "数据流 {$code} 的调度预设不合法");
            $this->assertIsInt($flow['priority'] ?? null);

            $formKey = (string) ($flow['source']['form_key'] ?? '');
            $form = $pack->form($formKey);
            $this->assertNotNull($form, "数据流 {$code} 的数据源表单不存在：{$formKey}");

            $baseline = array_column($form['fields'], 'code');
            foreach ((array) ($flow['source']['slots'] ?? []) as $slot => $spec) {
                $this->assertContains($spec['code'] ?? '', $baseline, "数据流 {$code} 的槽位 {$slot} 指向了 {$formKey} 里没有的字段");
            }

            $fields = [];
            foreach ($form['fields'] as $i => $field) {
                $fields[] = ['id' => 'f'.$i, 'code' => $field['code'], 'label' => $field['label'], 'type' => $field['type'], 'parentId' => null];
            }

            $outcome = $builder->build($flow, [], $fields, 'col_'.$formKey, (string) $form['name']);
            $this->assertNotEmpty($outcome['data']['nodes'], "数据流 {$code} 展开不出图：".json_encode(array_column($outcome['notes'], 'message'), JSON_UNESCAPED_UNICODE));

            $report = DataFlowBuilder::validate($outcome['data'], (string) $flow['name']);
            $this->assertTrue($report->passed(), "数据流 {$code} 展开后的图不合法：".json_encode(array_column($report->errors(), 'message'), JSON_UNESCAPED_UNICODE));
            $this->assertNotEmpty(DataFlowBuilder::outputColumns($outcome['data']));

            $dataset = (string) ($flow['output']['dataset_name'] ?? '');
            $this->assertNotContains($dataset, $datasets, "两条数据流的输出数据集重名：{$dataset}");
            $datasets[] = $dataset;
        }
    }

    public function test_completeness_rules_reference_existing_things_in_non_optional_modules(): void
    {
        $pack = $this->expert()->knowledgePack();
        $moduleKeys = array_column($pack->modules(), 'key');

        $optionalForms = [];
        foreach ($pack->modules() as $module) {
            if (($module['priority'] ?? '') === 'optional') {
                foreach ($pack->moduleForms($module) as $form) {
                    $optionalForms[] = (string) $form['key'];
                }
            }
        }

        foreach ($pack->completenessRules() as $rule) {
            if ($rule['kind'] === 'module_required') {
                $this->assertContains($rule['module'], $moduleKeys, "完整度规则引用了不存在的模块：{$rule['module']}");
                $this->assertNotContains($rule['module'], self::CONDITIONAL_MODULES, "条件模块 {$rule['module']} 不该被 module_required 钉死");

                continue;
            }

            $this->assertSame('field_required', $rule['kind']);
            $form = $pack->form($rule['form']);
            $this->assertNotNull($form, "完整度规则引用了不存在的表单：{$rule['form']}");
            $this->assertContains($rule['code'], array_column($form['fields'], 'code'), "完整度规则引用了不存在的字段：{$rule['form']}.{$rule['code']}");
            $this->assertNotContains($rule['form'], $optionalForms, "字段规则挂在了可选模块的表单 {$rule['form']} 上");
        }
    }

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
            $this->assertGreaterThanOrEqual(2, count($question['options'] ?? []));
            $this->assertNotSame('', trim((string) ($question['why'] ?? '')), "追问 {$key} 没有推荐理由");

            $recommended = $question['recommended'] ?? null;
            $this->assertNotNull($recommended, "追问 {$key} 没有推荐答案");

            foreach (is_array($recommended) ? $recommended : [$recommended] as $choice) {
                $this->assertContains($choice, $question['options'], "追问 {$key} 的推荐答案不在选项里：{$choice}");
            }

            $this->assertNotEmpty($question['affects'] ?? [], "追问 {$key} 没说影响哪些模块");
            foreach ($question['affects'] as $affected) {
                $this->assertContains($affected, $moduleKeys, "追问 {$key} 的 affects 指向不存在的模块：{$affected}");
            }
        }

        $this->assertCount(count($pack->questions()), $pack->recommendedAnswers());
    }

    /** 路由线索：安评机构和企业安全生产是两位专家，not_for 要互相把对方摘出去 */
    public function test_routing_hints_separate_agency_from_enterprise_safety(): void
    {
        $agency = $this->expert();
        $enterprise = AiExpert::query()->whereNull('company_id')->where('code', 'safety_production')->first();
        $this->assertNotNull($enterprise);

        $agencyHints = $agency->routing_hints_json;
        $this->assertContains('安全评价机构', $agencyHints['keywords']);
        $this->assertContains('CRM', $agencyHints['keywords']);
        $this->assertNotEmpty(array_filter($agencyHints['not_for'], static fn (string $s): bool => str_contains($s, '安全生产管理')));

        $enterpriseHints = $enterprise->routing_hints_json;
        $this->assertNotEmpty(array_filter($enterpriseHints['not_for'], static fn (string $s): bool => str_contains($s, '安全评价机构')));

        $this->assertStringContainsString('不是受评企业', $agency->persona);
    }

    /** 三个内置专家共存，重复 seed 不堆版本 */
    public function test_reseeding_keeps_all_builtin_experts_at_one_version(): void
    {
        $this->expert();

        $codes = AiExpert::query()->whereNull('company_id')->pluck('code')->sort()->values()->all();
        // 后来又加了别的内置专家（质量、项目管理…），这里只钉住这三位都在，不钉总数
        foreach (['erp', 'safety_assessment', 'safety_production'] as $code) {
            $this->assertContains($code, $codes, "内置专家 {$code} 没有被 seed 出来");
        }

        $this->seed(AiExpertSeeder::class);

        foreach (AiExpert::query()->whereNull('company_id')->get() as $expert) {
            $this->assertSame(1, $expert->currentPack()->version, "专家 {$expert->code} 被重复 seed 堆了版本");
        }
    }
}
