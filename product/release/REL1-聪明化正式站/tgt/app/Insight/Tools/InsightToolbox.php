<?php

namespace App\Insight\Tools;

use App\Insight\Access\LocalAggregator;
use App\Insight\Semantic\SemanticCardBuilder;
use App\Models\AiFormSemantic;

/**
 * 问数 Agent 能用的全部工具：只读、带硬限、按提问者数据范围取数。
 *
 * 每个工具返回给模型的是一个 JSON 数组；同时往 ToolContext 记一条 step（给前端的「正在查询 xxx」卡片）。
 * 失败以 ToolException 抛出，由 Agent 翻成 tool 消息喂回模型让它换个查法，不会中断整轮。
 */
class InsightToolbox
{
    public const MAX_ROWS = 50;

    public const MAX_GROUPS = 200;

    private const AGGREGATIONS = ['sum', 'avg', 'count', 'distinct_count', 'min', 'max'];

    private const GRANULARITIES = ['year', 'year_quarter', 'year_month', 'year_week', 'year_month_day'];

    private const OPERATORS = ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte', 'between', 'is_empty', 'is_not_empty'];

    /** OpenAI function-calling 格式的工具定义 */
    public function definitions(): array
    {
        $filterSchema = [
            'type' => 'array',
            'description' => '筛选条件（AND）。value：eq/neq/contains/gt/gte/lt/lte 传单值；in/not_in 传数组；between 传 [起, 止]（日期用 YYYY-MM-DD，含首尾）；is_empty/is_not_empty 不传',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'field' => ['type' => 'string', 'description' => '字段 code'],
                    'operator' => ['type' => 'string', 'enum' => self::OPERATORS],
                    'value' => ['description' => '按 operator 的要求传'],
                ],
                'required' => ['field', 'operator'],
            ],
        ];

        $timeSchema = [
            'type' => 'object',
            'description' => '时间范围。不传 field 时用表单的 business_date_field；start/end 为 YYYY-MM-DD（含首尾）。先用 resolve_time 把「本周」之类翻成具体日期',
            'properties' => [
                'field' => ['type' => 'string'],
                'start' => ['type' => 'string'],
                'end' => ['type' => 'string'],
            ],
            'required' => ['start', 'end'],
        ];

        return [
            $this->tool('list_forms', '列出当前系统里所有可查询的表单：名称、用途、口语同义词、业务日期字段、可统计的数字字段与可分组的字段。回答任何业务问题前先调它选表。', [
                'type' => 'object',
                'properties' => new \stdClass,
            ]),
            $this->tool('describe_form', '看一张表单的完整字段清单：每个字段的 code / 名称 / 类型 / 可选值 / 单位 / 关联表，以及查询注意事项。', [
                'type' => 'object',
                'properties' => ['form_key' => ['type' => 'string', 'description' => 'list_forms 返回的 form_key']],
                'required' => ['form_key'],
            ]),
            $this->tool('resolve_time', '把自然语言时间（今天、本周、上个月、最近7天、10月、第三季度、2026-10-01到2026-10-15…）翻成绝对日期区间，并给出上一期与去年同期区间。', [
                'type' => 'object',
                'properties' => ['phrase' => ['type' => 'string', 'description' => '时间短语；问题没提时间就传"今天"']],
                'required' => ['phrase'],
            ]),
            $this->tool('aggregate', '对一张表单做分组统计（求和/平均/计数/去重计数/最大/最小），最多 2 个分组维度，日期维度可按年/季/月/周/日分桶。这是回答「多少」「趋势」「占比」「排名」的主力工具。', [
                'type' => 'object',
                'properties' => [
                    'form_key' => ['type' => 'string'],
                    'metrics' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'field' => ['type' => 'string', 'description' => '字段 code；count 时可传任意字段'],
                                'aggregation' => ['type' => 'string', 'enum' => self::AGGREGATIONS],
                                'name' => ['type' => 'string', 'description' => '给这个指标起的名字，如"产量"'],
                            ],
                            'required' => ['field', 'aggregation'],
                        ],
                    ],
                    'dimensions' => [
                        'type' => 'array',
                        'maxItems' => 2,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'field' => ['type' => 'string'],
                                'granularity' => ['type' => 'string', 'enum' => self::GRANULARITIES, 'description' => '日期字段才需要'],
                            ],
                            'required' => ['field'],
                        ],
                    ],
                    'filters' => $filterSchema,
                    'time' => $timeSchema,
                    'sort' => ['type' => 'string', 'enum' => ['metric_desc', 'metric_asc', 'name_asc', 'name_desc'], 'description' => '按指标或分组名排序；时间趋势请用 name_asc'],
                    'limit' => ['type' => 'integer', 'description' => '最多返回多少组，默认 50，上限 200'],
                    'exclude_drafts' => ['type' => 'boolean', 'description' => '是否排除草稿，默认 true'],
                ],
                'required' => ['form_key', 'metrics'],
            ]),
            $this->tool('compare_periods', '同一指标在「本期 vs 上一期 / 去年同期」的对比：返回两期数值、差值与变化率。做环比 / 同比时用它，不用自己调两次 aggregate。', [
                'type' => 'object',
                'properties' => [
                    'form_key' => ['type' => 'string'],
                    'metric' => [
                        'type' => 'object',
                        'properties' => [
                            'field' => ['type' => 'string'],
                            'aggregation' => ['type' => 'string', 'enum' => self::AGGREGATIONS],
                        ],
                        'required' => ['field', 'aggregation'],
                    ],
                    'time' => $timeSchema,
                    'mode' => ['type' => 'string', 'enum' => ['previous', 'last_year'], 'description' => 'previous=环比上一期；last_year=同比去年同期'],
                    'dimension' => ['type' => 'string', 'description' => '可选：按这个字段分组对比（如产线），每组各给两期值'],
                    'filters' => $filterSchema,
                ],
                'required' => ['form_key', 'metric', 'time'],
            ]),
            $this->tool('distinct_values', '看某些字段实际出现过哪些值（产线名、客户名、状态…）。用户提到的名字跟选项对不上、或要知道有哪些分类时用。', [
                'type' => 'object',
                'properties' => [
                    'form_key' => ['type' => 'string'],
                    'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 5],
                    'filters' => $filterSchema,
                    'time' => $timeSchema,
                ],
                'required' => ['form_key', 'fields'],
            ]),
            $this->tool('query_rows', '取明细行（最多 50 行）。用于：看具体是哪几单、找最新一条记录、核对异常值。统计类问题不要用它，用 aggregate。', [
                'type' => 'object',
                'properties' => [
                    'form_key' => ['type' => 'string'],
                    'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要返回的字段 code；不传则返回语义卡里的主要字段'],
                    'filters' => $filterSchema,
                    'time' => $timeSchema,
                    'sort' => [
                        'type' => 'object',
                        'properties' => ['field' => ['type' => 'string'], 'order' => ['type' => 'string', 'enum' => ['asc', 'desc']]],
                    ],
                    'limit' => ['type' => 'integer', 'description' => '默认 20，上限 50'],
                    'exclude_drafts' => ['type' => 'boolean'],
                ],
                'required' => ['form_key'],
            ]),
        ];
    }

    /**
     * 执行一个工具。返回给模型的 JSON 可序列化数组。
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    public function execute(string $name, array $args, ToolContext $ctx): array
    {
        $ctx->registerCall();
        $started = microtime(true);

        try {
            $result = match ($name) {
                'list_forms' => $this->listForms($ctx),
                'describe_form' => $this->describeForm($ctx, $args),
                'resolve_time' => $this->resolveTime($ctx, $args),
                'aggregate' => $this->aggregate($ctx, $args),
                'compare_periods' => $this->comparePeriods($ctx, $args),
                'distinct_values' => $this->distinctValues($ctx, $args),
                'query_rows' => $this->queryRows($ctx, $args),
                default => throw new ToolException('未知工具 '.$name.'，可用：list_forms/describe_form/resolve_time/aggregate/compare_periods/distinct_values/query_rows', 'unknown_tool'),
            };
        } catch (ToolException $e) {
            $ctx->addStep([
                'tool' => $name,
                'title' => $this->stepTitle($name, $args, $ctx),
                'status' => 'failed',
                'error' => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            throw $e;
        }

        $ctx->addStep([
            'tool' => $name,
            'title' => $this->stepTitle($name, $args, $ctx),
            'status' => 'done',
            'args' => $this->publicArgs($args),
            'summary' => $result['__summary'] ?? null,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
        unset($result['__summary']);

        return $result;
    }

    /** 给前端步骤卡的一句话，如「正在查询 生产日报」 */
    public function stepTitle(string $name, array $args, ToolContext $ctx): string
    {
        $formName = null;
        if (isset($args['form_key']) && is_string($args['form_key'])) {
            $formName = $ctx->card($args['form_key'])?->name ?? $args['form_key'];
        }

        return match ($name) {
            'list_forms' => '正在查看「'.$ctx->systemName.'」有哪些表单',
            'describe_form' => '正在查看「'.$formName.'」的字段',
            'resolve_time' => '正在确认时间范围：'.(string) ($args['phrase'] ?? ''),
            'aggregate' => '正在统计「'.$formName.'」',
            'compare_periods' => '正在对比「'.$formName.'」两期数据',
            'distinct_values' => '正在查看「'.$formName.'」的取值',
            'query_rows' => '正在查询「'.$formName.'」明细',
            default => '正在执行 '.$name,
        };
    }

    // ---------- 各工具 ----------

    /** list_forms 里每张表最多列几个维度；一套系统 60 张表、每张 15 个维度，全列出来会把结果撑过截断线 */
    private const LIST_DIMENSIONS = 6;

    private function listForms(ToolContext $ctx): array
    {
        $forms = [];
        foreach ($ctx->cards as $card) {
            $c = $card->card ?? [];
            $byCode = array_column($c['fields'] ?? [], null, 'code');
            $label = static fn (string $code): string => (string) ($byCode[$code]['label'] ?? $code);

            $dims = $c['dimensions'] ?? [];
            $dimList = array_map(static fn (string $code): string => $code.'='.$label($code), array_slice($dims, 0, self::LIST_DIMENSIONS));
            if (count($dims) > self::LIST_DIMENSIONS) {
                $dimList[] = '…另 '.(count($dims) - self::LIST_DIMENSIONS).' 个，见 describe_form';
            }

            $forms[] = array_filter([
                'form_key' => $card->formKey(),
                'name' => $card->name,
                'purpose' => mb_substr((string) ($c['purpose'] ?? ''), 0, 60),
                'synonyms' => array_slice($c['synonyms'] ?? [], 0, 5),
                'business_date' => isset($c['business_date_field']) ? $c['business_date_field'].'='.$label($c['business_date_field']) : null,
                'metrics' => array_map(static fn (string $code): string => $code.'='.$label($code), $c['metrics'] ?? []),
                'dimensions' => $dimList,
                'relations' => array_map(static fn (array $r): string => $r['field'].'→'.$r['target_form_key'], $c['relations'] ?? []),
                'stale' => $card->stale ? '结构可能已变更，字段以 describe_form 为准' : null,
            ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return [
            'system' => $ctx->systemName,
            'forms' => $forms,
            'note' => 'metrics/dimensions/business_date 的格式是 code=名称；查询时用 code。没列 metrics 的表只能数条数（count）。'
                .'你（提问者）在每张表上的数据范围会随 aggregate / describe_form 的结果一起返回（scope / your_scope），回答里要提到。',
            '__summary' => count($forms).' 张表单',
        ];
    }

    private function describeForm(ToolContext $ctx, array $args): array
    {
        $card = $this->requireCard($ctx, $args);
        $c = $card->card ?? [];
        $access = $ctx->accessFor($card);

        $fields = array_map(static function (array $f): array {
            unset($f['description']);

            return $f;
        }, $c['fields'] ?? []);

        return [
            'form_key' => $card->formKey(),
            'name' => $card->name,
            'purpose' => $c['purpose'] ?? '',
            'synonyms' => $c['synonyms'] ?? [],
            'business_date_field' => $c['business_date_field'] ?? null,
            'fields' => $fields,
            'metrics' => $c['metrics'] ?? [],
            'dimensions' => $c['dimensions'] ?? [],
            'date_fields' => $c['date_fields'] ?? [],
            'relations' => $c['relations'] ?? [],
            'subforms' => $c['subforms'] ?? [],
            'caveats' => $c['caveats'] ?? [],
            'your_scope' => $access->toArray(),
            '__summary' => count($fields).' 个字段',
        ];
    }

    private function resolveTime(ToolContext $ctx, array $args): array
    {
        $phrase = trim((string) ($args['phrase'] ?? ''));
        $resolved = $ctx->time->resolve($phrase === '' ? '今天' : $phrase);
        $resolved['__summary'] = $resolved['label'];

        return $resolved;
    }

    private function aggregate(ToolContext $ctx, array $args): array
    {
        $card = $this->requireCard($ctx, $args);
        $c = $card->card ?? [];
        $byCode = array_column($c['fields'] ?? [], null, 'code');

        $metrics = $this->normalizeMetrics($args['metrics'] ?? null, $byCode);
        $dimensions = $this->normalizeDimensions($args['dimensions'] ?? null, $byCode);
        $filters = $this->normalizeFilters($args['filters'] ?? null, $byCode);
        $filters = array_merge($filters, $this->timeFilter($args['time'] ?? null, $c, $byCode));
        $excludeDrafts = (bool) ($args['exclude_drafts'] ?? true);
        $limit = max(1, min(self::MAX_GROUPS, (int) ($args['limit'] ?? 50)));
        $sort = in_array($args['sort'] ?? null, ['metric_desc', 'metric_asc', 'name_asc', 'name_desc'], true) ? $args['sort'] : ($dimensions !== [] && $this->hasDateDimension($dimensions, $byCode) ? 'name_asc' : 'metric_desc');
        $fieldTypes = $this->fieldTypes($byCode);

        $result = $this->runAggregate($ctx, $card, $metrics, $dimensions, $filters, $fieldTypes, $sort, $limit, $excludeDrafts);

        $rows = [];
        foreach ($result['categories'] as $i => $category) {
            $row = ['group' => $category];
            foreach ($result['series'] as $s) {
                $row[$s['name']] = $s['values'][$i] ?? 0;
            }
            $rows[] = $row;
        }

        $totals = [];
        foreach ($result['series'] as $s) {
            $totals[$s['name']] = $result['totals'][$s['fieldId']] ?? array_sum($s['values']);
        }

        return [
            'form' => $card->name,
            'scope' => $ctx->accessFor($card)->label(),
            'time' => $this->timeLabel($args['time'] ?? null, $c, $byCode),
            'filters' => $this->filterLabels($filters, $byCode),
            'group_by' => array_map(static fn (array $d): string => (string) ($byCode[$d['fieldId']]['label'] ?? $d['fieldId']).(isset($d['dateGranularity']) ? '（按'.self::granularityLabel($d['dateGranularity']).'）' : ''), $dimensions),
            'rows' => $rows,
            'totals' => $totals,
            'group_count' => count($rows),
            'truncated' => $result['__truncated'] ?? false,
            'drafts_included' => $result['__drafts_included'] ?? 0,
            'note' => implode(' ', array_filter([
                $dimensions === [] ? 'totals 即当前条件下的结果' : null,
                $rows === [] ? ($filters === [] ? '这张表目前没有任何已提交数据（0 条），不是查询条件的问题' : '没有符合条件的数据：换个时间范围或放宽筛选再试，并在回答里说明') : null,
                ! empty($result['__drafts_included']) ? '注意：数据量大，本次统计包含 '.$result['__drafts_included'].' 条草稿，回答时要说明口径' : null,
                ! empty($result['__truncated']) ? '注意：可见数据超过 '.LocalAggregator::MAX_ROWS.' 行，只统计了前 '.LocalAggregator::MAX_ROWS.' 行，请加筛选条件缩小范围' : null,
            ])) ?: null,
            '__summary' => count($rows) === 0 ? '无数据' : (count($rows) === 1 && $dimensions === [] ? json_encode($totals, JSON_UNESCAPED_UNICODE) : count($rows).' 组'),
        ];
    }

    private function comparePeriods(ToolContext $ctx, array $args): array
    {
        $card = $this->requireCard($ctx, $args);
        $c = $card->card ?? [];
        $byCode = array_column($c['fields'] ?? [], null, 'code');

        $metric = is_array($args['metric'] ?? null) ? $args['metric'] : [];
        $metrics = $this->normalizeMetrics([$metric], $byCode);
        $time = is_array($args['time'] ?? null) ? $args['time'] : null;
        if ($time === null || empty($time['start']) || empty($time['end'])) {
            throw new ToolException('compare_periods 需要 time.start / time.end。', 'invalid_args');
        }

        $start = $this->day($time['start']);
        $end = $this->day($time['end']);
        $mode = ($args['mode'] ?? 'previous') === 'last_year' ? 'last_year' : 'previous';

        if ($mode === 'last_year') {
            $prevStart = $start->modify('-1 year');
            $prevEnd = $end->modify('-1 year');
        } else {
            $days = (int) $start->diff($end)->days + 1;
            if ($start->format('d') === '01' && $end->format('Y-m-d') === $start->modify('last day of this month')->format('Y-m-d')) {
                $prevStart = $start->modify('-1 month');
                $prevEnd = $prevStart->modify('last day of this month');
            } else {
                $prevStart = $start->modify('-'.$days.' days');
                $prevEnd = $start->modify('-1 day');
            }
        }

        $dimensions = [];
        if (isset($args['dimension']) && is_string($args['dimension']) && $args['dimension'] !== '') {
            $dimensions = $this->normalizeDimensions([['field' => $args['dimension']]], $byCode);
        }
        $filters = $this->normalizeFilters($args['filters'] ?? null, $byCode);
        $fieldTypes = $this->fieldTypes($byCode);

        $run = function (\DateTimeImmutable $s, \DateTimeImmutable $e) use ($ctx, $card, $metrics, $dimensions, $filters, $fieldTypes, $c, $byCode, $time): array {
            $tf = $this->timeFilter(['field' => $time['field'] ?? null, 'start' => $s->format('Y-m-d'), 'end' => $e->format('Y-m-d')], $c, $byCode);

            return $this->runAggregate($ctx, $card, $metrics, $dimensions, array_merge($filters, $tf), $fieldTypes, 'name_asc', self::MAX_GROUPS, true);
        };

        $current = $run($start, $end);
        $previous = $run($prevStart, $prevEnd);

        $metricName = $metrics[0]['name'];
        $fieldId = $metrics[0]['fieldId'];

        $pack = static function (array $r) use ($fieldId): array {
            $map = [];
            foreach ($r['categories'] as $i => $cat) {
                $map[$cat] = $r['series'][0]['values'][$i] ?? 0;
            }

            return ['total' => $r['totals'][$fieldId] ?? array_sum($r['series'][0]['values'] ?? []), 'groups' => $map];
        };

        $cur = $pack($current);
        $prev = $pack($previous);

        $delta = static function (float|int $a, float|int $b): array {
            $diff = $a - $b;
            $rate = $b == 0 ? null : round($diff / abs($b) * 100, 1);

            return ['current' => $a, 'previous' => $b, 'diff' => is_float($diff) ? round($diff, 4) : $diff, 'change_pct' => $rate];
        };

        $groups = [];
        if ($dimensions !== []) {
            foreach (array_unique(array_merge(array_keys($cur['groups']), array_keys($prev['groups']))) as $g) {
                $groups[$g] = $delta($cur['groups'][$g] ?? 0, $prev['groups'][$g] ?? 0);
            }
        }

        return [
            'form' => $card->name,
            'metric' => $metricName,
            'mode' => $mode === 'last_year' ? '同比（去年同期）' : '环比（上一期）',
            'current_period' => $start->format('Y-m-d').' ~ '.$end->format('Y-m-d'),
            'previous_period' => $prevStart->format('Y-m-d').' ~ '.$prevEnd->format('Y-m-d'),
            'total' => $delta($cur['total'], $prev['total']),
            'by_group' => $groups === [] ? null : $groups,
            'scope' => $ctx->accessFor($card)->label(),
            'note' => 'change_pct 为 null 表示上期为 0，无法计算变化率',
            '__summary' => $metricName.' '.$cur['total'].' vs '.$prev['total'],
        ];
    }

    private function distinctValues(ToolContext $ctx, array $args): array
    {
        $card = $this->requireCard($ctx, $args);
        $c = $card->card ?? [];
        $byCode = array_column($c['fields'] ?? [], null, 'code');

        $fields = array_values(array_filter(array_map('strval', (array) ($args['fields'] ?? [])), static fn (string $f): bool => $f !== ''));
        $fields = array_slice($fields, 0, 5);
        if ($fields === []) {
            throw new ToolException('distinct_values 需要 fields。', 'invalid_args');
        }
        foreach ($fields as $f) {
            if (! isset($byCode[$f])) {
                throw new ToolException('字段 '.$f.' 不在「'.$card->name.'」里，可用字段：'.implode(', ', array_keys($byCode)), 'unknown_field');
            }
        }

        $filters = array_merge(
            $this->normalizeFilters($args['filters'] ?? null, $byCode),
            $this->timeFilter($args['time'] ?? null, $c, $byCode),
        );
        $fieldTypes = $this->fieldTypes($byCode);
        $access = $ctx->accessFor($card);
        $definitionId = $this->definitionId($card);

        if ($access->isEmptyScope()) {
            $values = array_fill_keys($fields, []);
        } elseif ($access->isFullScope()) {
            $payload = ['field_ids' => $fields, 'limit_per_field' => 200, 'filters' => $filters, 'field_types' => $fieldTypes];
            $rows = $ctx->remember('distinct', $definitionId, $payload, fn () => $ctx->forms->distinct($definitionId, $payload));
            $values = array_fill_keys($fields, []);
            foreach ($rows as $row) {
                foreach ($fields as $f) {
                    $v = trim((string) ($row[$f] ?? ''));
                    if ($v !== '' && ! in_array($v, $values[$f], true) && count($values[$f]) < 200) {
                        $values[$f][] = $v;
                    }
                }
            }
        } else {
            $items = $this->scopedItems($ctx, $card, $access, $fields, $filters, $fieldTypes);
            $values = $ctx->aggregator->distinct($items['items'], $fields, 200);
        }

        $out = [];
        foreach ($fields as $f) {
            $out[] = ['field' => $f, 'label' => $byCode[$f]['label'] ?? $f, 'values' => $values[$f], 'count' => count($values[$f])];
        }

        return [
            'form' => $card->name,
            'fields' => $out,
            '__summary' => implode('；', array_map(static fn (array $o): string => $o['label'].' '.$o['count'].' 个值', $out)),
        ];
    }

    private function queryRows(ToolContext $ctx, array $args): array
    {
        $card = $this->requireCard($ctx, $args);
        $c = $card->card ?? [];
        $byCode = array_column($c['fields'] ?? [], null, 'code');

        $fields = array_values(array_filter(array_map('strval', (array) ($args['fields'] ?? [])), static fn (string $f): bool => $f !== '' && isset($byCode[$f])));
        if ($fields === []) {
            $fields = $this->defaultFields($c);
        }
        $fields = array_slice($fields, 0, 12);

        $filters = array_merge(
            $this->normalizeFilters($args['filters'] ?? null, $byCode),
            $this->timeFilter($args['time'] ?? null, $c, $byCode),
        );
        $fieldTypes = $this->fieldTypes($byCode);
        $limit = max(1, min(self::MAX_ROWS, (int) ($args['limit'] ?? 20)));
        $excludeDrafts = (bool) ($args['exclude_drafts'] ?? true);

        $sort = is_array($args['sort'] ?? null) ? $args['sort'] : [];
        $sortField = isset($sort['field'], $byCode[$sort['field']]) ? (string) $sort['field'] : (string) ($c['business_date_field'] ?? '');
        $sortOrder = ($sort['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $access = $ctx->accessFor($card);
        $definitionId = $this->definitionId($card);

        if ($access->isEmptyScope()) {
            return ['form' => $card->name, 'scope' => $access->label(), 'rows' => [], 'total' => 0, 'note' => '你在这张表上没有可见数据', '__summary' => '无权限'];
        }

        // 两条路都走公共 instances/query：它既认 X-Form-* 头又能过滤状态；全量用户头里就是 *
        $payload = [
            'field_ids' => $fields,
            'page' => 1,
            'per_page' => min(200, $excludeDrafts ? $limit * 2 : $limit),
            'sort_field' => $sortField,
            'sort_order' => $sortOrder,
            'filters' => $filters,
            'field_types' => $fieldTypes,
        ];
        if ($excludeDrafts) {
            $payload['status'] = 'submitted';
        }

        $result = $ctx->remember('rows', $definitionId, $payload + ['__scope' => $access->toFormHeaders()], fn () => $ctx->forms->scopedQuery($definitionId, $access, $payload));

        $rows = [];
        foreach (is_array($result['items'] ?? null) ? $result['items'] : [] as $item) {
            $row = [];
            foreach ($fields as $f) {
                $row[$byCode[$f]['label'] ?? $f] = $this->displayValue($item['root_values'][$f] ?? null);
            }
            $row['_状态'] = (string) ($item['status'] ?? '');
            $row['_创建时间'] = (string) ($item['created_at'] ?? '');
            $rows[] = $row;
            if (count($rows) >= $limit) {
                break;
            }
        }

        $total = (int) ($result['pagination']['total'] ?? count($rows));

        return [
            'form' => $card->name,
            'scope' => $access->label(),
            'time' => $this->timeLabel($args['time'] ?? null, $c, $byCode),
            'filters' => $this->filterLabels($filters, $byCode),
            'rows' => $rows,
            'returned' => count($rows),
            'total_matching' => $total,
            'note' => $total > count($rows) ? '只返回了前 '.count($rows).' 行，共 '.$total.' 行匹配；要统计请用 aggregate' : null,
            '__summary' => count($rows).' / '.$total.' 行',
        ];
    }

    // ---------- 取数 ----------

    /**
     * 全量范围走内部聚合；受限范围拉可见行本地算。两条路输出同形。
     *
     * @return array<string, mixed>
     */
    private function runAggregate(ToolContext $ctx, AiFormSemantic $card, array $metrics, array $dimensions, array $filters, array $fieldTypes, string $sort, int $limit, bool $excludeDrafts): array
    {
        $access = $ctx->accessFor($card);
        $definitionId = $this->definitionId($card);

        if ($access->isEmptyScope()) {
            return $this->emptyAggregate($metrics);
        }

        $needed = array_values(array_unique(array_merge(
            array_column($metrics, 'fieldId'),
            array_column($dimensions, 'fieldId'),
        )));

        if ($access->isFullScope()) {
            // 内部聚合接口快但不区分草稿。先数一下当前条件下有没有草稿：没有就直接用它；
            // 有草稿且总量不大就拉可见行本地算（可排除草稿）；量太大则仍用内部聚合并注明含草稿。
            $drafts = $excludeDrafts ? $this->countByStatus($ctx, $card, $access, 'draft', $needed, $filters, $fieldTypes) : 0;

            if ($drafts === 0) {
                return $this->internalAggregate($ctx, $definitionId, $metrics, $dimensions, $filters, $fieldTypes, $sort, $limit);
            }

            $items = $this->scopedItems($ctx, $card, $access, $needed, $filters, $fieldTypes, true);
            if ($items['truncated']) {
                $result = $this->internalAggregate($ctx, $definitionId, $metrics, $dimensions, $filters, $fieldTypes, $sort, $limit);
                $result['__drafts_included'] = $drafts;

                return $result;
            }
        } else {
            $items = $this->scopedItems($ctx, $card, $access, $needed, $filters, $fieldTypes, $excludeDrafts);
        }

        $sortSpec = match ($sort) {
            'metric_asc' => ['field' => $metrics[0]['fieldId'], 'order' => 'asc'],
            'name_asc' => null,
            'name_desc' => ['field' => '', 'order' => 'desc'],
            default => ['field' => $metrics[0]['fieldId'], 'order' => 'desc'],
        };

        $result = $ctx->aggregator->aggregate($items['items'], $dimensions, $metrics, $fieldTypes, $sortSpec, $limit, $excludeDrafts);
        $result['__truncated'] = $items['truncated'];

        return $result;
    }

    private function internalAggregate(ToolContext $ctx, int $definitionId, array $metrics, array $dimensions, array $filters, array $fieldTypes, string $sort, int $limit): array
    {
        $payload = [
            'filters' => $filters,
            'field_types' => $fieldTypes,
            'dimensions' => $dimensions,
            'metrics' => $metrics,
            'sort' => $sort,
            'limit' => $limit,
        ];

        return $ctx->remember('aggregate', $definitionId, $payload, fn () => $ctx->forms->aggregate($definitionId, $payload));
    }

    /** 当前筛选条件下某状态的实例数（只取 pagination.total，一次很轻的请求） */
    private function countByStatus(ToolContext $ctx, AiFormSemantic $card, \App\Insight\Access\FormAccess $access, string $status, array $fields, array $filters, array $fieldTypes): int
    {
        $definitionId = $this->definitionId($card);
        $payload = [
            'field_ids' => array_slice(array_values($fields), 0, 1),
            'page' => 1,
            'per_page' => 1,
            'status' => $status,
            'filters' => $filters,
            'field_types' => $fieldTypes,
        ];

        $result = $ctx->remember('count', $definitionId, $payload + ['__scope' => $access->toFormHeaders()], fn () => $ctx->forms->scopedQuery($definitionId, $access, $payload));

        return (int) ($result['pagination']['total'] ?? 0);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, truncated: bool}
     */
    private function scopedItems(ToolContext $ctx, AiFormSemantic $card, \App\Insight\Access\FormAccess $access, array $fields, array $filters, array $fieldTypes, bool $excludeDrafts = false): array
    {
        $definitionId = $this->definitionId($card);
        $payload = [
            'field_ids' => array_values($fields),
            'filters' => $filters,
            'field_types' => $fieldTypes,
        ];
        if ($excludeDrafts) {
            $payload['status'] = 'submitted';
        }

        return $ctx->remember(
            'scoped',
            $definitionId,
            $payload + ['__scope' => $access->toFormHeaders()],
            fn () => $ctx->forms->scopedAll($definitionId, $access, $payload, LocalAggregator::MAX_ROWS),
        );
    }

    private function emptyAggregate(array $metrics): array
    {
        return [
            'categories' => [],
            'periods' => [],
            'series' => array_map(static fn (array $m): array => ['fieldId' => $m['fieldId'], 'name' => $m['name'], 'aggregation' => $m['aggregation'], 'values' => []], $metrics),
            'totals' => array_fill_keys(array_column($metrics, 'fieldId'), 0),
            'comparison' => ['mode' => 'none'],
        ];
    }

    // ---------- 参数规范化 ----------

    private function requireCard(ToolContext $ctx, array $args): AiFormSemantic
    {
        $key = trim((string) ($args['form_key'] ?? ''));
        if ($key === '') {
            throw new ToolException('缺少 form_key，请先调 list_forms。', 'invalid_args');
        }
        $card = $ctx->card($key);
        if ($card === null) {
            $keys = $ctx->cards->map(static fn (AiFormSemantic $c): string => $c->formKey().'='.$c->name)->all();
            throw new ToolException('没有 form_key 为 '.$key.' 的表单。可用：'.implode(', ', $keys), 'unknown_form');
        }

        return $card;
    }

    private function definitionId(AiFormSemantic $card): int
    {
        $id = (int) $card->definition_id;
        if ($id <= 0) {
            throw new ToolException('「'.$card->name.'」还没有发布的表单定义，暂时查不了。', 'no_definition');
        }

        return $id;
    }

    /** @return list<array{fieldId: string, aggregation: string, name: string}> */
    private function normalizeMetrics(mixed $metrics, array $byCode): array
    {
        if (! is_array($metrics) || $metrics === []) {
            throw new ToolException('metrics 至少要一个，如 [{"field":"qty","aggregation":"sum"}]。', 'invalid_args');
        }

        $out = [];
        foreach (array_slice($metrics, 0, 5) as $m) {
            if (! is_array($m)) {
                continue;
            }
            $field = trim((string) ($m['field'] ?? $m['fieldId'] ?? ''));
            $agg = strtolower(trim((string) ($m['aggregation'] ?? 'sum')));
            if (! in_array($agg, self::AGGREGATIONS, true)) {
                throw new ToolException('aggregation 只能是 '.implode('/', self::AGGREGATIONS).'，收到 '.$agg, 'invalid_args');
            }
            if ($field === '' && $agg === 'count') {
                $field = (string) (array_key_first($byCode) ?? '');
            }
            if (! isset($byCode[$field])) {
                throw new ToolException('字段 '.$field.' 不存在。可用字段：'.$this->fieldHint($byCode), 'unknown_field');
            }
            if (in_array($agg, ['sum', 'avg', 'min', 'max'], true) && ($byCode[$field]['role'] ?? '') !== SemanticCardBuilder::ROLE_METRIC) {
                throw new ToolException('字段 '.$field.'（'.$byCode[$field]['label'].'）不是数字字段，不能 '.$agg.'；想数条数请用 count。数字字段有：'.implode(', ', array_keys(array_filter($byCode, static fn (array $f): bool => $f['role'] === SemanticCardBuilder::ROLE_METRIC))), 'invalid_metric');
            }
            $name = trim((string) ($m['name'] ?? ''));
            if ($name === '') {
                $name = ($byCode[$field]['label'] ?? $field).match ($agg) {
                    'sum' => '合计', 'avg' => '平均', 'count' => '条数', 'distinct_count' => '去重数', 'min' => '最小', 'max' => '最大', default => '',
                };
            }
            $out[] = ['fieldId' => $field, 'aggregation' => $agg, 'name' => $name];
        }

        if ($out === []) {
            throw new ToolException('metrics 格式不对。', 'invalid_args');
        }

        return $out;
    }

    /** @return list<array{fieldId: string, dateGranularity?: string}> */
    private function normalizeDimensions(mixed $dimensions, array $byCode): array
    {
        if (! is_array($dimensions)) {
            return [];
        }
        $out = [];
        foreach (array_slice($dimensions, 0, 2) as $d) {
            $field = is_array($d) ? trim((string) ($d['field'] ?? $d['fieldId'] ?? '')) : trim((string) $d);
            if ($field === '') {
                continue;
            }
            if (! isset($byCode[$field])) {
                throw new ToolException('分组字段 '.$field.' 不存在。可用字段：'.$this->fieldHint($byCode), 'unknown_field');
            }
            if (isset($byCode[$field]['parent'])) {
                throw new ToolException('字段 '.$field.' 在子表里，第一期不能作为分组维度。', 'subform_field');
            }
            $entry = ['fieldId' => $field];
            $isDate = ($byCode[$field]['role'] ?? '') === SemanticCardBuilder::ROLE_DATE;
            $gran = is_array($d) ? (string) ($d['granularity'] ?? $d['dateGranularity'] ?? '') : '';
            if ($isDate) {
                $entry['dateGranularity'] = in_array($gran, self::GRANULARITIES, true) ? $gran : 'year_month_day';
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** @return list<array{fieldId: string, operator: string, value?: mixed}> */
    private function normalizeFilters(mixed $filters, array $byCode): array
    {
        if (! is_array($filters)) {
            return [];
        }
        $out = [];
        foreach (array_slice($filters, 0, 10) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $field = trim((string) ($f['field'] ?? $f['fieldId'] ?? ''));
            $op = strtolower(trim((string) ($f['operator'] ?? 'eq')));
            if (! isset($byCode[$field])) {
                throw new ToolException('筛选字段 '.$field.' 不存在。可用字段：'.$this->fieldHint($byCode), 'unknown_field');
            }
            if (! in_array($op, self::OPERATORS, true)) {
                throw new ToolException('operator '.$op.' 不支持，可用：'.implode('/', self::OPERATORS), 'invalid_args');
            }
            $entry = ['fieldId' => $field, 'operator' => $op];
            if (! in_array($op, ['is_empty', 'is_not_empty'], true)) {
                $value = $f['value'] ?? null;
                if (in_array($op, ['in', 'not_in', 'between'], true)) {
                    $value = is_array($value) ? array_values($value) : [$value];
                } elseif (is_array($value)) {
                    $value = $value[0] ?? '';
                }
                // 选项字段：把模型写的近似值对齐到真实选项（大小写 / 空格 / 子串）
                if (isset($byCode[$field]['options']) && in_array($op, ['eq', 'neq', 'in', 'not_in'], true)) {
                    $value = is_array($value)
                        ? array_map(fn ($v) => $this->alignOption((string) $v, $byCode[$field]['options']), $value)
                        : $this->alignOption((string) $value, $byCode[$field]['options']);
                }
                $entry['value'] = $value;
            }
            $out[] = $entry;
        }

        return $out;
    }

    /** @return list<array{fieldId: string, operator: string, value: array}> */
    private function timeFilter(mixed $time, array $card, array $byCode): array
    {
        if (! is_array($time) || empty($time['start']) || empty($time['end'])) {
            return [];
        }
        $field = trim((string) ($time['field'] ?? ''));
        if ($field === '') {
            $field = (string) ($card['business_date_field'] ?? '');
        }
        if ($field === '') {
            throw new ToolException('「'.$card['name'].'」没有日期字段，不能按时间筛选；请不带 time 查全量并在回答里说明。', 'no_date_field');
        }
        if (! isset($byCode[$field]) || ($byCode[$field]['role'] ?? '') !== SemanticCardBuilder::ROLE_DATE) {
            throw new ToolException('time.field '.$field.' 不是日期字段。日期字段有：'.implode(', ', $card['date_fields'] ?? []), 'invalid_args');
        }

        $start = $this->day((string) $time['start'])->format('Y-m-d');
        $end = $this->day((string) $time['end'])->format('Y-m-d');
        if ($end < $start) {
            [$start, $end] = [$end, $start];
        }

        return [['fieldId' => $field, 'operator' => 'between', 'value' => [$start, $end]]];
    }

    private function timeLabel(mixed $time, array $card, array $byCode): ?string
    {
        if (! is_array($time) || empty($time['start'])) {
            return '全部时间';
        }
        $field = (string) (($time['field'] ?? '') ?: ($card['business_date_field'] ?? ''));
        $label = (string) ($byCode[$field]['label'] ?? $field);

        return $label.' '.$time['start'].' ~ '.($time['end'] ?? $time['start']);
    }

    /** @return list<string> */
    private function filterLabels(array $filters, array $byCode): array
    {
        $out = [];
        foreach ($filters as $f) {
            $label = (string) ($byCode[$f['fieldId']]['label'] ?? $f['fieldId']);
            $value = $f['value'] ?? null;
            $out[] = $label.' '.$f['operator'].' '.(is_array($value) ? implode('~', array_map('strval', $value)) : (string) $value);
        }

        return $out;
    }

    /** @return array<string, string> */
    private function fieldTypes(array $byCode): array
    {
        $types = [];
        foreach ($byCode as $code => $f) {
            if (($f['role'] ?? '') === SemanticCardBuilder::ROLE_DATE) {
                $types[$code] = 'date_time';
            } elseif (($f['role'] ?? '') === SemanticCardBuilder::ROLE_DATE_RANGE) {
                $types[$code] = 'date_range';
            } elseif (($f['role'] ?? '') === SemanticCardBuilder::ROLE_METRIC) {
                $types[$code] = 'number';
            }
        }

        return $types;
    }

    private function hasDateDimension(array $dimensions, array $byCode): bool
    {
        foreach ($dimensions as $d) {
            if (isset($d['dateGranularity'])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function defaultFields(array $card): array
    {
        $fields = [];
        if (! empty($card['business_date_field'])) {
            $fields[] = $card['business_date_field'];
        }
        foreach ($card['fields'] ?? [] as $f) {
            if (isset($f['parent']) || in_array($f['role'], [SemanticCardBuilder::ROLE_SUBFORM, SemanticCardBuilder::ROLE_ATTACHMENT], true)) {
                continue;
            }
            if (! in_array($f['code'], $fields, true)) {
                $fields[] = $f['code'];
            }
            if (count($fields) >= 8) {
                break;
            }
        }

        return $fields;
    }

    private function alignOption(string $value, array $options): string
    {
        $v = trim($value);
        if ($v === '' || in_array($v, $options, true)) {
            return $v;
        }
        $lower = mb_strtolower(str_replace(' ', '', $v));
        foreach ($options as $opt) {
            if (mb_strtolower(str_replace(' ', '', (string) $opt)) === $lower) {
                return (string) $opt;
            }
        }
        $hits = array_values(array_filter($options, static fn ($opt): bool => str_contains((string) $opt, $v) || str_contains($v, (string) $opt)));
        if (count($hits) === 1) {
            return (string) $hits[0];
        }

        return $v;
    }

    private function displayValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = array_map(fn ($v) => $this->displayValue($v), $value);
                $parts = array_filter($parts, static fn ($p) => $p !== null && $p !== '' && ! is_array($p));

                return implode('、', array_map('strval', $parts));
            }
            foreach (['label', 'name', 'title', 'text', 'value'] as $k) {
                if (isset($value[$k]) && is_scalar($value[$k])) {
                    return $value[$k];
                }
            }
        }

        return null;
    }

    private function day(string $s): \DateTimeImmutable
    {
        try {
            return (new \DateTimeImmutable(trim($s), new \DateTimeZone('Asia/Shanghai')))->setTime(0, 0);
        } catch (\Throwable) {
            throw new ToolException('日期 '.$s.' 无法解析，请用 YYYY-MM-DD。', 'invalid_args');
        }
    }

    private function fieldHint(array $byCode): string
    {
        return implode(', ', array_map(static fn (array $f): string => $f['code'].'='.$f['label'], array_slice(array_values($byCode), 0, 40)));
    }

    public static function granularityLabel(string $g): string
    {
        return match ($g) {
            'year' => '年', 'year_quarter' => '季度', 'year_month' => '月', 'year_week' => '周', default => '日',
        };
    }

    /** @return array<string, mixed> 去掉可能很长的东西，给前端看的参数 */
    private function publicArgs(array $args): array
    {
        return array_intersect_key($args, array_flip(['form_key', 'metrics', 'dimensions', 'filters', 'time', 'sort', 'limit', 'fields', 'phrase', 'metric', 'mode', 'dimension', 'exclude_drafts']));
    }

    private function tool(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }
}
