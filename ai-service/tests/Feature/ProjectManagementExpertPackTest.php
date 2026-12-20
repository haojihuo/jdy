<?php

namespace Tests\Feature;

use App\Domain\Expert\ExpertRouter;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\TeamPackComposer;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 内置「项目管理（研发与交付）」知识包的体检（设计见 product/49）。
 *
 * 守的几件事：
 *  - 一句「要个项目管理系统」默认铺 40~60 张（标准档），项目集、代码登记、实施与服务答了才展开；
 *  - 按《建表与业务配置手册》：预计总工时、任务进度、逾期、风险分与等级、有效工时、批准预算这些公式
 *    能被平台公式翻译器原样吃下，默认值能落到字段上，一条都不丢；
 *  - 派活 / 告知 / 会签 / 往上审批分得清：向下发起的流程表单不硬套只会往上走的审批骨架；
 *  - 生成规则（G 编号）字段映射写全：目标单的必填字段都有来源或默认值，默认值在选项里；
 *  - 周报、验收单、变更单、发布单四张自带版式的槽位都能落到字段上；
 *  - 报表与预警都能展开成合法的数据流图，甘特 / 燃尽 / 看板用替代报表而不是假装有；
 *  - 路由线索认得「禅道」「提个 bug」「派活」，不把施工造价、安评机构项目揽过来。
 */
class ProjectManagementExpertPackTest extends TestCase
{
    use RefreshDatabase;

    private const OPTIONAL_MODULES = ['implementation', 'program', 'code_trace'];

    private const DEFAULT_MODULES = [
        'project_setup', 'requirement', 'plan_schedule', 'task', 'timesheet', 'risk_issue', 'testing',
        'defect', 'release', 'acceptance', 'reporting', 'iteration', 'contract', 'cost',
    ];

    private function expert(): AiExpert
    {
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'project_management')->first();
        $this->assertNotNull($expert, '内置项目管理专家没有被 seed 出来');

        return $expert;
    }

    /** 知识包原文（带 formula / children / flow_hint / doc_gen 这些契约外标注） */
    private function raw(): array
    {
        return json_decode((string) file_get_contents(resource_path('experts/project_management.json')), true);
    }

    /** @return array<string, array<string, mixed>> form key => form（原文） */
    private function rawForms(): array
    {
        $forms = [];

        foreach ($this->raw()['modules'] as $module) {
            foreach ($module['forms'] as $form) {
                $forms[$form['key']] = $form;
            }
        }

        return $forms;
    }

    public function test_seeded_pack_meets_the_standard_scale(): void
    {
        $pack = $this->expert()->knowledgePack();
        $stats = $pack->stats();

        $this->assertGreaterThanOrEqual(15, $stats['modules']);
        $this->assertGreaterThanOrEqual(50, $stats['forms']);
        $this->assertGreaterThanOrEqual(12, $stats['questions']);
        $this->assertGreaterThanOrEqual(80, $stats['rules']);
        $this->assertGreaterThanOrEqual(25, count($pack->glossary()));
        $this->assertGreaterThanOrEqual(25, $stats['data_flows']);
        $this->assertCount(4, $pack->printTemplates());
    }

    /** 一句话需求：默认核心 + 推荐模块，落在标准档 40~60 之间；可选模块不冒出来 */
    public function test_default_scope_is_the_rd_delivery_baseline_within_the_standard_tier(): void
    {
        $pack = $this->expert()->knowledgePack();
        $modules = $pack->modulesToBuild([]);
        $built = array_column($modules, 'key');

        $expected = self::DEFAULT_MODULES;
        sort($expected);
        sort($built);
        $this->assertSame($expected, $built);

        $forms = 0;
        foreach ($modules as $module) {
            $forms += count($pack->moduleForms($module));
        }

        $this->assertGreaterThanOrEqual(40, $forms);
        $this->assertLessThanOrEqual(60, $forms);
    }

    public function test_optional_modules_appear_only_when_answered_and_each_is_reachable(): void
    {
        $pack = $this->expert()->knowledgePack();
        $built = array_column($pack->modulesToBuild(self::OPTIONAL_MODULES), 'key');

        foreach (self::OPTIONAL_MODULES as $key) {
            $this->assertContains($key, $built, "答了之后仍然没有展开模块：{$key}");

            $asked = array_filter($pack->questions(), static fn (array $q): bool => in_array($key, $q['affects'] ?? [], true));
            $this->assertNotEmpty($asked, "可选模块 {$key} 没有任何追问指向它，客户永远选不到");
        }
    }

    public function test_every_form_and_field_matches_the_contract(): void
    {
        $pack = $this->expert()->knowledgePack();
        $formKeys = [];
        $formNames = [];

        foreach ($pack->modules() as $module) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', (string) $module['key']);
            $this->assertContains($module['priority'] ?? '', ['core', 'recommended', 'optional']);
            $this->assertNotEmpty($module['regulation_refs'] ?? []);
        }

        foreach ($pack->forms() as $form) {
            $key = $form['key'];
            $this->assertMatchesRegularExpression('/^frm_[a-z][a-z0-9_]*$/', $key);
            $this->assertNotContains($key, $formKeys, "表单 key 重复：{$key}");
            $this->assertNotContains($form['name'], $formNames, "表单名重复：{$form['name']}");
            $formKeys[] = $key;
            $formNames[] = $form['name'];
            $this->assertContains($form['node_type'], ['form', 'flow_form']);
            $this->assertGreaterThanOrEqual(5, count($form['fields']), "表单 {$key} 的字段基线少于 5 个");

            $codes = [];
            foreach ($form['fields'] as $field) {
                $code = $field['code'];
                $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $code);
                $this->assertNotContains($code, $codes, "字段编码重复：{$key}.{$code}");
                $codes[] = $code;
                $this->assertTrue(FieldTypeVocabulary::isValid($field['type']), "{$key}.{$code} 类型不合法");

                if ($field['options'] !== []) {
                    $this->assertTrue(FieldTypeVocabulary::supportsOptions($field['type']));
                    $this->assertGreaterThanOrEqual(2, count($field['options']));
                } elseif (FieldTypeVocabulary::supportsOptions($field['type'])) {
                    $this->fail("选择型字段 {$key}.{$code} 没有给选项");
                }
            }
        }

        // 子表的列与 select_data 的指向（契约外标注）也要合法
        $raw = $this->rawForms();
        $optionalForms = [];
        foreach ($this->raw()['modules'] as $module) {
            if ($module['priority'] === 'optional') {
                $optionalForms = array_merge($optionalForms, array_column($module['forms'], 'key'));
            }
        }
        foreach ($raw as $key => $form) {
            foreach ($form['fields'] as $field) {
                foreach ($field['children'] ?? [] as $child) {
                    $this->assertSame('subform', $field['type']);
                    $this->assertTrue(FieldTypeVocabulary::isValid($child['type']));
                    $this->assertTrue(FieldTypeVocabulary::canBeSubformChild($child['type']));
                }
                if (isset($field['numbering'])) {
                    $this->assertSame('serial_number', $field['type']);
                    $this->assertMatchesRegularExpression('/^[A-Z]{3}-YYYYMM-0001$/', $field['numbering'], "{$key} 编号规则不是手册的 前缀-YYYYMM-0001");
                }
                if (isset($field['ref'])) {
                    $this->assertSame('select_data', $field['type'], "{$key}.{$field['code']} 有 ref 但不是 select_data");
                    $this->assertArrayHasKey($field['ref'], $raw, "{$key}.{$field['code']} 指向不存在的表单 {$field['ref']}");
                    $this->assertSame($raw[$field['ref']]['name'], $field['ref_name']);
                    // 默认目录里的表不指向可选模块的表，否则「选一张带上它关联的表」会把可选模块连带拉进来
                    if (! in_array($key, $optionalForms, true)) {
                        $this->assertNotContains($field['ref'], $optionalForms, "{$key}.{$field['code']} 指向了可选模块的表单");
                    }
                }
            }
        }
    }

    /** 公式：平台公式翻译器能原样吃下，一条都不丢 */
    public function test_every_field_formula_survives_the_platform_formula_normalizer(): void
    {
        $count = 0;

        foreach ($this->rawForms() as $key => $form) {
            $hasFormula = false;
            $nodes = [];

            foreach ($form['fields'] as $field) {
                $hasFormula = $hasFormula || isset($field['formula']) || array_filter($field['children'] ?? [], static fn (array $c): bool => isset($c['formula'])) !== [];
                $nodes[] = $this->aiNode($field);
            }

            if (! $hasFormula && ! $this->hasDefault($form['fields'])) {
                continue;
            }

            $result = (new FieldNormalizer)->normalize($nodes);
            $dropped = array_filter($result['notes'], static fn (array $n): bool => str_starts_with((string) $n['code'], 'field.formula.') && $n['level'] !== 'info');
            $badDefaults = array_filter($result['notes'], static fn (array $n): bool => (string) $n['code'] === 'field.default.ignored');
            $this->assertSame([], array_values($badDefaults), "表单 {$key} 有默认值落不下：".json_encode(array_column($badDefaults, 'message'), JSON_UNESCAPED_UNICODE));
            $this->assertSame([], array_values($dropped), "表单 {$key} 有公式被丢弃：".json_encode(array_column($dropped, 'message'), JSON_UNESCAPED_UNICODE));

            foreach ($form['fields'] as $field) {
                if (isset($field['formula'])) {
                    $count++;
                    $out = collect($result['fields'])->firstWhere('label', $field['label']);
                    $this->assertNotEmpty($out['specialSettings']['defaultFormulaText'] ?? null, "{$key}.{$field['code']} 的公式没有落到字段上");
                }
            }
        }

        $this->assertGreaterThanOrEqual(40, $count);
    }

    /** 默认值（手册第 2 章的「默认」列）一个个落到 specialSettings 上 */
    public function test_manual_defaults_land_on_fields(): void
    {
        $forms = $this->rawForms();
        $settings = function (string $form, string $code) use ($forms): array {
            $nodes = array_map(fn (array $f): array => $this->aiNode($f), $forms[$form]['fields']);
            $label = collect($forms[$form]['fields'])->firstWhere('code', $code)['label'];

            return collect((new FieldNormalizer)->normalize($nodes)['fields'])->firstWhere('label', $label)['specialSettings'] ?? [];
        };

        $this->assertSame('草稿', $settings('frm_requirement', 'status')['defaultValue'] ?? null);
        $this->assertSame('中', $settings('frm_requirement', 'priority')['defaultValue'] ?? null);
        $this->assertSame('待接收', $settings('frm_task', 'status')['defaultValue'] ?? null);
        $this->assertSame(1, $settings('frm_task', 'weight')['defaultValue'] ?? null);
        $this->assertSame('一般', $settings('frm_defect', 'severity')['defaultValue'] ?? null);
        $this->assertTrue($settings('frm_timesheet', 'reporter')['defaultCurrentAccount'] ?? false);
        $this->assertTrue($settings('frm_defect', 'found_at')['defaultCurrentTime'] ?? false);
    }

    /** 关键算法写对：工时合计、进度、逾期、风险值、兑现率 */
    public function test_key_formulas_follow_the_spec(): void
    {
        $forms = $this->rawForms();
        $formula = static function (string $form, string $code) use ($forms): string {
            foreach ($forms[$form]['fields'] as $field) {
                if ($field['code'] === $code) {
                    return (string) ($field['formula'] ?? '');
                }
            }

            return '';
        };

        // K12 / K13：预计总工时 = 实耗 + 剩余；进度已取消为 0、已完成 100、未完成最多 99（选项比较用标签）
        $this->assertSame('[spent_hours]+[remaining_hours]', $formula('frm_task', 'forecast_total'));
        $progress = $formula('frm_task', 'progress_pct');
        $this->assertStringContainsString('[status]="已取消"', $progress);
        $this->assertStringContainsString('[status]="已完成",100', $progress);
        $this->assertStringContainsString('>99,99', $progress);
        // K07：未完结看今天、完结看实际完成日，最小 0
        $this->assertStringContainsString('DATEDIFF(TODAY(),[plan_finish])', $formula('frm_task', 'overdue_days'));
        $this->assertStringContainsString('DATEDIFF([actual_finish],[plan_finish])', $formula('frm_task', 'overdue_days'));
        // K14 / K15：只算已批准，更正后取最新值
        $this->assertStringContainsString('ISEMPTY([corrected_hours]),[hours],[corrected_hours]', $formula('frm_timesheet', 'effective_hours'));
        $this->assertStringContainsString('*[unit_cost]', $formula('frm_timesheet', 'labor_cost'));
        // K16 / K17：1–4 低、5–14 中、15–25 高
        $this->assertStringContainsString('[probability]*[impact]', $formula('frm_risk', 'risk_score'));
        $this->assertStringContainsString('>=15,"高"', $formula('frm_risk', 'risk_level'));
        $this->assertStringContainsString('>=5,"中"', $formula('frm_risk', 'risk_level'));
        // K04 / K05：批准预算 = 初始 + 已生效变更，偏差 = 实际 − 批准预算
        $this->assertSame('[initial_budget]+[approved_change_budget]', $formula('frm_project', 'approved_budget'));
        $this->assertStringStartsWith('[actual_cost]-', $formula('frm_project', 'budget_variance'));
        // K18：周期结束日 = 周一 + 6 天
        $this->assertSame('DATEDELTA([week_start],6)', $formula('frm_weekly_report', 'week_end'));
        $this->assertStringContainsString('[done_original]/[committed_count]', $formula('frm_sprint', 'commitment_rate'));
        $this->assertStringContainsString('([committed_count]-[removed_count]+[added_count])', $formula('frm_sprint', 'final_scope_rate'));
        $this->assertSame('SUM([impact_hours])', $formula('frm_change_request', 'impact_hours_total'));
        $this->assertStringContainsString('[amount]-[received]', $formula('frm_payment_plan', 'outstanding'));
        $this->assertSame('DATEDIFF([plan_date],[baseline_date])', $formula('frm_milestone', 'slip_days'));
    }

    /** 往上审批用内置骨架；向下派活 / 告知确认不硬套往上走的骨架，靠 flow_hint 说明 */
    public function test_flow_forms_distinguish_upward_approval_from_downward_dispatch(): void
    {
        $pack = $this->expert()->knowledgePack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $approvals = array_keys($catalog->approvalPatterns());
        $prints = array_keys($catalog->printPatterns());

        foreach ($this->rawForms() as $key => $form) {
            if ($form['approval_hint'] !== null) {
                $this->assertContains($form['approval_hint'], $approvals, "表单 {$key} 的审批骨架不存在");
            }
            if ($form['print_hint'] !== null) {
                $this->assertContains($form['print_hint'], $prints, "表单 {$key} 的打印骨架不存在");
            }

            if (isset($form['flow_hint'])) {
                $this->assertContains($form['flow_hint']['direction'], ['up', 'down', 'peer']);
                $this->assertContains($form['flow_hint']['kind'], ['approve', 'notify', 'handle']);
                $this->assertNotSame('', trim($form['flow_hint']['until_r4']), "表单 {$key} 没写 R4 上线前怎么兜底");
            }

            if ($form['node_type'] === 'flow_form') {
                $this->assertTrue($form['approval_hint'] !== null || isset($form['flow_hint']), "流程表单 {$key} 既没有审批骨架也没有流转说明");
            }
        }

        $forms = $this->rawForms();
        // 派活：项目经理向下下发办理，验收人收口
        $this->assertSame(['down', 'handle'], [$forms['frm_task']['flow_hint']['direction'], $forms['frm_task']['flow_hint']['kind']]);
        $this->assertNull($forms['frm_task']['approval_hint']);
        // 工作安排通知：向下告知确认
        $this->assertSame(['down', 'notify'], [$forms['frm_work_notice']['flow_hint']['direction'], $forms['frm_work_notice']['flow_hint']['kind']]);
        // 立项、结项往上两级审批
        foreach (['frm_closure', 'frm_project_proposal'] as $key) {
            $this->assertSame('two_level', $forms[$key]['approval_hint'], "{$key} 要往上两级审批");
        }
        // 需求会签、变更串签、发布会签后审批、验收内审：按成员字段取人，flow_hint 写清状态机和迁移
        foreach (['frm_requirement' => 'peer', 'frm_change_request' => 'up', 'frm_release' => 'up', 'frm_acceptance' => 'up'] as $key => $direction) {
            $this->assertSame('owner_then_leader', $forms[$key]['approval_hint'], "{$key} 要按成员字段取审批人");
            $this->assertSame($direction, $forms[$key]['flow_hint']['direction']);
            $this->assertNotEmpty($forms[$key]['flow_hint']['transitions'] ?? [], "{$key} 没写状态迁移");
            $status = collect($forms[$key]['fields'])->firstWhere('code', 'status');
            $this->assertSame($forms[$key]['flow_hint']['states'], $status['options'], "{$key} 状态选项与状态机不一致");
        }
        // 缺陷：确认 → 修复人办理 → 验证人复测
        $this->assertSame(['peer', 'handle'], [$forms['frm_defect']['flow_hint']['direction'], $forms['frm_defect']['flow_hint']['kind']]);
        $this->assertStringContainsString('验证人', $forms['frm_defect']['flow_hint']['nodes']);
    }

    /** 生成规则场景：来源、目标、带过去的字段都对得上 */
    public function test_doc_generation_scenarios_reference_real_forms_and_fields(): void
    {
        $forms = $this->rawForms();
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
            foreach ($form['doc_gen'] ?? [] as $rule) {
                $this->assertArrayHasKey($rule['target'], $forms, "{$key} 的生成目标不存在");
                $this->assertContains($rule['trigger'], ['approved', 'rejected', 'manual']);
                if ($rule['trigger'] !== 'manual') {
                    $this->assertSame('flow_form', $form['node_type'], "{$key} 审批触发的生成规则要求来源是流程表单");
                }
                $this->assertMatchesRegularExpression('/^G\d{2}$/', $rule['rule'], "{$key} 的生成规则没标手册 G 编号");
                $target = $forms[$rule['target']];
                $covered = array_keys($rule['defaults'] ?? []) + [];
                $covered = array_merge($covered, array_keys($rule['needs'] ?? []));
                foreach ($rule['carry'] as [$from, $to]) {
                    if (! str_starts_with($from, '@')) {
                        $this->assertContains($from, $codes($form), "{$key} 带出的字段 {$from} 不存在");
                    }
                    $this->assertContains($to, $codes($target), "{$rule['target']} 没有字段 {$to}");
                    $covered[] = $to;
                }
                if (isset($rule['split'])) {
                    $sub = collect($form['fields'])->firstWhere('code', $rule['split']['subform']);
                    $this->assertSame('subform', $sub['type'] ?? null, "{$key} 按行拆分的子表不存在");
                }
                foreach ($target['fields'] as $field) {
                    if (($field['required'] ?? false) && $field['type'] !== 'serial_number' && ! array_key_exists('default', $field)) {
                        $this->assertContains($field['code'], $covered, "{$key} → {$rule['target']}（{$rule['rule']}）：必填「{$field['label']}」没有来源也没有默认值");
                    }
                }
                foreach ($rule['defaults'] ?? [] as $code => $value) {
                    $field = collect($target['fields'])->firstWhere('code', $code);
                    $this->assertNotNull($field, "{$rule['target']} 没有字段 {$code}");
                    if (in_array($field['type'], ['select', 'radio'], true)) {
                        $this->assertContains($value, $field['options'], "{$key} → {$rule['target']}.{$code} 的默认值不在选项里");
                    }
                }
                $pairs[] = $key.'>'.$rule['target'];
            }
        }

        foreach ([
            'frm_project_proposal>frm_project', 'frm_feedback>frm_requirement', 'frm_requirement>frm_task', 'frm_change_request>frm_task',
            'frm_defect>frm_task', 'frm_test_run>frm_defect', 'frm_release>frm_acceptance', 'frm_acceptance>frm_rectification',
            'frm_rectification>frm_task', 'frm_meeting>frm_task', 'frm_risk>frm_task', 'frm_risk>frm_issue',
        ] as $pair) {
            $this->assertContains($pair, $pairs, "缺少生成规则场景 {$pair}");
        }
    }

    /** 四张自带版式（周报、验收单、变更单、发布单，手册第 8 章）的槽位都能落到字段上 */
    public function test_custom_print_templates_map_every_slot(): void
    {
        $pack = $this->expert()->knowledgePack();
        $catalog = app(PatternCatalog::class)->withExpertTemplates($pack->printTemplates());
        $prints = $catalog->printPatterns();
        $builder = new PrintTemplateBuilder;

        foreach (['frm_weekly_report' => 'project_weekly_report', 'frm_acceptance' => 'acceptance_certificate', 'frm_change_request' => 'change_request', 'frm_release' => 'release_order'] as $formKey => $code) {
            $this->assertArrayHasKey($code, $prints);
            $form = $this->rawForms()[$formKey];
            $this->assertSame($code, $form['print_hint']);

            $fields = [];
            foreach ($form['fields'] as $i => $field) {
                $fields[] = ['id' => 'f'.$i, 'code' => $field['code'], 'label' => $field['label'], 'type' => $field['type'], 'parentId' => null];
                foreach ($field['children'] ?? [] as $j => $child) {
                    $fields[] = ['id' => 'f'.$i.'_'.$j, 'code' => $child['code'], 'label' => $child['label'], 'type' => $child['type'], 'parentId' => 'f'.$i];
                }
            }

            $outcome = $builder->build($prints[$code], [], $fields, (string) $form['name']);
            $unmapped = array_filter($outcome['notes'], static fn (array $n): bool => ($n['code'] ?? '') === 'print.slot_unmapped');
            $this->assertSame([], array_values($unmapped), "{$code} 有槽位落不到字段：".json_encode(array_column($unmapped, 'message'), JSON_UNESCAPED_UNICODE));
            $this->assertTrue(PrintTemplateBuilder::validate($outcome['data'], (string) $form['name'])->passed(), "{$code} 生成的打印模板不合法");
        }
    }

    /** 报表 / 预警都能在自己的数据源上展开；甘特、燃尽、看板三张替代报表都在 */
    public function test_every_data_flow_expands_and_the_chart_substitutes_exist(): void
    {
        $pack = $this->expert()->knowledgePack();
        $flows = $pack->dataFlows();
        $builder = new DataFlowBuilder;
        $datasets = [];

        foreach ($flows as $code => $flow) {
            $this->assertContains($flow['kind'], ['report', 'alert']);
            $this->assertContains($flow['schedule'], DataFlowBuilder::SCHEDULES);
            $form = $pack->form((string) $flow['source']['form_key']);
            $this->assertNotNull($form, "数据流 {$code} 的数据源表单不存在");

            $fields = [];
            foreach ($form['fields'] as $i => $field) {
                $fields[] = ['id' => 'f'.$i, 'code' => $field['code'], 'label' => $field['label'], 'type' => $field['type'], 'parentId' => null];
            }

            $outcome = $builder->build($flow, [], $fields, 'col_'.$form['key'], (string) $form['name']);
            $this->assertNotEmpty($outcome['data']['nodes'], "数据流 {$code} 展开不出图：".json_encode(array_column($outcome['notes'], 'message'), JSON_UNESCAPED_UNICODE));
            $report = DataFlowBuilder::validate($outcome['data'], (string) $flow['name']);
            $this->assertTrue($report->passed(), "数据流 {$code} 不合法：".json_encode(array_column($report->errors(), 'message'), JSON_UNESCAPED_UNICODE));

            $dataset = (string) $flow['output']['dataset_name'];
            $this->assertNotContains($dataset, $datasets);
            $datasets[] = $dataset;
        }

        foreach ([
            'project_progress_weighted', 'milestone_schedule_table', 'task_schedule_table', 'sprint_commitment_trend', 'task_status_by_assignee',
            'task_overdue_alert', 'defect_severity_report', 'hours_by_task', 'test_run_rates', 'acceptance_pass_rate', 'receivable_overdue_alert',
        ] as $code) {
            $this->assertArrayHasKey($code, $flows, "缺少报表 {$code}");
        }

        $this->assertStringContainsString('甘特', $flows['milestone_schedule_table']['description']);
        $this->assertStringContainsString('甘特', $flows['task_schedule_table']['description']);
        $this->assertStringContainsString('燃尽', $flows['sprint_commitment_trend']['description']);
        $this->assertStringContainsString('看板', $flows['task_status_by_assignee']['description']);
    }

    public function test_completeness_rules_and_questions_are_consistent(): void
    {
        $pack = $this->expert()->knowledgePack();
        $moduleKeys = array_column($pack->modules(), 'key');

        $optionalForms = [];
        foreach ($pack->modules() as $module) {
            if ($module['priority'] === 'optional') {
                foreach ($pack->moduleForms($module) as $form) {
                    $optionalForms[] = $form['key'];
                }
            }
        }

        foreach ($pack->completenessRules() as $rule) {
            if ($rule['kind'] === 'module_required') {
                $this->assertContains($rule['module'], $moduleKeys);
                $this->assertNotContains($rule['module'], self::OPTIONAL_MODULES);

                continue;
            }
            $form = $pack->form($rule['form']);
            $this->assertNotNull($form);
            $this->assertContains($rule['code'], array_column($form['fields'], 'code'), "{$rule['form']}.{$rule['code']}");
            $this->assertNotContains($rule['form'], $optionalForms);
        }

        $keys = array_column($pack->questions(), 'key');
        foreach (['project_kind', 'work_method', 'team_size', 'code_repo', 'testing_depth', 'acceptance_mode', 'contract_payment', 'field_service'] as $key) {
            $this->assertContains($key, $keys, "追问卡缺 {$key}");
        }

        foreach ($pack->questions() as $question) {
            foreach ((array) $question['recommended'] as $choice) {
                $this->assertContains($choice, $question['options'], "追问 {$question['key']} 的推荐不在选项里");
            }
            foreach ($question['affects'] as $affected) {
                $this->assertContains($affected, $moduleKeys);
            }
        }

        $this->assertCount(count($pack->questions()), $pack->recommendedAnswers());

        // 三类项目（研发 / 工程 / 实施）在追问卡上可选，并指向对应的裁剪模块
        $kind = collect($pack->questions())->firstWhere('key', 'project_kind');
        foreach (['软件研发', '工程', '实施'] as $word) {
            $this->assertStringContainsString($word, implode('|', $kind['options']));
        }
        $this->assertContains('implementation', $kind['affects']);

        // 代码仓库：自动同步只写成「以后通过扩展」，不承诺
        $repo = collect($pack->questions())->firstWhere('key', 'code_repo');
        $this->assertSame('手工登记合并请求和构建号', $repo['recommended']);
        $this->assertStringContainsString('扩展', implode('', $repo['options']));

        // 口头说法要在术语表里对上号
        $terms = implode('|', array_column($pack->glossary(), 'term'));
        foreach (['派活', '看板', '燃尽', '甘特', '顺手再加一项', '客户说可以了'] as $word) {
            $this->assertStringContainsString($word, $terms);
        }
    }

    /** 路由线索：禅道 / Jira / 提 bug / 派活认得出，施工造价与安评机构项目摘出去 */
    public function test_routing_hints_recognise_pm_phrases_and_exclude_neighbours(): void
    {
        $expert = $this->expert();
        $hints = $expert->routing_hints_json;

        foreach (['项目管理', '禅道', 'Jira', '任务管理', '缺陷管理', '迭代', '研发管理', '工程项目'] as $word) {
            $this->assertContains($word, $hints['keywords'], "路由关键词缺 {$word}");
        }

        foreach (['我们要一套类似禅道的研发管理系统', '项目经理要给成员派活，测试能提个bug', '想做个 Jira 那样的缺陷管理', '工程项目的计划和验收要管起来', '每周看看这周干了啥'] as $text) {
            $this->assertTrue(ExpertTeam::mentions($expert, $text), "「{$text}」没有命中项目管理专家");
        }

        $this->assertFalse(ExpertTeam::mentions($expert, '化工厂要做隐患排查和作业票'));

        $notFor = implode('|', $hints['not_for']);
        foreach (['工程量清单', '安全评价机构', 'OA'] as $word) {
            $this->assertStringContainsString($word, $notFor);
        }

        $this->assertStringContainsString('向下下发办理', $expert->persona);
    }

    /** 模型点名项目管理专家时路由落得下；和 ERP 组队（新品研发）一次路由定主次 */
    public function test_router_picks_project_management_and_it_composes_with_erp(): void
    {
        $deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $deepseek);
        $expert = $this->expert();

        $deepseek->pushJson(['expert_code' => 'project_management', 'confidence' => 0.9, 'system_type' => '研发项目管理系统', 'reason' => '点名禅道']);
        $result = $this->app->make(ExpertRouter::class)->route(7, '我们是做软件的，想要一套类似禅道的项目管理');
        $this->assertSame('project_management', $result['expert_code']);
        $this->assertSame($expert->id, $result['expert_id']);

        $prompt = $deepseek->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('禅道', $prompt);

        $experts = [];
        foreach (['erp', 'project_management'] as $i => $code) {
            $data = json_decode((string) file_get_contents(resource_path("experts/{$code}.json")), true);
            $experts[] = ['expert_id' => $i + 1, 'name' => $code, 'role' => $i === 0 ? 'lead' : 'member', 'pack' => KnowledgePack::fromArray($data)];
        }

        $team = TeamPackComposer::compose($experts);
        $keys = array_column($team->forms(), 'key');
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertNotNull($team->form('frm_task'));
    }

    public function test_reseeding_is_idempotent(): void
    {
        $this->expert();
        $this->seed(AiExpertSeeder::class);

        $expert = AiExpert::query()->whereNull('company_id')->where('code', 'project_management')->firstOrFail();
        $this->assertSame(1, $expert->currentPack()->version);
        $this->assertSame(1, AiExpert::query()->whereNull('company_id')->where('code', 'project_management')->count());
    }

    /** @param  array<int, array<string, mixed>>  $fields */
    private function hasDefault(array $fields): bool
    {
        foreach ($fields as $field) {
            if (array_key_exists('default', $field) || $this->hasDefault($field['children'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $field */
    private function aiNode(array $field): array
    {
        $node = [
            'key' => $field['code'],
            'label' => $field['label'],
            'type' => $field['type'],
            'required' => $field['required'],
            'options' => $field['options'],
        ];

        if (isset($field['formula'])) {
            $node['formula'] = $field['formula'];
        }

        if (array_key_exists('default', $field)) {
            $node['default'] = $field['default'];
        }

        if (isset($field['children'])) {
            $node['children'] = array_map(fn (array $c): array => $this->aiNode($c), $field['children']);
        }

        return $node;
    }
}
