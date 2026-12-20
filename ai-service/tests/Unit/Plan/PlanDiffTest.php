<?php

namespace Tests\Unit\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\PlanPreview;
use App\Domain\Generation\Plan\ReferenceIndex;
use App\Domain\Generation\Plan\ResolveSentences;
use App\Models\AiGenProposal;
use Tests\Fixtures\plan\InspectionFixture;
use Tests\TestCase;

/**
 * 原型数据（PlanDiff + PlanPreview）：T-A5 原型例子全量、T-A6 跟着变、T-A7 会失效识别、T-A9 第 2 版只标变化、
 * T-A12 挪、T-A15 新建单据、T-A16 文案扫描。纯内存，不连库。
 */
class PlanDiffTest extends TestCase
{
    private function preview(Blueprint $base, Blueprint $cand, bool $published = true, array $resolved = []): array
    {
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);
        $diff = PlanDiff::compute($base, $cand, $before, $after, $published, $resolved);

        return PlanPreview::build($diff, $before, $after, $published, new AiGenProposal(['analysis_json' => ['analysis' => "好的。\n\n先说清楚，下面这些做不到或者这版方案里没有：\n- 「复核通过后自动生成复查单」这一步要在平台的『生成规则』里配"]]));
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

    private function link(array $preview, string $from, string $to, string $kind): array
    {
        foreach ($preview['links'] as $l) {
            if ([$l['from'], $l['to'], $l['kind']] === [$from, $to, $kind]) {
                return $l;
            }
        }
        $this->fail("没有 {$from}→{$to} {$kind}");
    }

    /** T-A5 */
    public function test_the_prototype_example_end_to_end(): void
    {
        $p = $this->preview(InspectionFixture::base(), InspectionFixture::candidate());

        $this->assertSame(['col_inspect', 'col_fix', 'col_recheck', 'df:inspect_stats', 'col_store'], $p['order']);
        $states = array_column($p['cards'], 'state', 'form');
        $this->assertSame(['col_inspect' => 'changed', 'col_fix' => 'changed', 'col_recheck' => 'new', 'df:inspect_stats' => 'follows', 'col_store' => 'related'], $states);
        $this->assertStringStartsWith('这次会动 4 张：巡检单、整改单、新建的复查单、巡检统计；门店档案只被引用，不改', $p['headline']);

        // 巡检单
        $store = $this->field($p, 'col_inspect', 'fld_ins_store');
        $this->assertSame('change', $store['status']);
        $this->assertSame(['plain' => '从「门店档案」里选', 'tech' => '选择数据'], $store['type']);
        $this->assertSame('手写一行字', $store['before']['plain']);
        $this->assertSame('「店名」：手写一行字 → 从「门店档案」里选', $store['text']);
        $this->assertSame(['status' => 'pending'], $store['impact']);
        $this->assertArrayHasKey('warn', $store);
        $this->assertSame('moved_out', $this->field($p, 'col_inspect', 'fld_ins_due')['status']);
        $this->assertSame('delete', $this->field($p, 'col_inspect', 'fld_ins_remark')['status']);
        $this->assertSame('删掉「备注」', $this->field($p, 'col_inspect', 'fld_ins_remark')['text']);
        $items = $this->field($p, 'col_inspect', 'fld_ins_items');
        $this->assertSame('same', $items['status']);
        $this->assertSame('fld_ins_item_name', $items['children'][0]['ref']);
        $this->assertSame([['name' => '巡检单打印', 'status' => 'affected', 'cause' => '因为巡检单的「备注」删了，打印样式里这一格会空着']], $p['forms']['col_inspect']['prints']);
        $this->assertSame(['add' => 0, 'change' => 1, 'delete' => 2, 'invalid' => 0], $p['cards'][0]['counts']);
        $this->assertSame(['3 处'], $p['cards'][0]['badges']);

        // 整改单
        $fixStore = $this->field($p, 'col_fix', 'fld_fix_store');
        $this->assertSame('affected', $fixStore['status']);
        $this->assertSame('因为巡检单的「店名」改了', $fixStore['cause']['text']);
        $this->assertSame('col_inspect:fld_ins_store', $fixStore['cause']['item']);
        $remark = $this->field($p, 'col_fix', 'fld_fix_remark');
        $this->assertSame('invalid', $remark['status']);
        $this->assertSame($p['invalid'][0]['id'], $remark['invalid_id']);
        $due = $this->field($p, 'col_fix', 'fld_fix_due');
        $this->assertSame('moved_in', $due['status']);
        $this->assertSame('col_inspect:fld_ins_due', $due['move']['from_item']);
        $this->assertContains('要你定', $p['cards'][1]['badges']);

        // 复查单（新建，预计）
        $this->assertTrue($p['forms']['col_recheck']['estimated']);
        $this->assertStringContainsString('预计', $p['forms']['col_recheck']['header_note']);
        $this->assertSame(['status' => 'none', 'text' => '新单据，还没有数据'], $p['forms']['col_recheck']['records']);
        $this->assertTrue($this->field($p, 'col_recheck', 'fld_rc_fix')['estimated']);
        $this->assertSame(['新的'], $p['cards'][2]['badges']);

        // 报表跟着变
        $stat = $p['forms']['df:inspect_stats']['fields'][0];
        $this->assertSame(['affected', '因为巡检单的「店名」改了'], [$stat['status'], $stat['cause']['text']]);
        $this->assertSame(['报表 · 跟着变'], $p['cards'][3]['badges']);

        // 门店档案只被引用
        $this->assertSame(['关联 · 不改'], $p['cards'][4]['badges']);
        $this->assertTrue($p['cards'][4]['related_only']);
        $this->assertSame('same', $p['forms']['col_store']['fields'][0]['status']);

        // 连线
        $this->assertSame('added', $this->link($p, 'col_store', 'col_inspect', 'select_data')['status']);
        $carry = $this->link($p, 'col_inspect', 'col_fix', 'carry');
        $this->assertSame('changed', $carry['status']);
        $this->assertEqualsCanonicalizing([['from' => 'fld_ins_store', 'to' => 'fld_fix_store', 'status' => 'changed'], ['from' => 'fld_ins_remark', 'to' => 'fld_fix_remark', 'status' => 'changed']], $carry['fields']);
        $this->assertSame('moved', $this->link($p, 'col_inspect', 'col_fix', 'move')['status']);
        $this->assertSame('changed', $this->link($p, 'col_inspect', 'df:inspect_stats', 'data_flow_source')['status']);
        $this->assertSame('added', $this->link($p, 'col_fix', 'col_recheck', 'select_data')['status']);
        $this->assertSame('unchanged', $this->link($p, 'col_inspect', 'col_fix', 'display')['status']);

        // 统计、覆盖范围、丢失、做不到
        $this->assertSame(1, $p['counts']['invalid']);
        $this->assertSame(4, $p['counts']['forms']);
        $this->assertSame('pending', $p['coverage']['platform_forms']);
        $this->assertSame(PlanPreview::COVERAGE_NOTE, $p['coverage']['note']);
        $this->assertContains('巡检单的「备注」：删掉后已填的内容不再显示', $p['losses']);
        $this->assertSame(['「复核通过后自动生成复查单」这一步要在平台的『生成规则』里配'], $p['unmet']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', PlanPreview::hash($p));

        // 和样例 JSON 的键一致（前端按样例联调）
        $sample = json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/preview.sample.json')), true)['data'];
        foreach (array_keys($sample) as $key) {
            if ($key !== 'plan') {
                $this->assertArrayHasKey($key, $p, "缺 {$key}");
            }
        }
        foreach (array_keys($sample['cards'][0]) as $key) {
            $this->assertArrayHasKey($key, $p['cards'][0], "卡片缺 {$key}");
        }
        foreach (array_keys($sample['invalid'][0]) as $key) {
            $this->assertArrayHasKey($key, $p['invalid'][0], "会失效项缺 {$key}");
        }
    }

    /** T-A7：补丁器清没清带入规则，都认得出会失效；三个选项 */
    public function test_invalid_is_found_whether_or_not_the_patcher_cleaned_the_mapping(): void
    {
        foreach ([false, true] as $clean) {
            $p = $this->preview(InspectionFixture::base(), InspectionFixture::candidate($clean));
            $this->assertCount(1, $p['invalid'], $clean ? 'cleaned' : 'kept');
            $item = $p['invalid'][0];
            $this->assertSame(['col_fix', 'col_fix:fld_fix_remark', '巡检备注', 'carry'], [$item['form'], $item['item'], $item['label'], $item['edge_kind']]);
            $this->assertSame(['drop', 'manual', 'keep_source'], array_column($item['options'], 'key'));
            $this->assertSame([true, false, false], array_column($item['options'], 'recommended'));
            $this->assertSame('巡检单的「备注」不删了', $item['options'][2]['label']);
            $this->assertStringContainsString('巡检单的「备注」删了以后，整改单的「巡检备注」会失效', $item['text']);
            $this->assertNull($item['resolved']);
        }

        // 固定句子
        $names = ['col_fix' => '整改单', 'col_inspect' => '巡检单'];
        $this->assertSame('整改单的「巡检备注」留着，不再从巡检单的「备注」带，改成手写，已有内容保留。',
            ResolveSentences::for($p['invalid'][0], 'manual', static fn (string $k): string => $names[$k] ?? ''));
    }

    /** 上一版选过「改成手填」、这一版带入确实断了：不再算会失效；没做到的仍算，并说明 */
    public function test_previous_choice_done_or_not_done(): void
    {
        $base = InspectionFixture::base();
        $first = $this->preview($base, InspectionFixture::candidate());
        $id = $first['invalid'][0]['id'];

        $done = PlanPreview::build(...$this->built($base, InspectionFixture::candidate(true), [$id => 'manual']));
        $this->assertSame([], $done['invalid']);

        $notDone = PlanPreview::build(...$this->built($base, InspectionFixture::candidate(false), [$id => 'manual']));
        $this->assertCount(1, $notDone['invalid']);
        $this->assertStringContainsString('上次选的「留着，改成手填」这版没做到', $notDone['invalid'][0]['text']);
    }

    private function built(Blueprint $base, Blueprint $cand, array $resolved): array
    {
        $before = ReferenceIndex::of($base);
        $after = ReferenceIndex::of($cand);

        return [PlanDiff::compute($base, $cand, $before, $after, true, $resolved), $before, $after, true, new AiGenProposal(['analysis_json' => []])];
    }

    /** T-A6：改源头（不删），带入的字段、统计、打印跟着变 */
    public function test_changing_a_source_marks_its_users_affected(): void
    {
        $base = InspectionFixture::base();
        $fields = InspectionFixture::inspectFields();
        foreach ($fields as &$f) {
            if ($f['id'] === 'fld_ins_store') {
                $f['label'] = '门店';
            }
        }
        unset($f);
        $cand = Blueprint::fromArray(array_replace_recursive($base->toArray(), ['forms' => ['col_inspect' => ['fieldSchema' => $fields]]]));
        $p = $this->preview($base, $cand);

        $this->assertSame('「店名」改名为「门店」', $this->field($p, 'col_inspect', 'fld_ins_store')['text']);
        $this->assertSame('affected', $this->field($p, 'col_fix', 'fld_fix_store')['status']);
        $this->assertSame('因为巡检单的「门店」改了', $this->field($p, 'col_fix', 'fld_fix_store')['cause']['text']);
        $this->assertSame('follows', $p['forms']['df:inspect_stats']['state']);
        $this->assertSame('affected', $p['forms']['col_inspect']['prints'][0]['status']);
        $this->assertSame([], $p['invalid']);
    }

    /** T-A12：满足条件的才算挪；不满足照常删 + 加 */
    public function test_move_heuristic(): void
    {
        $p = $this->preview(InspectionFixture::base(), InspectionFixture::candidate());
        $out = $this->field($p, 'col_inspect', 'fld_ins_due');
        $this->assertFalse($out['move']['data']['auto']);
        $this->assertSame('老数据不会自动搬过去，留在巡检单的老记录里只能查看', $out['move']['data']['text']);

        // 复查单加「整改期限」：复查单是从整改单里选、不是从巡检单选 → 不算挪
        $base = InspectionFixture::base();
        $arr = InspectionFixture::candidate()->toArray();
        $arr['forms']['col_fix']['fieldSchema'] = InspectionFixture::fixFields();
        $arr['forms']['col_recheck']['fieldSchema'][] = InspectionFixture::f('fld_rc_due', 'due', '整改期限', 'date_time');
        $p2 = $this->preview($base, Blueprint::fromArray($arr));
        $this->assertSame('delete', $this->field($p2, 'col_inspect', 'fld_ins_due')['status']);
        $this->assertSame('add', $this->field($p2, 'col_recheck', 'fld_rc_due')['status']);
        $this->assertSame([], array_values(array_filter($p2['links'], static fn (array $l): bool => $l['kind'] === 'move')));
    }

    /** T-A9：第 2 版只标有变化的单据和项 */
    public function test_second_version_marks_only_what_changed(): void
    {
        $base = InspectionFixture::base();
        $v1 = $this->preview($base, InspectionFixture::candidate());
        $arr = InspectionFixture::candidate()->toArray();
        $arr['forms']['col_fix']['fieldSchema'] = array_values(array_filter($arr['forms']['col_fix']['fieldSchema'], static fn (array $f): bool => $f['id'] !== 'fld_fix_remark'));
        $v2 = PlanPreview::withSincePrevious($this->preview($base, Blueprint::fromArray($arr)), $v1, 1);

        $this->assertSame(['col_fix'], $v2['since_previous']['forms']);
        $this->assertContains('col_fix:fld_fix_remark', $v2['since_previous']['items']);
        $this->assertStringStartsWith('比上一版：只动了整改单', $v2['since_previous']['summary']);
        $cards = array_column($v2['cards'], null, 'form');
        $this->assertTrue($cards['col_fix']['changed_since_previous']);
        $this->assertContains('这版有变化', $cards['col_fix']['badges']);
        $this->assertFalse($cards['col_inspect']['changed_since_previous']);
        $this->assertArrayNotHasKey('changed_since_previous', $this->field($v2, 'col_fix', 'fld_fix_store'));
        $this->assertSame([], $v2['invalid']);
    }

    /** 没发布：数据条数一律 none，覆盖范围不提示 */
    public function test_unpublished_system_has_no_real_data(): void
    {
        $p = $this->preview(InspectionFixture::base(), InspectionFixture::candidate(), false);
        $this->assertSame('none', $this->field($p, 'col_inspect', 'fld_ins_remark')['impact']['status']);
        $this->assertNull($p['coverage']['note']);
        $this->assertSame('none', $p['forms']['col_inspect']['records']['status']);
    }

    /** T-A16 / S18：给客户看的文字里不出现 id、key、code、op 名 */
    public function test_plain_text_has_no_technical_words(): void
    {
        $p = $this->preview(InspectionFixture::base(), InspectionFixture::candidate());
        $texts = [];
        $walk = function (mixed $v, string $key) use (&$walk, &$texts): void {
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    if ($k === 'tech') {
                        continue;
                    }
                    $walk($x, is_string($k) ? $k : $key);
                }

                return;
            }
            if (is_string($v) && in_array($key, ['text', 'label', 'note', 'header_note', 'headline', 'summary', 'lines', 'badges', 'effect', 'plain', 'cause', 'what', 'losses', 'unmet', 'name', 'group', 'warn'], true)) {
                $texts[] = $v;
            }
        };
        $walk($p, '');
        $this->assertNotEmpty($texts);
        foreach ($texts as $t) {
            $this->assertDoesNotMatchRegularExpression('/fld_|col_|df:|\be_[0-9a-f]{6}|inv_|add_field|remove_field|update_field|select_data|mappingRules|__target|\{\{/u', $t, $t);
        }
    }
}
