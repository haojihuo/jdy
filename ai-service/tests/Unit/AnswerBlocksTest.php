<?php

namespace Tests\Unit;

use App\Insight\Agent\AnswerBlocks;
use PHPUnit\Framework\TestCase;

/**
 * 回答里的结构化块：按工具真实结果回填表格 / 图表、校验 KPI、核对叙述数字。
 */
class AnswerBlocksTest extends TestCase
{
    private AnswerBlocks $blocks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->blocks = new AnswerBlocks;
    }

    /** @return array<int, array{tool: string, result: array<string, mixed>}> */
    private function aggregateResult(): array
    {
        return [3 => ['tool' => 'aggregate', 'result' => [
            'step' => 3,
            'form' => '日常点检记录',
            'scope' => '全部数据',
            'time' => '点检日期 2026-10-24 ~ 2026-10-30',
            'filters' => [],
            'group_by' => ['车间'],
            'rows' => [
                ['group' => '冲压', '点检单' => 114, '异常项' => 26],
                ['group' => '机加', '点检单' => 171, '异常项' => 21],
                ['group' => '装配', '点检单' => 57, '异常项' => 7],
            ],
            'totals' => ['点检单' => 342, '异常项' => 54],
        ]]];
    }

    /** @return array<string, mixed> */
    private function firstBlock(string $answer, string $kind): array
    {
        $this->assertMatchesRegularExpression('/```jdy:'.$kind.'\n(.*?)\n```/su', $answer);
        preg_match('/```jdy:'.$kind.'\n(.*?)\n```/su', $answer, $m);
        $json = json_decode($m[1], true);
        $this->assertIsArray($json, '块 JSON 必须合法');

        return $json;
    }

    public function test_table_rows_are_replaced_with_tool_data_and_total_added(): void
    {
        // 模型把机加抄成了 170，还把合计写进了表
        $answer = "本周冲压车间异常最多。\n\n```jdy:table\n{\"step\":3,\"title\":\"各车间异常\",\"columns\":[\"车间\",\"点检单\",\"异常项\"],\"rows\":[[\"冲压\",114,26],[\"机加\",170,21],[\"装配\",57,7],[\"合计\",342,54]]}\n```\n\n建议关注冲压。";

        $out = $this->blocks->verify($answer, $this->aggregateResult());
        $table = $this->firstBlock($out['answer'], 'table');

        $this->assertTrue($table['verified']);
        $this->assertSame(['车间', '点检单', '异常项'], $table['columns']);
        $this->assertSame(['text', 'number', 'number'], $table['formats']);
        $this->assertSame([['冲压', 114, 26], ['机加', 171, 21], ['装配', 57, 7]], $table['rows']);
        $this->assertSame(['合计', 342, 54], $table['total']);
        $this->assertSame('日常点检记录', $table['source']['form']);
        $this->assertSame(1, $out['report']['fixed_cells']);
        $this->assertSame([], $out['report']['unverified_numbers']);
        // 块外文字原样保留
        $this->assertStringStartsWith('本周冲压车间异常最多。', $out['answer']);
        $this->assertStringEndsWith('建议关注冲压。', $out['answer']);
    }

    public function test_table_keeps_model_column_selection_and_topn_rows(): void
    {
        $answer = "```jdy:table\n{\"step\":3,\"columns\":[\"车间\",\"异常项（项）\"],\"rows\":[[\"冲压\",26],[\"机加\",21]]}\n```";

        $table = $this->firstBlock($this->blocks->verify($answer, $this->aggregateResult())['answer'], 'table');

        $this->assertSame(['车间', '异常项（项）'], $table['columns'], '对上的表头沿用模型写法（带单位）');
        // 一共才 3 组，一屏放得下：不接受只挑两行，模型点名的排前面、其余补在后面
        $this->assertSame([['冲压', 26], ['机加', 21], ['装配', 7]], $table['rows']);
        $this->assertSame(['合计', 54], $table['total']);
        $this->assertSame('日常点检记录 · 按车间', $table['title']);
    }

    public function test_table_keeps_topn_subset_when_result_is_large(): void
    {
        $rows = [];
        $totals = 0;
        for ($i = 1; $i <= 12; $i++) {
            $rows[] = ['group' => '车间'.$i, '异常项' => 100 - $i];
            $totals += 100 - $i;
        }
        $results = [3 => ['tool' => 'aggregate', 'result' => [
            'step' => 3, 'form' => '日常点检记录', 'scope' => '全部数据', 'time' => '', 'filters' => [],
            'group_by' => ['车间'], 'rows' => $rows, 'totals' => ['异常项' => $totals],
        ]]];
        $answer = "```jdy:table\n{\"step\":3,\"columns\":[\"车间\",\"异常项\"],\"rows\":[[\"车间1\",99],[\"车间2\",98],[\"车间3\",97]]}\n```";

        $table = $this->firstBlock($this->blocks->verify($answer, $results)['answer'], 'table');

        $this->assertSame([['车间1', 99], ['车间2', 98], ['车间3', 97]], $table['rows'], '12 组时尊重模型挑的 Top3');
        $this->assertSame(['合计（全部 12 组）', $totals], $table['total']);
        $this->assertSame(12, $table['total_rows']);
    }

    public function test_table_falls_back_to_all_columns_when_headers_do_not_match(): void
    {
        $answer = "```jdy:table\n{\"step\":3,\"columns\":[\"甲\",\"乙\",\"丙\"],\"rows\":[[\"x\",1,2]]}\n```";

        $table = $this->firstBlock($this->blocks->verify($answer, $this->aggregateResult())['answer'], 'table');

        $this->assertSame(['车间', '点检单', '异常项'], $table['columns']);
        $this->assertCount(3, $table['rows']);
    }

    public function test_table_without_matching_step_is_kept_but_unverified(): void
    {
        $answer = "```jdy:table\n{\"step\":9,\"columns\":[\"a\",\"b\"],\"rows\":[[\"x\",1]]}\n```";

        $out = $this->blocks->verify($answer, $this->aggregateResult());
        $table = $this->firstBlock($out['answer'], 'table');

        $this->assertFalse($table['verified']);
        $this->assertSame([['x', 1]], $table['rows']);
        $this->assertSame('step_missing', $out['report']['blocks'][0]['error']);
    }

    public function test_invalid_json_block_is_left_untouched(): void
    {
        $answer = "```jdy:table\n{step: 3,}\n```";

        $out = $this->blocks->verify($answer, $this->aggregateResult());

        $this->assertSame($answer, $out['answer']);
        $this->assertSame('json_invalid', $out['report']['blocks'][0]['error']);
    }

    public function test_chart_gets_data_injected_sorted_and_limited(): void
    {
        $answer = "```jdy:chart\n{\"step\":3,\"type\":\"pie\",\"series\":[\"异常项\"],\"sort\":\"desc\",\"limit\":2}\n```";

        $chart = $this->firstBlock($this->blocks->verify($answer, $this->aggregateResult())['answer'], 'chart');

        $this->assertTrue($chart['verified']);
        $this->assertSame('pie', $chart['type']);
        $this->assertSame(['车间', '异常项'], $chart['data']['columns']);
        $this->assertSame([['冲压', 26], ['机加', 21]], $chart['data']['rows']);
        $this->assertTrue($chart['truncated']);
    }

    public function test_chart_type_falls_back_sensibly(): void
    {
        $results = [1 => ['tool' => 'aggregate', 'result' => [
            'group_by' => ['点检日期（按日）'],
            'rows' => array_map(static fn (int $d): array => ['group' => '2026-10-'.str_pad((string) $d, 2, '0', STR_PAD_LEFT), '点检单' => $d], range(1, 15)),
            'totals' => ['点检单' => 120],
        ]]];
        $answer = "```jdy:chart\n{\"step\":1,\"type\":\"pie\"}\n```";

        $chart = $this->firstBlock($this->blocks->verify($answer, $results)['answer'], 'chart');

        $this->assertSame('line', $chart['type'], '15 个日期分组要饼图：退成折线');
        $this->assertCount(15, $chart['data']['rows']);
    }

    public function test_chart_type_is_chosen_from_question_and_data_shape(): void
    {
        $groups = static fn (int $n, bool $desc = true): array => [1 => ['tool' => 'aggregate', 'result' => [
            'group_by' => ['车间'],
            'rows' => array_map(static fn (int $i): array => ['group' => '车间'.$i, '异常项' => $desc ? 100 - $i : ($i % 3) * 10 + 5], range(1, $n)),
            'totals' => ['异常项' => 999],
        ]]];
        $type = fn (array $results, string $question, string $block = '{"step":1}'): string => $this->firstBlock($this->blocks->verify("```jdy:chart\n{$block}\n```", $results, $question)['answer'], 'chart')['type'];

        $this->assertSame('pie', $type($groups(4), '各车间异常项占比'), '占比问法 + 少量分组 + 单指标 → 环图');
        $this->assertSame('bar', $type($groups(4), '各车间异常项'), '普通分组 → 柱');
        $this->assertSame('hbar', $type($groups(8), '异常最多的车间排名'), '排名问法 → 横条');
        $this->assertSame('hbar', $type($groups(8), '各车间异常项'), '8 组已按值降序 → 横条');
        $this->assertSame('bar', $type($groups(8, false), '各车间异常项'), '8 组乱序 → 柱');
        $this->assertSame('hbar', $type($groups(4), '各车间异常项占比', '{"step":1,"type":"hbar"}'), '模型点名的合理图型优先');

        // 两期对比默认只画本期 / 上期两根柱，不把变化率混进来
        $compare = [1 => ['tool' => 'compare_periods', 'result' => [
            'metric' => '点检单', 'mode' => '环比', 'current_period' => 'a', 'previous_period' => 'b',
            'total' => ['current' => 162, 'previous' => 180, 'diff' => -18, 'change_pct' => -10.0],
            'by_group' => ['机加' => ['current' => 81, 'previous' => 90, 'diff' => -9, 'change_pct' => -10.0], '冲压' => ['current' => 54, 'previous' => 60, 'diff' => -6, 'change_pct' => -10.0]],
        ]]];
        $chart = $this->firstBlock($this->blocks->verify("```jdy:chart\n{\"step\":1}\n```", $compare, '各产线点检单环比')['answer'], 'chart');
        $this->assertSame('bar', $chart['type']);
        $this->assertSame(['分组', '点检单（本期）', '点检单（上期）'], $chart['data']['columns']);
    }

    public function test_compare_periods_becomes_two_period_table(): void
    {
        $results = [2 => ['tool' => 'compare_periods', 'result' => [
            'form' => '异常处理单', 'metric' => '备件费用', 'mode' => '环比（上一期）',
            'current_period' => '2026-10-24 ~ 2026-10-30', 'previous_period' => '2026-10-17 ~ 2026-10-23',
            'total' => ['current' => 59872, 'previous' => 7239, 'diff' => 52633, 'change_pct' => 727.1],
            'by_group' => [
                'CNC2' => ['current' => 39233, 'previous' => 0, 'diff' => 39233, 'change_pct' => null],
                '250T冲床' => ['current' => 20639, 'previous' => 7239, 'diff' => 13400, 'change_pct' => 185.1],
            ],
        ]]];
        $answer = "备件费用环比 +727.1%。\n\n```jdy:table\n{\"step\":2}\n```";

        $out = $this->blocks->verify($answer, $results);
        $table = $this->firstBlock($out['answer'], 'table');

        $this->assertSame(['分组', '备件费用（本期）', '备件费用（上期）', '变化', '变化率'], $table['columns']);
        $this->assertSame(['text', 'number', 'number', 'number', 'pct'], $table['formats']);
        $this->assertSame(['CNC2', 39233, 0, 39233, null], $table['rows'][0]);
        $this->assertSame(['合计', 59872, 7239, 52633, 727.1], $table['total']);
        $this->assertSame([], $out['report']['unverified_numbers'], '727.1% 在工具结果里');
    }

    public function test_query_rows_becomes_detail_table(): void
    {
        $results = [4 => ['tool' => 'query_rows', 'result' => [
            'form' => '异常处理单',
            'rows' => [
                ['单号' => 'YC-001', '设备' => 'CNC2', '费用' => '1200', '_状态' => 'submitted', '_创建时间' => '2026-10-28 09:00:00'],
                ['单号' => 'YC-002', '设备' => '250T冲床', '费用' => '800', '_状态' => 'submitted', '_创建时间' => '2026-10-29 10:00:00'],
            ],
        ]]];

        $table = $this->firstBlock($this->blocks->verify("```jdy:table\n{\"step\":4,\"title\":\"未修复明细\"}\n```", $results)['answer'], 'table');

        $this->assertSame(['单号', '设备', '费用', '状态', '创建时间'], $table['columns']);
        $this->assertSame('number', $table['formats'][2]);
        $this->assertSame('text', $table['formats'][0]);
        $this->assertNull($table['total']);
    }

    public function test_kpi_items_are_marked_verified_against_tool_numbers(): void
    {
        $answer = "```jdy:kpi\n{\"items\":[{\"label\":\"点检单\",\"value\":342,\"unit\":\"单\"},{\"label\":\"异常率\",\"value\":\"15.8%\",\"trend\":\"up\"},{\"label\":\"瞎编\",\"value\":999}]}\n```";

        $kpi = $this->firstBlock($this->blocks->verify($answer, $this->aggregateResult())['answer'], 'kpi');

        $this->assertTrue($kpi['items'][0]['verified']);
        $this->assertFalse($kpi['items'][1]['verified'], '比率是模型算的，不在结果里');
        $this->assertFalse($kpi['items'][2]['verified']);
        $this->assertSame('up', $kpi['items'][1]['trend']);
    }

    public function test_narrative_numbers_are_audited(): void
    {
        $answer = "本周共 342 单（3 个车间），其中冲压 114 单、异常 26 项（口径 2026-10-24 ~ 2026-10-30，最近 7 天，3 条建议）。另外凭空来的 888 和 5.4 万。";

        $out = $this->blocks->verify($answer, $this->aggregateResult(), '最近 7 天');

        $this->assertSame(['888', '5.4 万'], $out['report']['unverified_numbers'], '342 / 3 组 / 114 / 26 都在结果里');
    }

    public function test_narrative_audit_accepts_derived_numbers_and_ignores_codes(): void
    {
        // 33% = 114/342，57 = 171−114，-45 = 26−71？不存在 → 但 +5 = 26−21 存在；E2E / 10-24～10-30 / -1线 是代号和日期
        $answer = 'E2E 设备点检里（10-24～10-30，对比 10-17～10-23）冲压占 33%，比机加少 57 单，异常多 5 项；机加车间-1线最稳。凭空的 777。';

        $out = $this->blocks->verify($answer, $this->aggregateResult());

        $this->assertSame(['777'], $out['report']['unverified_numbers']);
    }

    public function test_compact_for_history_trims_blocks(): void
    {
        $rows = array_map(static fn (int $i): array => ['g'.$i, $i], range(1, 20));
        $answer = "结论。\n\n```jdy:table\n".json_encode(['title' => 'T', 'step' => 1, 'columns' => ['a', 'b'], 'rows' => $rows, 'formats' => ['text', 'number'], 'source' => ['form' => 'x']])."\n```\n\n```jdy:chart\n{\"title\":\"图\",\"step\":1,\"data\":{\"rows\":[[1,2]]}}\n```";

        $compact = AnswerBlocks::compactForHistory($answer);

        $this->assertStringContainsString('[图表：图（数据同第 1 步）]', $compact);
        $table = $this->firstBlock($compact, 'table');
        $this->assertCount(8, $table['rows']);
        $this->assertSame(12, $table['more_rows']);
        $this->assertArrayNotHasKey('source', $table);
    }
}
