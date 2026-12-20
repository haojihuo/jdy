<?php

namespace Tests\Unit\DocRules;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRuleCheck;
use App\Domain\Generation\DocRules\DocRuleMapper;
use App\Domain\Generation\DocRules\DocRulePayload;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\DocRules\DocRuleSaid;
use App\Domain\Generation\DocRules\DocRuleStage;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\PlannedFields;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Models\AiGenProposal;
use Tests\TestCase;

/**
 * R2 单据生成规则（平台「表单 → 生成规则」，docgen-service）：建系统时推断、对话里加改删、字段变了跟着对齐、
 * 计划模式原型上的连线、平台上手工配的规则读回来以后删字段要说「会失效」。全部用会话 40 / 42 的真实蓝图，不调模型。
 */
class DocRulesTest extends TestCase
{
    private static function fixture(string $path): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/'.$path)), true, 512, JSON_THROW_ON_ERROR);
    }

    /** 会话 40：门店档案 / 巡检单 / 整改单，都是不走审批的普通单据 */
    private static function s40(): Blueprint
    {
        return Blueprint::fromArray(self::fixture('session40/blueprint-535.json'));
    }

    /** 会话 42：化工安全，28 张要审批的单据 */
    private static function s42(): Blueprint
    {
        return Blueprint::fromArray(self::fixture('session42/blueprint-561.json'));
    }

    private static function seeded(Blueprint $bp): Blueprint
    {
        $out = DocRuleStage::run($bp, true);
        unset($out['doc_rule_notes']);

        return $bp->withMerge($out);
    }

    private static function apply(Blueprint $bp, array $ops): array
    {
        return (new BlueprintPatcher(new PatternCatalog))->apply($bp, $ops);
    }

    private static function fieldById(Blueprint $bp, string $form, string $id): array
    {
        foreach ($bp->fields($form) as $f) {
            if ((string) $f['id'] === $id) {
                return $f;
            }
        }
        self::fail("{$form} 里没有 {$id}");
    }

    private static function field(Blueprint $bp, string $form, string $label): array
    {
        foreach ($bp->fields($form) as $f) {
            if (($f['label'] ?? '') === $label) {
                return $f;
            }
        }
        self::fail("{$form} 里没有「{$label}」");
    }

    /** 对话里配一条完整的：巡检不合格生成整改单；缺来源的必填项按客户的话补上（整改责任人带巡检督导、关联巡检单可以先空着） */
    private static function chatRule(?Blueprint $bp = null): array
    {
        return self::apply($bp ?? self::s40(), [[
            'op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单',
            'only_if' => [['field' => '巡检结果', 'value' => '不合格']],
            'carry' => [['from' => '巡检督导', 'to' => '整改责任人'], ['to' => '整改情况', 'value' => '待填写']],
            'allow_blank' => ['关联巡检单'],
        ]]);
    }

    // ---------- 建系统时推断 ----------

    public function test_s40_inference_builds_a_draft_rule_and_leaves_written_fields_to_the_receiver(): void
    {
        $bp = self::s40();
        $out = DocRuleStage::run($bp, true);
        $after = $bp->withMerge(array_diff_key($out, ['doc_rule_notes' => 1]));

        // 平台（docgen）存草稿时放宽了必填：规则真的建出来，生成草稿，要人写的必填项留给收到草稿的人
        $rule = DocRules::between($after, 'frm_node_3', 'frm_node_4');
        $this->assertNotNull($rule, json_encode($out['doc_rule_notes'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('draft', $rule['submit_mode']);
        $this->assertSame([], $rule['missing']);
        $this->assertSame([], DocRuleCheck::problems($after, $rule));
        $this->assertSame(['field' => 'fld_6', 'op' => 'eq', 'value' => '不合格'], $rule['conditions'][0], '巡检不合格才生成');
        $this->assertSame(['关联巡检单', '整改责任人', '整改情况'], DocRules::fillLater($after, $rule));
        // 必填一项都没放宽
        $this->assertArrayNotHasKey('forms', $out);
        $this->assertTrue(self::field($after, 'frm_node_4', '整改责任人')['required']);
        $this->assertTrue($out['doc_rules_seeded']);

        // 巡检单不走审批：列表上点「生成」，草稿以点的人名义建、在他的草稿箱里
        $this->assertSame('manual', $rule['trigger']);
        $text = DocRules::describe($after, $rule);
        $this->assertStringContainsString('生成的是草稿，以点「生成」的人的名义建，草稿出现在他的「草稿箱」里；「关联巡检单」「整改责任人」「整改情况」由他补齐了才提交得了', $text);
        $payload = DocRulePayload::build($after, $rule, 100, ['columns' => ['frm_node_3' => 11, 'frm_node_4' => 12]]);
        $this->assertSame('draft', $payload['config']['submit_mode']);
        $this->assertSame('trigger', $payload['config']['actor']['mode']);
        $this->assertNotContains('fld_8', array_column($payload['config']['mappings'], 'target'), '整改责任人不瞎带');
    }

    public function test_s42_inference_builds_draft_rules_named_after_the_responsible_person(): void
    {
        $bp = self::s42();
        $out = DocRuleStage::run($bp, true);
        $after = $bp->withMerge(array_diff_key($out, ['doc_rule_notes' => 1]));
        $rules = DocRules::all($after);

        $this->assertNotEmpty($rules);
        foreach ($rules as $rule) {
            $this->assertSame([], $rule['missing'], $rule['name']);
            $this->assertSame('draft', $rule['submit_mode'], $rule['name']);
            $this->assertSame([], DocRuleCheck::problems($after, $rule), $rule['name']);
            $this->assertStringContainsString('草稿箱', DocRules::describe($after, $rule), $rule['name']);
        }
        $names = array_column($rules, 'name');
        // 之前因为必填项填不了只给建议的几对，现在都建出来了
        $this->assertContains('应急演练记录 → 演练评估与改进', $names);
        $this->assertContains('事故调查报告 → 纠正预防措施', $names, json_encode([$names, $out['doc_rule_notes']], JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('forms', $out, '必填一项都没放宽');
        $this->assertStringNotContainsString('还没配上', implode("\n", $out['doc_rule_notes']));
        // 设备台账只是被「查」的基础资料，不推断成「接着办」
        $this->assertSame([], array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, '设备设施台账'))));

        // 自动生成：来源里有必填的「××负责人 / ××责任人」就以他的名义建，否则以来源单据的创建人
        foreach ($rules as $rule) {
            $payload = DocRulePayload::build($after, $rule, 100, ['columns' => [$rule['source'] => 11, $rule['target'] => 12]]);
            $actor = $payload['config']['actor'];
            if ($rule['trigger'] === 'manual') {
                $this->assertSame('trigger', $actor['mode']);
            } elseif ($rule['actor'] !== null) {
                $f = self::fieldById($after, $rule['source'], $rule['actor']);
                $this->assertSame(['field', $rule['actor']], [$actor['mode'], $actor['field']]);
                $this->assertTrue($f['required']);
                $this->assertMatchesRegularExpression('/(负责人|责任人)$/u', $f['label']);
                $this->assertStringContainsString('里填的「'.$f['label'].'」的名义建', DocRules::describe($after, $rule));
            } else {
                $this->assertSame('source_creator', $actor['mode']);
                $this->assertStringContainsString('的创建人', DocRules::describe($after, $rule));
            }
        }
    }

    public function test_actor_field_is_a_required_single_responsible_person_in_the_source(): void
    {
        $bp = self::s42();
        $id = DocRuleMapper::actorField($bp, 'frm_hazard_ledger');
        $f = $id === null ? null : self::fieldById($bp, 'frm_hazard_ledger', $id);
        $ledger9 = self::fieldById($bp, 'frm_hazard_ledger', 'fld_9');
        if (($ledger9['required'] ?? false) === true && $ledger9['type'] === 'member_picker') {
            $this->assertSame('fld_9', $id, '隐患台账的「整改责任人」');
        } else {
            $this->assertTrue($f === null || ($f['required'] === true && $f['type'] === 'member_picker'));
        }
        $this->assertNull(DocRuleMapper::actorField(self::s40(), 'frm_node_3'), '巡检单只有「巡检督导」：以创建人');
    }

    public function test_submit_mode_rule_still_needs_every_required_field_and_suggests_draft(): void
    {
        $out = self::apply(self::s40(), [['op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单', 'submit' => 'submit']]);
        $rule = DocRules::between($out['blueprint'], 'frm_node_3', 'frm_node_4');
        $this->assertSame('submit', $rule['submit_mode']);
        $this->assertSame(['关联巡检单', '整改责任人', '整改情况'], $rule['missing']);
        $text = DocRules::missingText($out['blueprint'], $rule);
        $this->assertStringContainsString('是必填，直接提交时没法填', $text);
        $this->assertStringContainsString('最快的补法：回我一句「生成草稿」就配上', $text);

        $draft = self::apply($out['blueprint'], [['op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单', 'submit' => 'draft']])['blueprint'];
        $this->assertSame([], DocRules::between($draft, 'frm_node_3', 'frm_node_4')['missing']);
    }

    public function test_required_fields_get_sensible_defaults_before_counting_as_missing(): void
    {
        $bp = self::s42();
        $rule = DocRuleMapper::fillRequired($bp, DocRuleMapper::autoMap($bp, DocRules::normalize($bp, ['source' => 'frm_hazard_ledger', 'target' => 'frm_hazard_rectify_notice'])));
        $by = [];
        foreach ($rule['mappings'] as $m) {
            $by[(string) self::fieldById($bp, 'frm_hazard_rectify_notice', $m['target'])['label']] = $m['source'];
        }

        $this->assertSame(['kind' => 'now'], $by['下达日期'], '表单上默认「当天」的日期取生成时间');
        $this->assertSame(['kind' => 'now'], $by['申请日期']);
        $this->assertSame('root', $by['申请人']['kind'], '人员取来源单据的负责人 / 发起人');
        $this->assertSame(['kind' => 'root', 'field' => 'fld_8'], $by['受领部门'], '部门取来源的「整改责任部门」');
        $missing = DocRules::missing($bp, $rule);
        $this->assertContains('整改要求', $missing, '要人写的内容不瞎填');
        $this->assertContains('对应隐患', $missing);
        $this->assertNotContains('下达日期', $missing);
    }

    public function test_seeding_happens_once_and_removed_rules_do_not_grow_back(): void
    {
        $bp = self::chatRule()['blueprint']->with('doc_rules_seeded', true);
        $bp = DocRules::put($bp, []);

        $again = DocRuleStage::run($bp, true);
        $this->assertSame([], $again['doc_rules']);
        $this->assertSame([], $again['doc_rule_notes']);
    }

    // ---------- 对话里加、改、删 ----------

    public function test_chat_set_doc_rule_with_condition_carry_and_per_row(): void
    {
        $out = self::apply(self::s40(), [[
            'op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单', 'when' => 'auto',
            'only_if' => [['field' => '巡检结果', 'value' => '不合格']],
            'per_row' => '检查项目明细',
            'carry' => [['from' => '门店名称'], ['from' => '问题描述'], ['from' => '巡检督导', 'to' => '整改责任人'], ['to' => '整改情况', 'value' => '待填写']],
            'allow_blank' => ['关联巡检单'],
        ]]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $bp = $out['blueprint'];
        $rule = DocRules::between($bp, 'frm_node_3', 'frm_node_4');

        $this->assertSame('manual', $rule['trigger'], '巡检单不走审批：只能手工生成');
        $this->assertTrue($rule['wanted_auto']);
        $this->assertSame('row', $rule['split']);
        $this->assertSame('fld_8', $rule['row_subform']);
        $this->assertSame('chat', $rule['origin']);

        // 整改单原来没有「问题描述」：照来源的类型新加了一项，按行带过去
        $added = self::field($bp, 'frm_node_4', '问题描述');
        $this->assertSame('input_text', $added['type']);
        $byTarget = array_column(array_map(static fn (array $m): array => ['t' => $m['target'], 'm' => $m], $rule['mappings']), 'm', 't');
        $this->assertSame(['kind' => 'row', 'field' => 'fld_15'], $byTarget[$added['id']]['source']);
        $this->assertSame('chat', $byTarget[$added['id']]['by']);
        $this->assertSame(['kind' => 'root', 'field' => 'fld_2'], $byTarget['fld_3']['source']);
        $this->assertSame([], DocRuleCheck::problems($bp, $rule));
        $this->assertSame([], $rule['missing']);
        // 客户亲口说了可以先空着，才改成选填
        $this->assertSame(['关联巡检单'], $rule['left_blank']);
        $this->assertFalse(self::field($bp, 'frm_node_4', '关联巡检单')['required']);
        $this->assertTrue(self::field($bp, 'frm_node_4', '整改责任人')['required'], '有来源的必填项照旧必填');

        $notes = implode("\n", array_column($out['notes'], 'message'));
        $this->assertStringContainsString('巡检单不走审批', $notes);
        $this->assertStringContainsString('按你说的改成了可以先空着', $notes);
        $this->assertStringContainsString('新加了一项', $notes);

        // 方案 / 回复里说得出来，也算做到了「自动生成另一张单」
        $diff = ChangeDiff::between(self::s40(), $bp);
        $this->assertContains('doc_rule_added', array_column($diff->items, 'kind'));
        $this->assertSame([], CapabilityGaps::unmet('巡检不合格自动生成整改单', $diff, $bp));
    }

    public function test_chat_rule_with_unfillable_required_fields_is_kept_as_not_set_and_not_counted_as_done(): void
    {
        $before = self::s40();
        // 客户要「直接提交」：目标的必填项都要有来源
        $out = self::apply($before, [['op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单', 'submit' => 'submit', 'only_if' => [['field' => '巡检结果', 'value' => '不合格']]]]);
        $this->assertTrue($out['validation']->passed());
        $bp = $out['blueprint'];
        $rule = DocRules::between($bp, 'frm_node_3', 'frm_node_4');

        $this->assertSame(['关联巡检单', '整改责任人', '整改情况'], $rule['missing']);
        $this->assertSame([], $rule['left_blank']);
        $this->assertTrue(self::field($bp, 'frm_node_4', '整改责任人')['required'], '不替客户放宽必填');
        $this->assertSame([], DocRules::ready($bp));
        $this->assertStringContainsString('还没配上：整改单的「关联巡检单」「整改责任人」「整改情况」是必填', implode("\n", array_column($out['notes'], 'message')));

        $diff = ChangeDiff::between($before, $bp);
        $this->assertContains('doc_rule_unready', array_column($diff->items, 'kind'));
        $this->assertNotContains('doc_rule_added', array_column($diff->items, 'kind'));
        $unmet = CapabilityGaps::unmet('巡检不合格自动生成整改单', $diff, $bp);
        $this->assertCount(1, $unmet);
        $this->assertStringContainsString('还没配上：整改单的「关联巡检单」', $unmet[0]['text']);

        // 同步不写它（地址簿里没有，也不会去删）
        $plan = \App\Publish\Sync\SyncSteps::plan($bp->toArray(), $before->toArray(), ['app' => ['id' => 1], 'columns' => ['frm_node_3' => 11, 'frm_node_4' => 12]]);
        $this->assertSame([], array_values(array_filter($plan['steps'], static fn (array $s): bool => $s['kind'] === 'doc_rule')));

        // 客户补一句就配上
        $done = self::apply($bp, [['op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单',
            'carry' => [['from' => '巡检督导', 'to' => '整改责任人'], ['to' => '整改情况', 'value' => '待填写']], 'allow_blank' => ['关联巡检单']]])['blueprint'];
        $this->assertSame([], DocRules::between($done, 'frm_node_3', 'frm_node_4')['missing']);
        $this->assertContains('doc_rule_changed', array_column(ChangeDiff::between($bp, $done)->items, 'kind'));
    }

    public function test_chat_rejections_explain_how_to_fix(): void
    {
        $inRow = self::apply(self::s40(), [['op' => 'set_doc_rule', 'formKey' => 'frm_node_3', 'to' => 'frm_node_4', 'carry' => [['from' => '问题描述']]]]);
        $this->assertFalse($inRow['validation']->passed());
        $issue = $inRow['validation']->errors()[0];
        $this->assertStringContainsString('明细「检查项目明细」里', $issue->message);
        $this->assertStringContainsString('per_row', (string) $issue->hint);

        $badOption = self::apply(self::s40(), [['op' => 'set_doc_rule', 'formKey' => 'frm_node_3', 'to' => 'frm_node_4', 'only_if' => [['field' => '巡检结果', 'value' => '不行']]]]);
        $this->assertFalse($badOption['validation']->passed());
        $this->assertStringContainsString('合格、不合格', (string) $badOption['validation']->errors()[0]->hint);

        $noForm = self::apply(self::s40(), [['op' => 'set_doc_rule', 'formKey' => 'frm_node_4', 'to' => '复查单']]);
        $this->assertFalse($noForm['validation']->passed());
        $this->assertStringContainsString('add_form', (string) $noForm['validation']->errors()[0]->hint);
    }

    public function test_change_and_remove_keep_what_was_not_mentioned(): void
    {
        $bp = self::chatRule()['blueprint'];
        $this->assertSame('draft', DocRules::between($bp, 'frm_node_3', 'frm_node_4')['submit_mode'], '对话里加的默认生成草稿');
        $changed = self::apply($bp, [['op' => 'set_doc_rule', 'formKey' => 'frm_node_3', 'to' => 'frm_node_4', 'submit' => 'submit']])['blueprint'];
        $rule = DocRules::between($changed, 'frm_node_3', 'frm_node_4');
        $this->assertSame('submit', $rule['submit_mode']);
        $this->assertSame([['field' => 'fld_6', 'op' => 'eq', 'value' => '不合格']], $rule['conditions'], '没说的条件不动');
        $this->assertContains('doc_rule_changed', array_column(ChangeDiff::between($bp, $changed)->items, 'kind'));

        $removed = self::apply($changed, [['op' => 'remove_doc_rule', 'formKey' => '巡检单', 'to' => '整改单']]);
        $this->assertSame([], DocRules::all($removed['blueprint']));
        $this->assertContains('doc_rule_removed', array_column(ChangeDiff::between($changed, $removed['blueprint'])->items, 'kind'));
    }

    public function test_rules_follow_field_and_form_changes(): void
    {
        $bp = self::chatRule()['blueprint'];

        // 删掉来源的「门店名称」：那一处对应去掉，规则还在
        $out = self::apply($bp, [['op' => 'remove_field', 'formKey' => 'frm_node_3', 'fieldId' => 'fld_2']]);
        $rule = DocRules::between($out['blueprint'], 'frm_node_3', 'frm_node_4');
        $this->assertNotNull($rule);
        $this->assertNotContains('fld_3', array_column($rule['mappings'], 'target'));

        // 删掉整改单：规则整条去掉，不单独再说一遍（连带一段已经说了单据删了）
        $gone = self::apply($bp, [['op' => 'remove_column', 'key' => 'frm_node_4']]);
        $this->assertSame([], DocRules::all($gone['blueprint']));
        $this->assertNotContains('doc_rule_removed', array_column(ChangeDiff::between($bp, $gone['blueprint'])->items, 'kind'));
    }

    public function test_rule_on_a_new_form_waits_for_its_fields(): void
    {
        $out = self::apply(self::s40(), [
            ['op' => 'add_form', 'key' => 'frm_recheck', 'name' => '复查单', 'node_type' => 'form'],
            ['op' => 'set_doc_rule', 'formKey' => '整改单', 'to' => '复查单', 'carry' => [['from' => '门店名称']]],
        ]);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $rule = DocRules::between($out['blueprint'], 'frm_node_4', 'frm_recheck');
        $this->assertNotNull($rule);
        $this->assertSame([['from' => '门店名称']], $rule['pending']['carry']);

        // 字段生成好以后（产物阶段）落上
        $bp = $out['blueprint']->with('forms.frm_recheck', ['formSchema' => [], 'fieldSchema' => [
            ['id' => 'fld_1', 'code' => 'recheck_no', 'label' => '复查单号', 'type' => 'serial_number', 'required' => false, 'parentId' => null],
            ['id' => 'fld_2', 'code' => 'store_name', 'label' => '门店名称', 'type' => 'input_text', 'required' => true, 'parentId' => null],
            ['id' => 'fld_3', 'code' => 'recheck_by', 'label' => '复查人', 'type' => 'member_picker', 'required' => true, 'parentId' => null],
        ], 'runtimeState' => []]);
        $stage = DocRuleStage::run($bp, false);
        $settled = $bp->withMerge(array_diff_key($stage, ['doc_rule_notes' => 1]));
        $rule = DocRules::between($settled, 'frm_node_4', 'frm_recheck');
        $this->assertArrayNotHasKey('pending', $rule);
        $this->assertSame([['target' => 'fld_2', 'source' => ['kind' => 'root', 'field' => 'fld_3'], 'by' => 'chat']], array_values(array_filter($rule['mappings'], static fn (array $m): bool => $m['by'] === 'chat')));
        // 复查人（必填人员）取来源的「整改责任人」，不用放宽必填
        $this->assertContains(['target' => 'fld_3', 'source' => ['kind' => 'root', 'field' => 'fld_8'], 'by' => 'auto'], $rule['mappings']);
        $this->assertSame([], $rule['missing']);
        $this->assertSame([], $rule['left_blank']);
        $this->assertSame([], DocRuleCheck::problems($settled, $rule));
    }

    public function test_said_fallback_finds_both_forms(): void
    {
        $bp = self::s40();
        $ops = DocRuleSaid::missingOps($bp, '巡检完了自动生成整改单');
        $this->assertSame('set_doc_rule', $ops[0]['op']);
        $this->assertSame(['frm_node_3', 'frm_node_4'], [$ops[0]['formKey'], $ops[0]['to']]);
        $this->assertSame([], DocRuleSaid::missingOps($bp, '单号自动生成'));
    }

    public function test_spec_and_ops_are_registered(): void
    {
        $this->assertContains('set_doc_rule', ModifyOps::ALLOWED);
        $this->assertContains('remove_doc_rule', ModifyOps::ALLOWED);
        $this->assertStringContainsString('"op": "set_doc_rule"', ModifyOps::outputSpec(false));
    }

    // ---------- 写进平台的内容 ----------

    public function test_payload_matches_docgen_contract(): void
    {
        $bp = self::apply(self::s42(), [[
            'op' => 'set_doc_rule', 'formKey' => '隐患整改通知单', 'to' => '隐患整改验收记录', 'when' => 'approved',
            'allow_blank' => ['实际整改情况', '整改完成日期', '整改前后对比照片', '验收人', '验收日期', '验收结论'],
        ]])['blueprint'];
        $rule = DocRules::between($bp, 'frm_hazard_rectify_notice', 'frm_hazard_rectify_acceptance');
        $this->assertSame([], $rule['missing'], json_encode($rule['missing'], JSON_UNESCAPED_UNICODE));
        $payload = DocRulePayload::build($bp, $rule, 100, ['columns' => ['frm_hazard_rectify_notice' => 11, 'frm_hazard_rectify_acceptance' => 12]]);

        $this->assertSame(100, $payload['source_system_id']);
        $this->assertSame([11, 12], [$payload['source_column_id'], $payload['target_column_id']]);
        $this->assertSame('record', $payload['split_mode']);
        $this->assertSame(['enabled' => true, 'on' => 'approved'], $payload['config']['auto']);
        $this->assertSame(['enabled' => false], $payload['config']['manual']);
        $this->assertContains($payload['config']['actor']['mode'], ['source_creator', 'field'], '自动生成没有点按钮的人');
        $this->assertNotEmpty($payload['config']['mappings']);
        $this->assertSame([], DocRuleCheck::problems($bp, $rule));
        $this->assertNull(DocRulePayload::build($bp, $rule, 100, ['columns' => []]), '栏目还没有平台编号时不写');
    }

    // ---------- 计划模式 ----------

    public function test_m1_auto_create_in_the_plan_is_a_normal_link_not_cannot_do(): void
    {
        $base = self::s40();
        $p = self::fixture('session40/proposal-40.json');
        $ops = [...$p['ops'], ['op' => 'set_doc_rule', 'formKey' => 'frm_node_4', 'to' => 'frm_recheck', 'when' => 'approved']];
        $proposal = new AiGenProposal(['instruction' => $p['instruction'], 'analysis_json' => ['analysis' => '', 'said' => $p['instruction']], 'plan_json' => $p['plan'], 'ops_json' => $ops]);

        $cand = self::apply(Blueprint::fromArray(self::fixture('session40/candidate-plan10.json')), [['op' => 'set_doc_rule', 'formKey' => 'frm_node_4', 'to' => 'frm_recheck', 'when' => 'approved']])['blueprint'];
        $cand = PlannedFields::apply($cand, $base, $ops);
        [$cand, $dead] = PlannedFields::withoutDeadCarries($cand, $base);
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);
        $preview = PlanPreview::build(PlanDiff::compute($base, $cand, $before, $after, true, [], $dead), $before, $after, true, $proposal);

        $this->assertSame([], array_values(array_filter($preview['unmet'], static fn (string $l): bool => str_contains($l, '生成规则'))));
        $links = array_values(array_filter($preview['links'], static fn (array $l): bool => $l['kind'] === 'doc_rule'));
        $this->assertCount(1, $links);
        $this->assertSame(['frm_node_4', 'frm_recheck', 'added'], [$links[0]['from'], $links[0]['to'], $links[0]['status']]);
        $this->assertSame('整改单自动生成复查单（新加）', $links[0]['label']);
    }

    public function test_plan_lists_a_rule_that_is_not_fully_set_with_what_is_missing(): void
    {
        $base = self::s40();
        $ops = [['op' => 'set_doc_rule', 'formKey' => 'frm_node_3', 'to' => 'frm_node_4', 'submit' => 'submit']];
        $cand = self::apply($base, $ops)['blueprint'];
        $proposal = new AiGenProposal(['instruction' => '巡检不合格自动生成整改单', 'analysis_json' => ['analysis' => '', 'said' => '巡检不合格自动生成整改单'], 'plan_json' => ['summary' => '', 'items' => []], 'ops_json' => $ops]);
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);
        $preview = PlanPreview::build(PlanDiff::compute($base, $cand, $before, $after, true), $before, $after, true, $proposal);

        $lines = array_values(array_filter($preview['unmet'], static fn (string $l): bool => str_contains($l, '整改单')));
        $this->assertCount(1, $lines, json_encode($preview['unmet'], JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('还没配上：整改单的「关联巡检单」「整改责任人」「整改情况」是必填', $lines[0]);
        $links = array_values(array_filter($preview['links'], static fn (array $l): bool => $l['kind'] === 'doc_rule'));
        $this->assertCount(1, $links);
        $this->assertSame(['frm_node_3', 'frm_node_4', 'unmet', '巡检单自动生成整改单还没配上'], [$links[0]['from'], $links[0]['to'], $links[0]['status'], $links[0]['label']]);
    }

    public function test_platform_rule_read_back_makes_field_deletion_invalid(): void
    {
        $base = self::s40();
        // 平台上手工配的一条：巡检单 → 整改单，把门店名称带过去（AI 的蓝图里没有）
        $platform = ReferenceIndex::docRuleEdges('frm_node_3', 'frm_node_4', [
            'mappings' => [['target' => 'fld_3', 'source' => ['kind' => 'root', 'field' => 'fld_2']]],
            'conditions' => [['field' => 'fld_6', 'op' => 'eq', 'value' => '不合格']],
        ], '巡检单', '整改单');
        foreach ($platform as &$e) {
            $e['id'] = ReferenceIndex::edgeId($e);
            $e['source'] = 'platform';
        }
        unset($e);

        $cand = self::apply($base, [['op' => 'remove_field', 'formKey' => 'frm_node_3', 'fieldId' => 'fld_6']])['blueprint'];
        $before = ReferenceIndex::merge(ReferenceIndex::of($base), $platform);
        $after = ReferenceIndex::of($cand);
        $diff = PlanDiff::compute($base, $cand, $before, $after, true);
        $kinds = array_map(static fn (array $i): string => $i['edge']['kind'].':'.($i['edge']['target']['field'] ?? ''), $diff['invalid']);

        $this->assertContains('doc_rule:fld_6', $kinds, '删掉生成条件用到的「巡检结果」：平台上的规则会失效，要客户定');
    }
}
