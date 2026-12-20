<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 统计报表的「说法」：一份声明式的报表要求 ↔ 数据工厂版式。公开给看板（W1）和对话修改用。
 *
 * 声明式写法（对话修改 set_report、建系统时推断都用它）：
 * {
 *   "dimensions": [ {"field": "hazard_level"}, {"field": "owner_dept"}, {"field": "found_date", "grain": "month"} ],
 *   "measures":   [ {"func": "count", "as": "隐患数"}, {"func": "sum", "field": "rectify_cost"},
 *                   {"func": "ratio", "field": "status_field", "values": ["已闭环"]},
 *                   {"func": "avg", "between": ["found_date", "rectify_finish_date"]} ],
 *   "filters":    [ {"field": "hazard_level", "op": "=", "value": "重大隐患"}, {"field": "found_date", "op": "within_days", "value": 30} ],
 *   "expiry":     {"field": "review_due_date", "days": 60},
 *   "show":       ["user", "cert_no"],          // 明细型（预警清单）要列出来的项
 *   "view":       {"sort": "desc", "by": "隐患数", "limit": 10}   // 看板图表的排序和前 N 名（数据工厂本身没有排序 / 取前 N 的节点）
 * }
 * field 认字段 code、id 或一字不差的名字。
 *
 * 报表存进蓝图时，完整版式放在 data_flows[].params.definition，产物阶段重新展开、发布同步都照它来，
 * 不会被知识包里的原版式盖回去；看板排序放在 params.view。
 *
 * 平台边界（datafactory-service，只读核实）：节点只有 输入 / 清洗(field) / 筛选(row_filter) / 分组汇总(aggregate) /
 * 关联(join、multi_join) / 合并(union) / 去重(dedupe) / 输出；分组汇总的函数 count、sum、avg、max、min、count_distinct、
 * var_samp、stddev_samp、median；没有排序、取前 N 的节点；公式没有 DATEDIFF / TODAY / WEEKNUM（见 PlatformFormula）。
 * CUBE 表单的明细（子表）字段 AI 侧不接入（平台只在 Excel 源上展开子表），跨表关联统计这一版不做（见交接单）。
 */
final class ReportSpec
{
    public const CODE_PREFIX = 'report__';

    public static function isCustom(string $code): bool
    {
        return preg_match('/^report__[a-z0-9]{4,16}$/', $code) === 1;
    }

    public static function codeFor(string $formKey, string $seed): string
    {
        return self::CODE_PREFIX.substr(sha1($formKey.'|'.$seed), 0, 8);
    }

    /**
     * 目录里查不到版式内容的自定义报表：真正的版式在 params.definition 里，这里只给一个能被认出来的壳。
     *
     * @return array<string, mixed>
     */
    public static function stub(string $code): array
    {
        return [
            'code' => $code,
            'name' => '自定义统计',
            'kind' => 'report',
            'priority' => 300,
            'schedule' => 'daily_1',
            'custom' => true,
            'description' => '对话里按要求搭的统计报表；改它用 set_report（版式在 params.definition 里）。',
            'source' => ['form_key' => '', 'form_name' => '', 'slots' => []],
            'steps' => [],
            'output' => ['name' => '输出'],
        ];
    }

    /**
     * 声明式要求 → 版式。
     *
     * @param  array<string, mixed>  $spec
     * @param  array<int, array<string, mixed>>  $fields  数据源表单的扁平字段
     * @return array{definition: array<string, mixed>, done: list<string>, refused: list<string>}
     */
    public static function compile(string $code, string $name, string $formKey, string $formName, array $spec, array $fields): array
    {
        $draft = ReportDraft::blank($code, $name, $formKey, $formName, $fields);
        self::apply($draft, $spec, $fields);

        return ['definition' => $draft->definition(), 'done' => $draft->done(), 'refused' => $draft->refused()];
    }

    /**
     * 把一份声明式要求叠到草稿上（新建、改已有都用）。
     *
     * @param  array<string, mixed>  $spec
     * @param  array<int, array<string, mixed>>  $fields
     */
    /**
     * 复测 F11：「XX剩余天数」是手填数字（没有公式）时，同一张单据上对应的到期日期（「健康证到期日期」）；没有 / 不是这种情况返回 null。
     *
     * @param  array<string, mixed>  $field
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>|null
     */
    public static function dueForManualDays(array $field, array $fields): ?array
    {
        $label = (string) ($field['label'] ?? '');
        if (($field['type'] ?? '') !== 'number' || preg_match('/^(.*?)(?:剩余天数|剩余有效天数|距到期天数|距离到期天数)/u', $label, $m) !== 1) {
            return null;
        }
        $ss = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        if (trim((string) ($ss['defaultFormulaText'] ?? '')) !== '' || trim((string) ($ss['formulaText'] ?? '')) !== '' || trim((string) ($field['formula'] ?? '')) !== '') {
            return null;
        }
        $stem = trim($m[1]);
        $hits = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['date_time', 'date'], true)
            && preg_match('/到期|有效期|截止/u', (string) ($f['label'] ?? '')) === 1
            && ($stem === '' || str_contains((string) ($f['label'] ?? ''), mb_substr($stem, 0, 2)))));

        return count($hits) === 1 ? $hits[0] : null;
    }

    public static function apply(ReportDraft $draft, array $spec, array $fields): void
    {
        $find = static fn (mixed $ref): ?array => self::field($fields, $ref);

        if (is_array($spec['expiry'] ?? null)) {
            $due = $find($spec['expiry']['field'] ?? null);

            if ($due !== null) {
                $draft->setKind((bool) ($spec['dimensions'] ?? []) ? 'report' : 'alert');
                $draft->expiry($due, (int) ($spec['expiry']['days'] ?? 30));
            }
        }

        foreach (is_array($spec['show'] ?? null) ? $spec['show'] : [] as $ref) {
            $field = $find($ref);

            if ($field !== null) {
                $draft->show($field);
            }
        }

        foreach (is_array($spec['filters'] ?? null) ? $spec['filters'] : [] as $filter) {
            $field = is_array($filter) ? $find($filter['field'] ?? null) : null;

            // 复测 F11（会话 78 #104）：筛「健康证剩余天数 <= 30」，可这一项是手填的数字（没有公式，平时是空的或填完就不变）——
            // 按同一张单据上的到期日期现算剩余天数（和原预警同一个算法），不按手填项筛
            if ($field !== null && ! is_array($spec['expiry'] ?? null) && in_array((string) ($filter['op'] ?? ''), ['<=', '<', 'lte', 'lt'], true)
                && ($due = self::dueForManualDays($field, $fields)) !== null && is_numeric($filter['value'] ?? null)) {
                $draft->expiry($due, (int) $filter['value'] + (in_array((string) $filter['op'], ['<', 'lt'], true) ? -1 : 0));

                continue;
            }

            if ($field !== null) {
                $draft->addFilter($field, (string) ($filter['op'] ?? '='), $filter['value'] ?? ($filter['values'] ?? null));
            }
        }

        foreach (is_array($spec['dimensions'] ?? null) ? $spec['dimensions'] : [] as $dim) {
            $field = $find(is_array($dim) ? ($dim['field'] ?? null) : $dim);

            if ($field !== null) {
                $draft->addDimension($field, is_array($dim) ? ($dim['grain'] ?? null) : null);
            }
        }

        foreach (is_array($spec['measures'] ?? null) ? $spec['measures'] : [] as $m) {
            if (! is_array($m)) {
                continue;
            }

            $between = null;

            if (is_array($m['between'] ?? null) && count($m['between']) === 2) {
                $between = [$find($m['between'][0]), $find($m['between'][1])];
                $between = in_array(null, $between, true) ? null : $between;
            }

            $draft->addMeasure([
                'func' => (string) ($m['func'] ?? 'count'),
                'field' => $find($m['field'] ?? null),
                'values' => array_values(array_map('strval', (array) ($m['values'] ?? ($m['value'] ?? [])))),
                'between' => $between,
                'as' => (string) ($m['as'] ?? ''),
            ]);
        }

        // 分了组却一个数都没算：默认数条数
        if ($draft->isGrouped() && $draft->measures() === []) {
            $draft->addMeasure(['func' => 'count']);
        }
    }

    /**
     * 按 code / id / 一字不差的名字认字段（只认主表字段）。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>|null
     */
    public static function field(array $fields, mixed $ref): ?array
    {
        if (is_array($ref)) {
            $ref = $ref['code'] ?? $ref['field'] ?? $ref['id'] ?? null;
        }

        $ref = \App\Support\Text::trim((string) $ref, " 「」\"'");

        if ($ref === '') {
            return null;
        }

        foreach (['code', 'id', 'label'] as $key) {
            foreach ($fields as $field) {
                if (is_array($field) && ($field['parentId'] ?? null) === null && (string) ($field[$key] ?? '') === $ref) {
                    return $field;
                }
            }
        }

        return null;
    }

    // ---------- 给看板 / 回复 / 提示词读的 ----------

    /**
     * 一条报表（蓝图 data_flows 里的一项）算的是什么：按哪几项分组、算哪几个数、筛了什么。
     * 从展开好的节点图里读，知识包版式、自定义报表、通用推断的都一样。
     *
     * @param  array<string, mixed>  $flow
     * @return array{kind: string, dimensions: list<string>, measures: list<string>, filters: list<string>, columns: list<string>, view: array<string, mixed>}
     */
    public static function describe(array $flow): array
    {
        $nodes = is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [];
        $dims = [];
        $measures = [];
        $filters = [];
        $grouped = false;

        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];

            if ($type === 'aggregate') {
                $grouped = true;

                foreach ($config['groupFields'] ?? [] as $g) {
                    $dims[] = (string) ($g['fieldName'] ?? '');
                }

                foreach ($config['metrics'] ?? [] as $m) {
                    $measures[] = (string) ($m['aliasName'] ?? '');
                }
            } elseif ($type === 'field' && $grouped) {
                foreach ($config['formula_fields'] ?? [] as $f) {
                    $measures[] = (string) ($f['name'] ?? '');
                }
            } elseif ($type === 'row_filter') {
                foreach ($config['row_filter_conditions'] ?? [] as $c) {
                    $filters[] = trim((string) ($c['fieldName'] ?? '').' '.(string) ($c['operator'] ?? '').' '.(string) ($c['value'] ?? ''));
                }
            }
        }

        return [
            'kind' => (string) ($flow['kind'] ?? ($grouped ? 'report' : 'alert')),
            'dimensions' => array_values(array_filter($dims)),
            'measures' => array_values(array_filter($measures)),
            'filters' => array_values(array_filter($filters)),
            'columns' => DataFlowBuilder::outputColumns(is_array($flow['data'] ?? null) ? $flow['data'] : []),
            'view' => self::viewOf($flow),
        ];
    }

    /** 一句话：按「隐患等级」×「整改责任部门」分组，算：隐患数、整改投入金额合计 */
    public static function summary(array $flow): string
    {
        $d = self::describe($flow);

        if ($d['dimensions'] === [] && $d['measures'] === []) {
            $cols = array_slice($d['columns'], 0, 6);

            return $cols === [] ? '' : '列出：'.implode('、', $cols).($d['filters'] !== [] ? '；条件：'.implode('，', $d['filters']) : '');
        }

        $out = $d['dimensions'] !== [] ? '按「'.implode('」×「', $d['dimensions']).'」分组' : '汇总';
        $out .= $d['measures'] !== [] ? '，算：'.implode('、', array_slice($d['measures'], 0, 6)) : '';
        $out .= $d['filters'] !== [] ? '；只算：'.implode('，', array_slice($d['filters'], 0, 3)) : '';
        $view = $d['view'];

        if (($view['limit'] ?? 0) > 0) {
            $out .= '；看板上按「'.($view['by'] ?? '').'」'.(($view['sort'] ?? 'desc') === 'asc' ? '从低到高' : '从高到低').'只显示前 '.(int) $view['limit'].' 名';
        }

        return $out;
    }

    /**
     * 看板图表的排序和前 N 名（W1 读它配图表的 sort / limit）。
     *
     * @return array{sort?: string, by?: string, limit?: int}
     */
    public static function viewOf(array $flow): array
    {
        $view = $flow['params']['view'] ?? null;

        if (! is_array($view)) {
            return [];
        }

        $out = [];

        if (in_array($view['sort'] ?? null, ['asc', 'desc'], true)) {
            $out['sort'] = (string) $view['sort'];
        }

        if (is_string($view['by'] ?? null) && $view['by'] !== '') {
            $out['by'] = (string) $view['by'];
        }

        if ((int) ($view['limit'] ?? 0) > 0) {
            $out['limit'] = min(50, (int) $view['limit']);
        }

        return $out;
    }

    /**
     * 报表涉及的业务名字（分组项、度量、报表名）：改动对账（ExecutionReport / ChangeDiff）拿它判断「方案里说的这条报表要求落没落地」。
     *
     * @return list<string>
     */
    public static function labels(array $flow): array
    {
        $d = self::describe($flow);
        $names = [(string) ($flow['name'] ?? ''), (string) ($flow['form_name'] ?? ''), ...$d['dimensions'], ...$d['measures']];

        foreach (is_array($flow['slots'] ?? null) ? $flow['slots'] : [] as $slot) {
            $names[] = (string) ($slot['label'] ?? '');
        }

        return array_values(array_unique(array_filter(array_map('trim', $names), static fn (string $n): bool => mb_strlen($n) >= 2)));
    }
}
