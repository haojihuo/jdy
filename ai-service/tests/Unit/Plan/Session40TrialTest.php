<?php

namespace Tests\Unit\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\PlannedFields;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\Plan\PlanReconciler;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Models\AiGenProposal;
use Tests\TestCase;

/**
 * 计划模式真实试用 20261217（会话 40，企业 24）：用当时的真实蓝图（535）、方案（#39 / #40）和
 * 计划 9 / 10 的候选蓝图，不调模型。S1 新单据预计填写项、S2 会失效漏报、M1 第一期做不到、挪。
 */
class Session40TrialTest extends TestCase
{
    /** P1 原话 */
    private const SAID = '巡检单里的整改期限挪到整改单里，再加个复查单，整改完了自动生成复查单，店名都改成从门店档案里选，巡检单的备注删了';

    private const RECHECK_FIELDS = ['复查单号', '关联整改单', '门店名称', '复查日期', '复查人', '复查结论', '复查照片', '复查意见'];

    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session40/'.$name)), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function base(): Blueprint
    {
        return Blueprint::fromArray(self::fixture('blueprint-535.json'));
    }

    private static function proposal(int $id, string $analysis = ''): AiGenProposal
    {
        $p = self::fixture('proposal-'.$id.'.json');

        return new AiGenProposal([
            'instruction' => $p['instruction'],
            'analysis_json' => ['analysis' => $analysis, 'said' => self::SAID],
            'plan_json' => $p['plan'],
            'ops_json' => $p['ops'],
        ]);
    }

    /** 和 PlanService::compose 一样的那几步 */
    private function preview(int $plan, int $proposal, array $resolved = [], string $analysis = ''): array
    {
        $base = self::base();
        $p = self::proposal($proposal, $analysis);
        $cand = PlannedFields::apply(Blueprint::fromArray(self::fixture('candidate-plan'.$plan.'.json')), $base, $p->ops_json);
        [$cand, $dead] = PlannedFields::withoutDeadCarries($cand, $base);
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);
        $diff = PlanDiff::compute($base, $cand, $before, $after, true, $resolved, $dead);

        return PlanPreview::build($diff, $before, $after, true, $p);
    }

    private function field(array $preview, string $form, string $ref): array
    {
        foreach (PlanPreview::flatFields($preview['forms'][$form]['fields']) as $f) {
            if ($f['ref'] === $ref) {
                return $f;
            }
        }
        $this->fail("{$form}:{$ref} 不在原型里");
    }

    private function card(array $preview, string $form): array
    {
        foreach ($preview['cards'] as $c) {
            if ($c['form'] === $form) {
                return $c;
            }
        }
        $this->fail("没有 {$form} 的卡片");
    }

    public function test_s1_new_form_shows_all_planned_fields_marked_estimated(): void
    {
        // 老方案分析里存着那句误报，原型里不再出现
        $p = $this->preview(10, 40, [], "好的。\n\n先说清楚，下面这些做不到或者这版方案里没有：\n- 「新建复查单」这条同意后也不会生效（没有对应的改动）。");

        $page = $p['forms']['frm_recheck'];
        $this->assertSame('new', $page['state']);
        $this->assertTrue($page['estimated']);
        $this->assertSame(self::RECHECK_FIELDS, array_column($page['fields'], 'label'));
        foreach ($page['fields'] as $f) {
            $this->assertSame('add', $f['status'], $f['label']);
            $this->assertTrue($f['estimated'] ?? false, $f['label'].' 标「预计」');
        }
        $card = $this->card($p, 'frm_recheck');
        $this->assertSame(8, $card['counts']['add']);
        $this->assertSame('整张新单据：复查单号、关联整改单、门店名称……（预计）', $card['lines'][0]);
        $this->assertGreaterThanOrEqual(8, $p['counts']['add']);

        $select = array_values(array_filter($p['links'], static fn (array $l): bool => $l['from'] === 'frm_node_4' && $l['to'] === 'frm_recheck' && $l['kind'] === 'select_data'));
        $this->assertCount(1, $select, '整改单 → 复查单的选择数据连线');
        $this->assertSame('added', $select[0]['status']);

        foreach ($p['unmet'] as $line) {
            $this->assertStringNotContainsString('不会生效', $line);
        }
    }

    public function test_s2_invalid_is_not_masked_by_changing_the_carried_field(): void
    {
        // 计划 10：模型把整改单「整改期限」改成必填，带值规则（巡检单 fld_7 → 整改单 fld_5）还指着删掉的那一项
        $p = $this->preview(10, 40);

        $this->assertCount(1, $p['invalid']);
        $item = $p['invalid'][0];
        $this->assertSame(['frm_node_4', 'frm_node_4:fld_5', '整改期限', 'carry'], [$item['form'], $item['item'], $item['label'], $item['edge_kind']]);
        $this->assertSame('frm_node_3:fld_7', $item['cause']['item']);
        $this->assertSame('invalid', $this->field($p, 'frm_node_4', 'fld_5')['status']);
        $this->assertSame(1, $p['counts']['invalid']);
        // 原型照落地后的样子画：不再写「从巡检单自动带出」
        $this->assertStringNotContainsString('自动带出', json_encode($this->field($p, 'frm_node_4', 'fld_5')['type'], JSON_UNESCAPED_UNICODE));
    }

    public function test_p1_flags_both_carried_fields(): void
    {
        $p = $this->preview(9, 39);
        $this->assertEqualsCanonicalizing(['frm_node_4:fld_5', 'frm_node_4:fld_6'], array_column($p['invalid'], 'item'));
    }

    public function test_move_after_choosing_manual_for_the_same_named_carried_field(): void
    {
        // 客户在 P1 给「整改期限」选了「留着，改成手填」：第 2 版画成「挪过去」，老数据不搬
        $first = $this->preview(10, 40);
        $id = $first['invalid'][0]['id'];
        $p = $this->preview(10, 40, [$id => 'manual']);

        $this->assertSame([], $p['invalid']);
        $out = $this->field($p, 'frm_node_3', 'fld_7');
        $in = $this->field($p, 'frm_node_4', 'fld_5');
        $this->assertSame(['moved_out', 'moved_in'], [$out['status'], $in['status']]);
        $this->assertFalse($out['move']['data']['auto']);
        $this->assertSame('老数据不会自动搬过去，留在巡检单的老记录里只能查看', $out['move']['data']['text']);
        $this->assertStringContainsString('从巡检单挪来', $in['text']);
        $moves = array_values(array_filter($p['links'], static fn (array $l): bool => $l['kind'] === 'move'));
        $this->assertCount(1, $moves);
        $this->assertSame(['frm_node_3', 'frm_node_4', 'moved', '「整改期限」挪过去'], [$moves[0]['from'], $moves[0]['to'], $moves[0]['status'], $moves[0]['label']]);
    }

    public function test_move_when_b_adds_a_same_named_field(): void
    {
        // A 单删、B 单加同名（或同义）一项，两张单有关联 → 挪，不是删 + 会失效
        $base = self::base();
        $cand = Blueprint::fromArray(self::fixture('candidate-plan10.json'));
        $fields = $cand->fields('frm_store_archive');
        $fields[] = ['id' => 'fld_99', 'code' => 'remark', 'type' => 'textarea', 'label' => '备注说明', 'required' => false, 'parentId' => null];
        $cand = $cand->with('forms.frm_store_archive.fieldSchema', $fields);
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);
        $p = PlanPreview::build(PlanDiff::compute($base, $cand, $before, $after, true), $before, $after, true, new AiGenProposal(['analysis_json' => []]));
        $this->assertSame('add', $this->field($p, 'frm_store_archive', 'fld_99')['status'], '「备注说明」≠「备注」：不认');

        $fields[count($fields) - 1]['label'] = '备注';
        $cand = $cand->with('forms.frm_store_archive.fieldSchema', $fields);
        $after = ReferenceIndex::of($cand);
        $p = PlanPreview::build(PlanDiff::compute($base, $cand, $before, $after, true), $before, $after, true, new AiGenProposal(['analysis_json' => []]));
        $this->assertSame('moved_in', $this->field($p, 'frm_store_archive', 'fld_99')['status'], '巡检单从门店档案里选：有关联');
        $this->assertSame('moved_out', $this->field($p, 'frm_node_3', 'fld_19')['status']);
        $this->assertTrue(PlanDiff::sameMeaning('整改截止日期', '整改期限'));
        $this->assertFalse(PlanDiff::sameMeaning('巡检备注', '备注'));
    }

    /** R2 起自动生成能做：方案里没配上才列出来，说清怎么配，线画成普通的「还没配上」（不再是 ★ 做不到） */
    public function test_m1_auto_create_not_yet_set_is_listed_with_how_to_set_it(): void
    {
        $p = $this->preview(10, 40);

        $lines = array_values(array_filter($p['unmet'], static fn (string $l): bool => str_contains($l, '生成规则')));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('「整改完了自动生成复查单」：这次还没配上自动生成。这个能做', $lines[0]);
        $this->assertStringNotContainsString('做不到', $lines[0]);
        $rule = array_values(array_filter($p['links'], static fn (array $l): bool => $l['kind'] === 'doc_rule'));
        $this->assertCount(1, $rule);
        $this->assertSame(['frm_node_4', 'frm_recheck', 'unmet'], [$rule[0]['from'], $rule[0]['to'], $rule[0]['status']]);
        $this->assertSame('「整改完了自动生成复查单」还没配上', $rule[0]['label']);
        $this->assertStringNotContainsString('★', $rule[0]['label']);

        $this->assertSame([CapabilityGaps::AUTO_CREATE], array_values(array_intersect(CapabilityGaps::requested(self::SAID, ['复查单', '整改单', '巡检单']), [CapabilityGaps::AUTO_CREATE, CapabilityGaps::MIGRATE])));
        $this->assertContains(CapabilityGaps::MIGRATE, CapabilityGaps::requested('整改期限挪过去，老数据也搬过去'));
        foreach (['单号自动生成', '提交后自动生成单号', '每月自动出报表', '不用自动生成复查单', '巡检单里的整改期限挪到整改单里'] as $said) {
            $this->assertNotContains(CapabilityGaps::AUTO_CREATE, CapabilityGaps::requested($said, ['复查单']), $said);
        }
    }

    public function test_m1_reconcile_never_says_all_done_when_something_cannot_be_done(): void
    {
        $p = $this->preview(10, 40, [$this->preview(10, 40)['invalid'][0]['id'] => 'manual']);
        $base = self::base();
        // 落地的样子：计划 10 的候选（复查单的填写项接着由流水线生成）
        $applied = Blueprint::fromArray(self::fixture('candidate-plan10.json'));
        $r = PlanReconciler::reconcile(10, $p, $base, $applied, true);

        $this->assertSame($r['audit']['expected'], $r['audit']['matched'], json_encode($r['audit']['by_form'], JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($r['audit']['unmet']);
        $this->assertStringNotContainsString('都改好了 ✓', $r['text']);
        $this->assertStringContainsString('这版做不到、没有改', $r['text']);
        $this->assertStringContainsString('没做到：「整改完了自动生成复查单」：这次还没配上自动生成', $r['text']);
        $this->assertStringContainsString('复查单是新的', $r['text']);

        // 回复里「没做到的」已经说过：对账段只指过去
        $text = PlanReconciler::text($r['audit'], true, "没做到的：\n- ".implode("\n- ", $r['audit']['unmet']));
        $this->assertStringNotContainsString('没做到：「', $text);
        $this->assertStringContainsString('见上面「没做到的」', $text);
    }
}
