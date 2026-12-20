<?php

namespace App\Insight\Agent;

/**
 * 回答里的结构化块：```jdy:kpi / ```jdy:table / ```jdy:chart 围栏，内容是 JSON。
 *
 * 模型不再手写 Markdown 表格，而是用块声明「我要展示第 N 步工具结果里的哪些列、起什么标题、画什么图」；
 * 这里拿工具的真实结果把块里的数据回填一遍：
 *   - table：按块里的 columns 选列（对不上就全列）、按块里的行选行（对不上就全行），数字一律以工具结果为准；
 *   - chart：把引用那一步的数据直接塞进块（data），前端不再从表格里反解；
 *   - kpi：每个数字在工具结果里找得到就标 verified。
 * 块外叙述里的数字也逐个到工具结果里核对，对不上的记进 report（只记录，不改正文）。
 *
 * 块 JSON 坏了、step 引用不存在、工具结果没有可表格化的数据时，块原样保留并在 report 里记一笔，前端会退化显示。
 */
final class AnswerBlocks
{
    public const KINDS = ['kpi', 'table', 'chart'];

    public const CHART_TYPES = ['bar', 'line', 'pie', 'hbar', 'stacked'];

    public const MAX_TABLE_ROWS = 50;

    /** 分组数不超过这个值的结果一屏放得下，表格一律给全，不接受模型只挑几行 */
    public const SMALL_TABLE_ROWS = 10;

    /** 派生数核对（差值 / 占比）最多拿池里多少个数去两两组合，防止 query_rows 大结果把 CPU 吃掉 */
    private const DERIVED_POOL_CAP = 300;

    public const MAX_CHART_POINTS = 40;

    private const TOTAL_WORDS = ['合计', '总计', '小计', '汇总', '总和', '总数'];

    private const FENCE = '/^```jdy:(kpi|table|chart)[ \t]*\R(.*?)\R```[ \t]*$/msu';

    /**
     * @param  array<int, array{tool: string, result: array<string, mixed>}>  $results  ToolContext::results()
     * @return array{answer: string, report: array<string, mixed>}
     */
    public function verify(string $answer, array $results, string $question = ''): array
    {
        $origins = $this->numberOrigins($results);
        $pool = array_values(array_unique(array_map(static fn (array $o): float => $o[0], $origins), SORT_REGULAR));
        $report = ['blocks' => [], 'fixed_cells' => 0, 'unverified_numbers' => [], 'traced' => [], 'sources' => $this->sources($results)];

        $rewritten = preg_replace_callback(self::FENCE, function (array $m) use ($results, $pool, $question, &$report): string {
            $kind = $m[1];
            $raw = trim($m[2]);
            $json = json_decode($raw, true);
            if (! is_array($json)) {
                $report['blocks'][] = ['kind' => $kind, 'ok' => false, 'error' => 'json_invalid'];

                return $m[0];
            }

            $out = match ($kind) {
                'table' => $this->verifyTable($json, $results, $report),
                'chart' => $this->verifyChart($json, $results, $report, $question),
                'kpi' => $this->verifyKpi($json, $pool, $report),
            };

            return "```jdy:{$kind}\n".json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n```";
        }, $answer);

        if (! is_string($rewritten)) {
            $rewritten = $answer;
        }

        $audit = $this->auditNarrative($rewritten, $pool, $question, $origins);
        $report['unverified_numbers'] = $audit['unverified'];
        $report['traced'] = $audit['traced'];
        $report['has_blocks'] = $report['blocks'] !== [];

        return ['answer' => $rewritten, 'report' => $report];
    }

    /**
     * 每一步取数的口径（表 / 时间 / 范围 / 筛选），前端口径卡与数字溯源都用它。
     *
     * @param  array<int, array{tool: string, result: array<string, mixed>}>  $results
     * @return array<int, array<string, mixed>>
     */
    private function sources(array $results): array
    {
        $out = [];
        foreach ($results as $step => $entry) {
            $r = $entry['result'];
            $src = [
                'tool' => $entry['tool'],
                'form' => is_scalar($r['form'] ?? null) ? (string) $r['form'] : null,
                'time' => is_scalar($r['time'] ?? null) ? (string) $r['time'] : null,
                'scope' => is_scalar($r['scope'] ?? null) ? (string) $r['scope'] : null,
                'filters' => is_array($r['filters'] ?? null) ? array_values(array_filter($r['filters'], 'is_string')) : [],
            ];
            if ($entry['tool'] === 'compare_periods') {
                $src['time'] = trim(($r['current_period'] ?? '').' vs '.($r['previous_period'] ?? ''));
                $src['mode'] = $r['mode'] ?? null;
            }
            if (isset($r['drafts_included']) && (int) $r['drafts_included'] > 0) {
                $src['drafts_included'] = (int) $r['drafts_included'];
            }
            if (is_array($r['group_by'] ?? null) && $r['group_by'] !== []) {
                $src['group_by'] = array_values(array_map('strval', $r['group_by']));
            }
            $out[$step] = array_filter($src, static fn (mixed $v): bool => $v !== null && $v !== []);
        }

        return $out;
    }

    /** 回答里有没有结构化块（前端据此决定要不要再从 Markdown 表格里自动画图） */
    public static function hasBlocks(string $answer): bool
    {
        return preg_match(self::FENCE, $answer) === 1;
    }

    /**
     * 回灌下一轮历史用的精简版：图表只留标题，表格最多留 8 行且去掉 source / formats，省上下文。
     */
    public static function compactForHistory(string $answer): string
    {
        $out = preg_replace_callback(self::FENCE, static function (array $m): string {
            $json = json_decode(trim($m[2]), true);
            if (! is_array($json)) {
                return $m[0];
            }
            if ($m[1] === 'chart') {
                return '[图表：'.($json['title'] ?? '').'（数据同第 '.($json['step'] ?? '?').' 步）]';
            }
            if ($m[1] === 'table') {
                $keep = ['title' => $json['title'] ?? '', 'step' => $json['step'] ?? null, 'columns' => $json['columns'] ?? [], 'rows' => array_slice(is_array($json['rows'] ?? null) ? $json['rows'] : [], 0, 8)];
                if (count($json['rows'] ?? []) > 8) {
                    $keep['more_rows'] = count($json['rows']) - 8;
                }
                if (! empty($json['total'])) {
                    $keep['total'] = $json['total'];
                }

                return "```jdy:table\n".json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n```";
            }

            return $m[0];
        }, $answer);

        return is_string($out) ? $out : $answer;
    }

    // ---------- table ----------

    /**
     * @param  array<string, mixed>  $block
     * @param  array<int, array{tool: string, result: array<string, mixed>}>  $results
     * @return array<string, mixed>
     */
    private function verifyTable(array $block, array $results, array &$report): array
    {
        $step = (int) ($block['step'] ?? 0);
        $entry = $results[$step] ?? null;
        $canonical = $entry !== null ? $this->canonical($entry['tool'], $entry['result']) : null;

        if ($canonical === null) {
            $block['verified'] = false;
            $block['columns'] = $this->stringList($block['columns'] ?? []);
            $block['rows'] = $this->normalizeRows($block['rows'] ?? [], count($block['columns']));
            $report['blocks'][] = ['kind' => 'table', 'ok' => false, 'step' => $step, 'error' => $entry === null ? 'step_missing' : 'not_tabular'];

            return $block;
        }

        $modelColumns = $this->stringList($block['columns'] ?? []);
        [$indexes, $matched] = $this->projectColumns($modelColumns, $canonical['columns']);
        $columns = array_map(static fn (int $i): string => $canonical['columns'][$i], $indexes);
        $formats = array_map(static fn (int $i): string => $canonical['formats'][$i], $indexes);
        // 模型给的表头常带单位（「备件费用（元）」），列对上了就沿用它的写法
        if ($matched) {
            $columns = $modelColumns;
        }

        $modelRows = $this->normalizeRows($block['rows'] ?? [], count($indexes));
        [$rows, $subset] = $this->selectRows($modelRows, $canonical['rows'], $indexes);
        $fixed = $this->countFixedCells($modelRows, $rows);
        $report['fixed_cells'] += $fixed;

        $total = null;
        if ($canonical['total'] !== null && count($canonical['rows']) > 1) {
            $total = array_map(static fn (int $i): mixed => $canonical['total'][$i] ?? null, $indexes);
            $total[0] = $subset ? '合计（全部 '.count($canonical['rows']).' 组）' : '合计';
        }

        $truncated = count($canonical['rows']) > self::MAX_TABLE_ROWS && ! $subset;

        $out = [
            'title' => $this->title($block, $canonical),
            'step' => $step,
            'columns' => $columns,
            'formats' => $formats,
            'rows' => $truncated ? array_slice($rows, 0, self::MAX_TABLE_ROWS) : $rows,
            'total' => $total,
            'verified' => true,
            'truncated' => $truncated,
            'total_rows' => count($canonical['rows']),
            'source' => $canonical['source'],
        ];

        $report['blocks'][] = ['kind' => 'table', 'ok' => true, 'step' => $step, 'rows' => count($out['rows']), 'fixed_cells' => $fixed, 'subset' => $subset];

        return $out;
    }

    // ---------- chart ----------

    /**
     * @param  array<string, mixed>  $block
     * @param  array<int, array{tool: string, result: array<string, mixed>}>  $results
     * @return array<string, mixed>
     */
    private function verifyChart(array $block, array $results, array &$report, string $question = ''): array
    {
        $step = (int) ($block['step'] ?? 0);
        $entry = $results[$step] ?? null;
        $canonical = $entry !== null ? $this->canonical($entry['tool'], $entry['result']) : null;

        // 变化率这种百分比列和数量列不能画在一个坐标轴上；对比结果默认只画「本期 / 上期」两根柱
        $numericCols = $canonical === null ? [] : array_keys(array_filter($canonical['formats'], static fn (string $f, int $i): bool => $i > 0 && $f === 'number', ARRAY_FILTER_USE_BOTH));
        if ($numericCols === [] && $canonical !== null) {
            $numericCols = array_keys(array_filter($canonical['formats'], static fn (string $f, int $i): bool => $i > 0 && $f !== 'text', ARRAY_FILTER_USE_BOTH));
        }
        if ($entry !== null && $entry['tool'] === 'compare_periods' && count($numericCols) >= 2) {
            $numericCols = array_slice($numericCols, 0, 2);
        }

        if ($canonical === null || $canonical['rows'] === [] || $numericCols === []) {
            $block['verified'] = false;
            $block['error'] = $entry === null ? '引用的步骤不存在' : '这一步没有可绘制的数字';
            $report['blocks'][] = ['kind' => 'chart', 'ok' => false, 'step' => $step, 'error' => $entry === null ? 'step_missing' : 'not_chartable'];

            return $block;
        }

        $wanted = $this->stringList($block['series'] ?? []);
        $seriesIdx = [];
        foreach ($wanted as $name) {
            foreach ($numericCols as $i) {
                if ($this->sameColumn($name, $canonical['columns'][$i]) && ! in_array($i, $seriesIdx, true)) {
                    $seriesIdx[] = $i;
                    break;
                }
            }
        }
        if ($seriesIdx === []) {
            $seriesIdx = $numericCols;
        }

        $rows = $canonical['rows'];
        $sort = $block['sort'] ?? null;
        if (in_array($sort, ['asc', 'desc'], true)) {
            $k = $seriesIdx[0];
            usort($rows, static fn (array $a, array $b): int => $sort === 'desc' ? ($b[$k] <=> $a[$k]) : ($a[$k] <=> $b[$k]));
        }
        $limit = (int) ($block['limit'] ?? 0);
        $cap = $limit > 0 ? min($limit, self::MAX_CHART_POINTS) : self::MAX_CHART_POINTS;
        $truncated = count($rows) > $cap;
        $rows = array_slice($rows, 0, $cap);

        $indexes = array_merge([0], $seriesIdx);
        $hintText = $question.' '.(is_scalar($block['title'] ?? null) ? (string) $block['title'] : '');
        $type = $this->chartType((string) ($block['type'] ?? ''), $rows, count($seriesIdx), $entry['tool'], $hintText, $seriesIdx[0]);

        $out = [
            'title' => $this->title($block, $canonical),
            'step' => $step,
            'type' => $type,
            'data' => [
                'columns' => array_map(static fn (int $i): string => $canonical['columns'][$i], $indexes),
                'formats' => array_map(static fn (int $i): string => $canonical['formats'][$i], $indexes),
                'rows' => array_map(static fn (array $r): array => array_map(static fn (int $i): mixed => $r[$i] ?? null, $indexes), $rows),
            ],
            'verified' => true,
            'truncated' => $truncated,
            'source' => $canonical['source'],
        ];

        $report['blocks'][] = ['kind' => 'chart', 'ok' => true, 'step' => $step, 'type' => $type, 'points' => count($rows)];

        return $out;
    }

    /**
     * 选图型：模型点名的优先（不合适时降级），没点名按数据形状 + 问法判断：
     * 时间维度 → 折线；两期对比 → 双柱；占比问法且组数少、单指标 → 环图；
     * 排名问法 / 组数多 / 已按值降序 → 横向条形；多指标问构成 → 堆叠；其余 → 柱状。
     *
     * @param  list<array<int, mixed>>  $rows
     */
    private function chartType(string $requested, array $rows, int $seriesCount, string $tool = '', string $hint = '', int $valueCol = 1): string
    {
        $n = count($rows);
        $timeLike = $n > 0 && count(array_filter($rows, static fn (array $r): bool => preg_match('/^\d{4}([-\/.]\d{1,2}){0,2}|^\d{1,2}月|^Q[1-4]|季度|^W\d|周$/u', (string) ($r[0] ?? '')) === 1)) === $n;

        // 饼图装不下 12 组以上 / 多指标，堆叠至少要两个指标：不合适就交给下面的启发式
        if ($requested === 'pie' && ($n > 12 || $seriesCount > 1)) {
            $requested = '';
        }
        if ($requested === 'stacked' && $seriesCount < 2) {
            $requested = '';
        }
        if (in_array($requested, self::CHART_TYPES, true)) {
            return $requested;
        }
        if ($timeLike) {
            return 'line';
        }
        if ($tool === 'compare_periods') {
            return 'bar';
        }
        $wantsShare = preg_match('/占比|构成|分布|比例|份额|结构/u', $hint) === 1;
        $wantsRank = preg_match('/排名|排行|排序|最高|最低|最多|最少|前\s*\d+|top|从高到低|从低到高|名次/iu', $hint) === 1;
        if ($seriesCount === 1 && $wantsShare && $n >= 2 && $n <= 8) {
            return 'pie';
        }
        if ($seriesCount === 1 && ($n > 12 || ($n >= 6 && ($wantsRank || $this->sortedDesc($rows, $valueCol))))) {
            return 'hbar';
        }
        if ($seriesCount >= 2 && $wantsShare) {
            return 'stacked';
        }
        if ($n > 12) {
            return 'hbar';
        }

        return 'bar';
    }

    /** @param  list<array<int, mixed>>  $rows */
    private function sortedDesc(array $rows, int $col): bool
    {
        $prev = null;
        foreach ($rows as $r) {
            $v = is_numeric($r[$col] ?? null) ? (float) $r[$col] : null;
            if ($v === null) {
                return false;
            }
            if ($prev !== null && $v > $prev) {
                return false;
            }
            $prev = $v;
        }

        return count($rows) >= 2;
    }

    // ---------- kpi ----------

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $block
     * @param  list<float>  $pool
     * @return array<string, mixed>
     */
    private function verifyKpi(array $block, array $pool, array &$report): array
    {
        if (array_is_list($block)) {
            $items = $block;
        } elseif (is_array($block['items'] ?? null)) {
            $items = $block['items'];
        } else {
            $items = isset($block['label']) ? [$block] : [];
        }
        $out = [];
        $verified = 0;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $value = $item['value'] ?? '';
            $n = $this->parseNumber(is_scalar($value) ? (string) $value : '');
            $ok = $n !== null && $this->inPool($n, $pool);
            $verified += $ok ? 1 : 0;
            $out[] = [
                'label' => (string) ($item['label'] ?? ''),
                'value' => is_scalar($value) ? $value : '',
                'unit' => isset($item['unit']) && is_scalar($item['unit']) ? (string) $item['unit'] : null,
                'delta' => isset($item['delta']) && is_scalar($item['delta']) ? (string) $item['delta'] : null,
                'trend' => in_array($item['trend'] ?? null, ['up', 'down', 'flat'], true) ? $item['trend'] : null,
                'verified' => $ok,
            ];
        }
        $report['blocks'][] = ['kind' => 'kpi', 'ok' => true, 'items' => count($out), 'verified' => $verified];

        return ['items' => array_slice($out, 0, 6)];
    }

    // ---------- 工具结果 → 规范表 ----------

    /**
     * @param  array<string, mixed>  $r
     * @return array{columns: list<string>, formats: list<string>, rows: list<array<int, mixed>>, total: array<int, mixed>|null, source: array<string, mixed>}|null
     */
    public function canonical(string $tool, array $r): ?array
    {
        $source = array_filter([
            'tool' => $tool,
            'form' => $r['form'] ?? null,
            'time' => $r['time'] ?? null,
            'scope' => $r['scope'] ?? null,
            'filters' => ($r['filters'] ?? []) ?: null,
        ], static fn (mixed $v): bool => $v !== null);

        switch ($tool) {
            case 'aggregate':
                $totals = is_array($r['totals'] ?? null) ? $r['totals'] : [];
                $metrics = array_keys($totals);
                $groupBy = is_array($r['group_by'] ?? null) ? array_values(array_map('strval', $r['group_by'])) : [];
                $rawRows = is_array($r['rows'] ?? null) ? $r['rows'] : [];
                if ($metrics === [] && $rawRows !== []) {
                    $metrics = array_values(array_filter(array_keys($rawRows[0]), static fn (string $k): bool => $k !== 'group'));
                }
                if ($metrics === []) {
                    return null;
                }
                if ($groupBy === []) {
                    $vals = $totals !== [] ? array_values($totals) : array_map(static fn (string $m): mixed => $rawRows[0][$m] ?? null, $metrics);

                    return [
                        'columns' => $metrics,
                        'formats' => array_fill(0, count($metrics), 'number'),
                        'rows' => [$vals],
                        'total' => null,
                        'source' => $source,
                    ];
                }
                $rows = [];
                foreach ($rawRows as $row) {
                    $line = [(string) ($row['group'] ?? '')];
                    foreach ($metrics as $m) {
                        $line[] = $row[$m] ?? 0;
                    }
                    $rows[] = $line;
                }
                // 前端「看明细」要知道这张表是按什么分的组
                $source['group_by'] = $groupBy;

                return [
                    'columns' => array_merge([implode(' / ', $groupBy)], $metrics),
                    'formats' => array_merge(['text'], array_fill(0, count($metrics), 'number')),
                    'rows' => $rows,
                    'total' => $totals !== [] ? array_merge(['合计'], array_values($totals)) : null,
                    'source' => $source,
                ];

            case 'compare_periods':
                $source['time'] = ($r['current_period'] ?? '').' vs '.($r['previous_period'] ?? '').'（'.($r['mode'] ?? '').'）';
                $pack = static fn (string $name, array $d): array => [$name, $d['current'] ?? null, $d['previous'] ?? null, $d['diff'] ?? null, $d['change_pct'] ?? null];
                $formats = ['text', 'number', 'number', 'number', 'pct'];
                $metric = (string) ($r['metric'] ?? '指标');
                if (is_array($r['by_group'] ?? null) && $r['by_group'] !== []) {
                    $rows = [];
                    foreach ($r['by_group'] as $g => $d) {
                        if (is_array($d)) {
                            $rows[] = $pack((string) $g, $d);
                        }
                    }

                    return [
                        'columns' => ['分组', $metric.'（本期）', $metric.'（上期）', '变化', '变化率'],
                        'formats' => $formats,
                        'rows' => $rows,
                        'total' => is_array($r['total'] ?? null) ? $pack('合计', $r['total']) : null,
                        'source' => $source,
                    ];
                }
                if (! is_array($r['total'] ?? null)) {
                    return null;
                }

                return [
                    'columns' => ['指标', '本期', '上期', '变化', '变化率'],
                    'formats' => $formats,
                    'rows' => [$pack($metric, $r['total'])],
                    'total' => null,
                    'source' => $source,
                ];

            case 'query_rows':
                $rawRows = is_array($r['rows'] ?? null) ? $r['rows'] : [];
                if ($rawRows === [] || ! is_array($rawRows[0])) {
                    return null;
                }
                $keys = array_keys($rawRows[0]);
                $columns = array_map(static fn (string $k): string => ltrim($k, '_'), $keys);
                $rows = [];
                foreach ($rawRows as $row) {
                    $rows[] = array_map(static fn (string $k): mixed => is_scalar($row[$k] ?? null) || $row[$k] === null ? ($row[$k] ?? '') : json_encode($row[$k], JSON_UNESCAPED_UNICODE), $keys);
                }
                $formats = [];
                foreach ($keys as $i => $k) {
                    $allNumeric = $rows !== [] && count(array_filter($rows, fn (array $row): bool => $row[$i] === '' || $row[$i] === null || $this->parseNumber((string) $row[$i]) !== null)) === count($rows)
                        && count(array_filter($rows, static fn (array $row): bool => $row[$i] !== '' && $row[$i] !== null)) > 0;
                    $formats[] = $allNumeric && $i > 0 ? 'number' : 'text';
                }

                return ['columns' => $columns, 'formats' => $formats, 'rows' => $rows, 'total' => null, 'source' => $source];

            case 'distinct_values':
                $fields = is_array($r['fields'] ?? null) ? $r['fields'] : [];
                if ($fields === []) {
                    return null;
                }
                $rows = [];
                foreach ($fields as $f) {
                    if (! is_array($f)) {
                        continue;
                    }
                    $values = is_array($f['values'] ?? null) ? $f['values'] : [];
                    $rows[] = [(string) ($f['label'] ?? $f['field'] ?? ''), (int) ($f['count'] ?? count($values)), implode('、', array_slice(array_map('strval', $values), 0, 30)).(count($values) > 30 ? ' …' : '')];
                }

                return ['columns' => ['字段', '取值数', '取值'], 'formats' => ['text', 'number', 'text'], 'rows' => $rows, 'total' => null, 'source' => $source];
        }

        return null;
    }

    // ---------- 列 / 行匹配 ----------

    /**
     * 模型给的表头 → 规范表的列下标。全部对得上才按模型的选列与顺序，否则用全部列。
     *
     * @param  list<string>  $model
     * @param  list<string>  $canonical
     * @return array{0: list<int>, 1: bool}  下标列表、是否按模型的表头对上了
     */
    private function projectColumns(array $model, array $canonical): array
    {
        $all = array_keys($canonical);
        if ($model === [] || count($model) > count($canonical)) {
            return [$all, false];
        }
        $used = [];
        $pending = [];
        foreach ($model as $pos => $name) {
            $hit = null;
            foreach ($canonical as $i => $label) {
                if (! in_array($i, $used, true) && $this->sameColumn($name, $label)) {
                    $hit = $i;
                    break;
                }
            }
            if ($hit === null) {
                $pending[$pos] = $name;
                $used[$pos] = -1;

                continue;
            }
            $used[$pos] = $hit;
        }
        // 第一列是分组名，模型常随手叫「名称」「项目」：没对上且规范表第 0 列还空着，就归它
        if (isset($pending[0]) && ! in_array(0, $used, true)) {
            $used[0] = 0;
            unset($pending[0]);
        }
        if ($pending !== []) {
            return [$all, false];
        }
        ksort($used);

        return [array_values($used), true];
    }

    private function sameColumn(string $a, string $b): bool
    {
        $na = $this->normalizeLabel($a);
        $nb = $this->normalizeLabel($b);
        if ($na === '' || $nb === '') {
            return false;
        }
        if ($na === $nb) {
            return true;
        }
        $short = mb_strlen($na) <= mb_strlen($nb) ? $na : $nb;
        $long = $short === $na ? $nb : $na;

        return mb_strlen($short) >= 2 && str_contains($long, $short);
    }

    private function normalizeLabel(string $s): string
    {
        $s = preg_replace('/[（(][^）)]*[）)]/u', '', $s) ?? $s;
        $s = str_replace(['**', ' ', '　', '：', ':'], '', $s);

        return mb_strtolower(trim($s));
    }

    /**
     * 模型列出的行全在规范表里（按第一列对）且少于全部 → 按模型的顺序取这些行；否则全部行。
     *
     * @param  list<array<int, mixed>>  $modelRows
     * @param  list<array<int, mixed>>  $canonicalRows
     * @param  list<int>  $indexes
     * @return array{0: list<array<int, mixed>>, 1: bool}
     */
    private function selectRows(array $modelRows, array $canonicalRows, array $indexes): array
    {
        $project = static fn (array $row): array => array_map(static fn (int $i): mixed => $row[$i] ?? null, $indexes);
        $byKey = [];
        foreach ($canonicalRows as $row) {
            $byKey[$this->rowKey((string) ($row[0] ?? ''))] = $row;
        }

        $picked = [];
        foreach ($modelRows as $row) {
            $key = $this->rowKey((string) ($row[0] ?? ''));
            if ($this->isTotalWord($key)) {
                continue;
            }
            if (! isset($byKey[$key])) {
                $picked = null;
                break;
            }
            $picked[$key] = $byKey[$key];
        }

        if ($picked !== null && $picked !== [] && count($picked) < count($canonicalRows) && $indexes[0] === 0) {
            // 结果本来就不多（一屏放得下）时不接受「只挑几行」：模型挑过的行按它的顺序排前面，其余按原顺序补齐
            if (count($canonicalRows) <= self::SMALL_TABLE_ROWS) {
                foreach ($canonicalRows as $row) {
                    $key = $this->rowKey((string) ($row[0] ?? ''));
                    $picked[$key] ??= $row;
                }

                return [array_map($project, array_values($picked)), false];
            }

            return [array_map($project, array_values($picked)), true];
        }

        return [array_map($project, $canonicalRows), false];
    }

    private function rowKey(string $s): string
    {
        return mb_strtolower(trim(str_replace(['**', ' ', '　'], '', $s)));
    }

    private function isTotalWord(string $s): bool
    {
        foreach (self::TOTAL_WORDS as $w) {
            if (str_starts_with($s, mb_strtolower($w))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 模型抄的数字和真实数字有几格不一样（只为记录，不影响结果）。
     *
     * @param  list<array<int, mixed>>  $modelRows
     * @param  list<array<int, mixed>>  $finalRows
     */
    private function countFixedCells(array $modelRows, array $finalRows): int
    {
        $byKey = [];
        foreach ($finalRows as $row) {
            $byKey[$this->rowKey((string) ($row[0] ?? ''))] = $row;
        }
        $fixed = 0;
        foreach ($modelRows as $row) {
            $key = $this->rowKey((string) ($row[0] ?? ''));
            if (! isset($byKey[$key])) {
                continue;
            }
            foreach ($row as $j => $cell) {
                if ($j === 0) {
                    continue;
                }
                $a = $this->parseNumber(is_scalar($cell) ? (string) $cell : '');
                $b = $this->parseNumber(is_scalar($byKey[$key][$j] ?? null) ? (string) $byKey[$key][$j] : '');
                if ($a !== null && $b !== null && ! $this->numEq($a, $b)) {
                    $fixed++;
                }
            }
        }

        return $fixed;
    }

    /** @param  array<string, mixed>  $block */
    private function title(array $block, array $canonical): string
    {
        $t = isset($block['title']) && is_scalar($block['title']) ? trim((string) $block['title']) : '';
        if ($t !== '') {
            return mb_substr($t, 0, 60);
        }
        $form = (string) ($canonical['source']['form'] ?? '');
        $dim = (string) ($canonical['columns'][0] ?? '');

        return trim($form.($dim !== '' && ($canonical['formats'][0] ?? '') === 'text' ? ' · 按'.$dim : ''));
    }

    // ---------- 叙述数字核对 ----------

    /**
     * 块外文字里的数字，哪些在工具结果里找不到。日期 / 年份 / 序号 / 「最近 7 天」这类不算。
     *
     * @param  list<float>  $pool
     * @param  list<array{0: float, 1: int}>  $origins  数字 → 来自第几步
     * @return array{unverified: list<string>, traced: list<array{text: string, step: int}>}
     */
    private function auditNarrative(string $answer, array $pool, string $question, array $origins = []): array
    {
        $text = preg_replace(self::FENCE, '', $answer) ?? $answer;
        $text = preg_replace('/```.*?```/su', '', $text) ?? $text;
        $text = preg_replace('/\d{4}[-\/年]\d{1,2}([-\/月]\d{1,2}日?)?/u', '', $text) ?? $text;
        // 「10-02～10-31」「09-02 ~ 10-01」这类月-日区间（含全角波浪线）
        $text = preg_replace('/\d{1,2}[-\/]\d{1,2}(\s*[~～—–至到-]\s*\d{1,2}[-\/]\d{1,2})?/u', '', $text) ?? $text;
        $text = preg_replace('/\d{4}\s*年|\d{1,2}\s*月(?!\s*[份])|\d{1,2}\s*(日|号|点|时|分钟?|秒)/u', '', $text) ?? $text;
        // 「E2E」「Q3」「MES2」这类带数字的代号，以及「-1线」「3号机」「2班」这类名称里的编号
        $text = preg_replace('/[A-Za-z][A-Za-z0-9]*\d[A-Za-z0-9]*/u', '', $text) ?? $text;
        $text = preg_replace('/[-－]?\d+\s*(线|号线|号机|号|班|期|区|楼|层|栋|仓|库)(?![\d%])/u', '', $text) ?? $text;
        $text = preg_replace('/^\s*\d+[.、)]\s/mu', '', $text) ?? $text;
        $text = preg_replace('/#+\s*\d+/u', '', $text) ?? $text;
        $text = preg_replace('/(最近|近|过去|前|后|连续)\s*\d+\s*(天|日|周|个月|月|年|小时)/u', '', $text) ?? $text;
        $text = preg_replace('/\d+\s*(条|个|项|点)?\s*(建议|关注|方面|步骤|部分|方向)/u', '', $text) ?? $text;

        preg_match_all('/-?\d+(?:[.,]\d+)*(?:\.\d+)?\s*(%|万|亿)?/u', $text, $m, PREG_SET_ORDER);
        preg_match_all('/\d+(?:[.,]\d+)?/u', $question, $q);
        $fromQuestion = array_map(fn (string $s): ?float => $this->parseNumber($s), $q[0]);

        $out = [];
        $traced = [];
        $tracedSeen = [];
        foreach ($m as $hit) {
            $n = $this->parseNumber($hit[0]);
            if ($n === null || abs($n) <= 1) {
                continue;
            }
            foreach ($fromQuestion as $qn) {
                if ($qn !== null && $this->numEq($n, $qn)) {
                    continue 2;
                }
            }
            $label = trim($hit[0]);
            $step = $this->originStep($n, $origins);
            if ($step !== null) {
                // 有出处：记下「这个写法的数字来自第几步」，前端据此做悬停溯源
                if (! isset($tracedSeen[$label]) && count($traced) < 60) {
                    $tracedSeen[$label] = true;
                    $traced[] = ['text' => $label, 'step' => $step];
                }

                continue;
            }
            if ($this->isDerived($n, str_contains($label, '%'), $pool)) {
                continue;
            }
            if (! in_array($label, $out, true)) {
                $out[] = $label;
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return ['unverified' => $out, 'traced' => $traced];
    }

    /**
     * 工具结果里的所有数字（递归）及其所在步骤，分组表的行数也算（「3 个车间」）。
     *
     * @param  array<int, array{tool: string, result: array<string, mixed>}>  $results
     * @return list<array{0: float, 1: int}>
     */
    private function numberOrigins(array $results): array
    {
        $origins = [];
        foreach ($results as $step => $entry) {
            $walk = function (mixed $v) use (&$walk, &$origins, $step): void {
                if (is_int($v) || is_float($v)) {
                    $origins[] = [(float) $v, (int) $step];
                } elseif (is_string($v)) {
                    $n = $this->parseNumber($v);
                    if ($n !== null && preg_match('/^\s*[-+]?[\d,.]+\s*%?\s*$/', $v) === 1) {
                        $origins[] = [$n, (int) $step];
                    }
                } elseif (is_array($v)) {
                    foreach ($v as $k => $item) {
                        if ($k === 'step') {
                            continue;
                        }
                        $walk($item);
                    }
                }
            };
            $walk($entry['result']);
            if (isset($entry['result']['rows']) && is_array($entry['result']['rows'])) {
                $origins[] = [(float) count($entry['result']['rows']), (int) $step];
            }
        }

        return $origins;
    }

    /**
     * 数字来自哪一步（第一个对得上的）。
     *
     * @param  list<array{0: float, 1: int}>  $origins
     */
    private function originStep(float $n, array $origins): ?int
    {
        foreach ($origins as [$value, $step]) {
            if ($this->numEq($n, $value)) {
                return $step;
            }
        }

        return null;
    }

    /** @param  list<float>  $pool */
    private function inPool(float $n, array $pool): bool
    {
        foreach ($pool as $p) {
            if ($this->numEq($n, $p)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 模型自己算出来的派生数：两数之差 / 之和（「-18 单」「+5 项」），或两数之比（「占 50%」「55%」「环比 -10%」）。
     * 这些数不在工具结果里，但能由结果推出来，不算编造。
     *
     * @param  list<float>  $pool
     */
    private function isDerived(float $n, bool $isPct, array $pool): bool
    {
        $pool = array_slice($pool, 0, self::DERIVED_POOL_CAP);
        $count = count($pool);
        for ($i = 0; $i < $count; $i++) {
            $a = $pool[$i];
            for ($j = 0; $j < $count; $j++) {
                if ($i === $j) {
                    continue;
                }
                $b = $pool[$j];
                if ($isPct) {
                    if ($b == 0.0) {
                        continue;
                    }
                    // 占比 a/b，或增幅 (a-b)/b；百分比允许 0.6 个点的四舍五入误差
                    if (abs($a / $b * 100 - $n) <= 0.6 || abs(($a - $b) / $b * 100 - $n) <= 0.6) {
                        return true;
                    }
                } elseif ($this->numEq($n, $a - $b) || ($i < $j && $this->numEq($n, $a + $b))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 允许千分位 / 四舍五入 / 「万」级缩写造成的差异 */
    private function numEq(float $a, float $b): bool
    {
        if (abs($a - $b) <= max(0.051, abs($b) * 0.005)) {
            return true;
        }
        if ($b != 0 && abs($a * 10000 - $b) <= abs($b) * 0.01) {
            return true;
        }
        if (abs(round($b) - $a) < 0.0001 || abs(round($b, 1) - $a) < 0.0001) {
            return true;
        }

        return false;
    }

    private function parseNumber(string $s): ?float
    {
        $s = trim(str_replace(['**', ',', '，', ' ', '　', '+', '↑', '↓'], '', $s));
        if ($s === '' || $s === '-' || $s === '—') {
            return null;
        }
        if (preg_match('/^(-?\d+(?:\.\d+)?)\s*(%|万|亿)?/u', $s, $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];

        return match ($m[2] ?? '') {
            '万' => $n * 10000,
            '亿' => $n * 100000000,
            default => $n,
        };
    }

    // ---------- 杂项 ----------

    /** @return list<string> */
    private function stringList(mixed $v): array
    {
        if (! is_array($v)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $x): string => is_scalar($x) ? trim((string) $x) : '', $v));
    }

    /**
     * @param  mixed  $rows
     * @return list<array<int, mixed>>
     */
    private function normalizeRows(mixed $rows, int $width): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $row = array_values($row);
            if ($width > 0) {
                $row = array_slice(array_pad($row, $width, null), 0, $width);
            }
            $out[] = $row;
        }

        return $out;
    }
}
