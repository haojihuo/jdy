<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

use App\Domain\Generation\Blueprint\Blueprint;
use InvalidArgumentException;

/**
 * 一个看板组件的「说法」→ 蓝图里存的组件。
 *
 * AI 建系统时的看板设计（DashboardDesigner）和对话里的看板操作（Modify/Ops/DashboardOps）都把模型写的组件交给这里：
 * 字段只认这张表单主表上真实存在的（按 code、名字、编号三种写法认，不猜），图表类型、聚合、时间粒度、时间范围、
 * 配色只认平台有的取值（见 DashboardThemes）。认不出来就抛 InvalidArgumentException，信息写成能回灌给模型的话。
 *
 * 蓝图里存的组件形状（PageSchemaBuilder 照它翻成平台 DashboardSchema，老蓝图只有前几个键，照样能翻）：
 *   id, kind, variant?, title, column_key,
 *   dimension?{code,label,granularity?}, metric?{code,label,aggregation,alias}, target?{code,label,aggregation},
 *   fields?[{code,label}], filters?[{code,label,operator,value}], time_range?{code,label,preset,days?},
 *   limit?, color_scheme?, content?, targets?[], filter_kind?, size?{w,h}, position{x,y,w,h}
 */
final class WidgetSpec
{
    /** 主表上没有取值、不能当维度或指标的控件 */
    private const NO_VALUE = ['divider', 'description', 'subform', 'grid', 'tabs', 'query', 'attachment', 'image_upload', 'rich_text'];

    private const NUMBER_TYPES = ['number'];

    private const DATE_TYPES = ['date_time', 'date_range'];

    /** 明细表最多几列 */
    public const MAX_TABLE_FIELDS = 8;

    /** 文字组件正文上限 */
    public const MAX_TEXT = 200;

    /**
     * @param  array<string, mixed>  $raw  模型 / 操作给的组件
     * @param  string  $id  这个组件在看板上的编号
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(Blueprint $blueprint, array $raw, string $id): array
    {
        [$kind, $variant] = self::kindOf($raw);

        if ($kind === 'text') {
            $content = trim((string) ($raw['content'] ?? $raw['text'] ?? $raw['title'] ?? ''));

            if ($content === '') {
                throw new InvalidArgumentException('文字组件要写 content（分区标题或说明，'.self::MAX_TEXT.' 字以内）。');
            }

            return self::finish([
                'id' => $id,
                'kind' => 'text',
                'title' => mb_substr(trim((string) ($raw['title'] ?? '')), 0, 30),
                'content' => mb_substr($content, 0, self::MAX_TEXT),
            ], $raw, $kind);
        }

        $formKey = self::formKeyOf($blueprint, $raw);
        $fields = self::fieldsOf($blueprint, $formKey);
        $formName = (string) ($blueprint->findColumn($formKey)['name'] ?? $formKey);

        if ($fields === []) {
            throw new InvalidArgumentException('「'.$formName.'」还没有填写项，没法取数。');
        }

        $widget = ['id' => $id, 'kind' => $kind, 'column_key' => $formKey];

        if ($variant !== null) {
            $widget['variant'] = $variant;
        }

        switch ($kind) {
            case 'metric':
                $widget['metric'] = self::metric($fields, $raw, $formName);
                break;

            case 'bar':
            case 'line':
            case 'pie':
            case 'ranking':
                $widget['dimension'] = self::dimension($fields, $raw, $formName, $kind);
                $widget['metric'] = self::metric($fields, $raw, $formName);
                break;

            case 'table':
                $widget['fields'] = self::tableFields($fields, $raw, $formName);
                break;

            case 'progress':
                $widget['metric'] = self::metric($fields, $raw, $formName, true);
                $widget['target'] = self::target($fields, $raw, $formName);
                break;

            case 'filter':
                $field = self::field($fields, $raw['field'] ?? $raw['dimension'] ?? null, $formName, '筛选');
                $widget['dimension'] = ['code' => $field['code'], 'label' => $field['label']];
                $widget['filter_kind'] = self::filterKind($field['type']);
                $widget['targets'] = array_values(array_filter(array_map('strval', is_array($raw['targets'] ?? null) ? $raw['targets'] : [])));
                break;
        }

        // 复测 F11：模型常写平台没有的筛选写法（「=」「>=」「within_days」），以前要付费修复轮纠正；常见写法就地规范化
        $raw = self::preFilters($raw, $fields);
        $filters = self::filters($fields, $raw, $formName);

        if ($filters !== []) {
            $widget['filters'] = $filters;
        }

        $range = self::timeRange($fields, $raw, $formName);

        if ($range !== null) {
            $widget['time_range'] = $range;
        }

        $limit = (int) ($raw['limit'] ?? $raw['topN'] ?? $raw['top'] ?? 0);

        if ($limit > 0 && in_array($kind, ['bar', 'pie', 'ranking', 'line'], true)) {
            $widget['limit'] = min(50, $limit);
        }

        $widget['title'] = self::title($raw, $widget, $formName);

        return self::finish($widget, $raw, $kind);
    }

    /**
     * 认出组件种类和变体：kind 写成 variant（"donut"）、写成中文（"环形图"）都认。
     *
     * @return array{0: string, 1: string|null}
     */
    public static function kindOf(array $raw): array
    {
        $kind = strtolower(trim((string) ($raw['kind'] ?? $raw['type'] ?? '')));
        $variant = trim((string) ($raw['variant'] ?? ''));
        $variant = $variant === '' ? null : strtolower($variant);

        // kind 写成了变体（"donut"）：换回所属种类。「pie」既是种类又是变体，按种类认，别把写明的 variant 冲掉
        if (! isset(DashboardThemes::KINDS[$kind]) && isset(DashboardThemes::VARIANTS[$kind])) {
            [$kind, $variant] = [DashboardThemes::VARIANTS[$kind][0], $kind];
        }

        if (! isset(DashboardThemes::KINDS[$kind])) {
            foreach (DashboardThemes::KIND_WORDS as $pattern => [$k, $v]) {
                if (preg_match($pattern, $kind) === 1) {
                    [$kind, $variant] = [$k, $variant ?? $v];
                    break;
                }
            }
        }

        if (! isset(DashboardThemes::KINDS[$kind])) {
            throw new InvalidArgumentException('组件种类「'.($raw['kind'] ?? '').'」平台没有，只能用：'.implode('、', array_keys(DashboardThemes::KINDS)).'。');
        }

        if ($variant !== null && (! isset(DashboardThemes::VARIANTS[$variant]) || DashboardThemes::VARIANTS[$variant][0] !== $kind)) {
            $variant = null;
        }

        return [$kind, $variant];
    }

    /**
     * 这张表单主表上能取数的字段。
     *
     * @return list<array{code: string, label: string, type: string, id: string, required: bool, options: int}>
     */
    public static function fieldsOf(Blueprint $blueprint, string $formKey): array
    {
        if ($formKey === '' || ! $blueprint->isFormColumn($formKey)) {
            return [];
        }

        $out = [];

        foreach ($blueprint->fields($formKey) as $field) {
            $code = (string) ($field['code'] ?? '');
            $type = (string) ($field['type'] ?? '');

            if ($code === '' || ($field['parentId'] ?? null) !== null || in_array($type, self::NO_VALUE, true)) {
                continue;
            }

            $options = $field['specialSettings']['options'] ?? $field['options'] ?? [];

            $out[] = [
                'code' => $code,
                'label' => (string) ($field['label'] ?? $code),
                'type' => $type,
                'id' => (string) ($field['id'] ?? ''),
                'required' => (bool) ($field['required'] ?? false),
                'options' => is_array($options) ? count($options) : 0,
            ];
        }

        return $out;
    }

    /** 提示词 / 驳回信息里列字段：code「名字」类型 */
    public static function fieldList(array $fields, int $limit = 30): string
    {
        return implode('、', array_map(
            static fn (array $f): string => $f['code'].'「'.$f['label'].'」'.self::typeWord($f['type']),
            array_slice($fields, 0, $limit),
        ));
    }

    public static function typeWord(string $type): string
    {
        return match (true) {
            in_array($type, self::NUMBER_TYPES, true) => '(数字)',
            in_array($type, self::DATE_TYPES, true) => '(日期)',
            in_array($type, ['department_picker', 'department_multi'], true) => '(部门)',
            in_array($type, ['member_picker', 'member_multi'], true) => '(人员)',
            in_array($type, ['select', 'radio', 'checkbox', 'multi_select'], true) => '(选项)',
            default => '',
        };
    }

    public static function isNumber(string $type): bool
    {
        return in_array($type, self::NUMBER_TYPES, true);
    }

    public static function isDate(string $type): bool
    {
        return in_array($type, self::DATE_TYPES, true);
    }

    /** 计数用的锚点：必填的排最前，都不必填就第一个（和 PageBuilder 同一口径） */
    public static function anchor(array $fields): ?array
    {
        foreach ($fields as $field) {
            if ($field['required']) {
                return $field;
            }
        }

        return $fields[0] ?? null;
    }

    /**
     * 这个组件取数用到的表单、字段是不是都还在（重新展开、删字段之后判断要不要留）。
     *
     * @param  array<string, mixed>  $widget
     */
    public static function stillValid(Blueprint $blueprint, array $widget): bool
    {
        if (($widget['kind'] ?? '') === 'text') {
            return trim((string) ($widget['content'] ?? '')) !== '';
        }

        $codes = array_column(self::fieldsOf($blueprint, (string) ($widget['column_key'] ?? '')), 'code');

        if ($codes === []) {
            return false;
        }

        foreach (self::codesOf($widget) as $code) {
            if (! in_array($code, $codes, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 组件用到的字段 code。
     *
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    public static function codesOf(array $widget): array
    {
        $codes = [];

        foreach (['dimension', 'metric', 'target', 'time_range'] as $key) {
            if (is_array($widget[$key] ?? null) && (string) ($widget[$key]['code'] ?? '') !== '') {
                $codes[] = (string) $widget[$key]['code'];
            }
        }

        foreach (['fields', 'filters'] as $key) {
            foreach (is_array($widget[$key] ?? null) ? $widget[$key] : [] as $item) {
                if (is_array($item) && (string) ($item['code'] ?? '') !== '') {
                    $codes[] = (string) $item['code'];
                }
            }
        }

        return array_values(array_unique($codes));
    }

    // ---------- 内部 ----------

    private static function formKeyOf(Blueprint $blueprint, array $raw): string
    {
        $ref = \App\Support\Text::trim((string) ($raw['form'] ?? $raw['formKey'] ?? $raw['column_key'] ?? $raw['source'] ?? ''), " 「」\"'");

        if ($ref === '') {
            throw new InvalidArgumentException('组件要写 form：取数的那张单据的 key（栏目树里 frm_ 开头的）。');
        }

        if ($blueprint->isFormColumn($ref)) {
            return $ref;
        }

        foreach ($blueprint->formColumns() as $column) {
            if ((string) ($column['name'] ?? '') === $ref) {
                return (string) $column['key'];
            }
        }

        throw new InvalidArgumentException('「'.$ref.'」不是这套系统里的单据，form 只能填栏目树里单据的 key。');
    }

    /**
     * @param  mixed  $ref  code / 名字 / 字段编号，或 {field|code|label}
     * @return array{code: string, label: string, type: string, id: string, required: bool, options: int}
     */
    private static function field(array $fields, mixed $ref, string $formName, string $role): array
    {
        if (is_array($ref)) {
            $ref = $ref['field'] ?? $ref['code'] ?? $ref['fieldId'] ?? $ref['label'] ?? null;
        }

        $ref = \App\Support\Text::trim((string) $ref, " 「」\"'");

        if ($ref === '') {
            throw new InvalidArgumentException($role.'要指定「'.$formName.'」上的一个填写项。可用的：'.self::fieldList($fields).'。');
        }

        foreach (['code', 'label', 'id'] as $key) {
            $hits = array_values(array_filter($fields, static fn (array $f): bool => $f[$key] === $ref));

            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        throw new InvalidArgumentException('「'.$formName.'」上没有「'.$ref.'」这一项（'.$role.'）。可用的：'.self::fieldList($fields).'。');
    }

    private static function aggregation(array $raw, ?array $metricRaw): string
    {
        $agg = strtolower(trim((string) ($metricRaw['aggregation'] ?? $metricRaw['agg'] ?? $raw['aggregation'] ?? $raw['agg'] ?? '')));

        return $agg === '' ? '' : $agg;
    }

    /** @return array{code: string, label: string, aggregation: string, alias: string} */
    private static function metric(array $fields, array $raw, string $formName, bool $needsNumber = false): array
    {
        $metricRaw = $raw['metric'] ?? $raw['measure'] ?? null;
        $metricArr = is_array($metricRaw) ? $metricRaw : null;
        $agg = self::aggregation($raw, $metricArr);
        $ref = is_array($metricRaw) ? ($metricRaw['field'] ?? $metricRaw['code'] ?? $metricRaw['label'] ?? null) : $metricRaw;

        if ($agg !== '' && ! isset(DashboardThemes::AGGREGATIONS[$agg])) {
            throw new InvalidArgumentException('聚合方式「'.$agg.'」平台没有，只能用：'.implode('、', array_keys(DashboardThemes::AGGREGATIONS)).'。');
        }

        // 只数条数时可以不指定字段：数必填的那一项
        if (($ref === null || trim((string) $ref) === '') && ($agg === '' || $agg === 'count') && ! $needsNumber) {
            $anchor = self::anchor($fields);

            return ['code' => $anchor['code'], 'label' => $anchor['label'], 'aggregation' => 'count', 'alias' => '条数'];
        }

        $field = self::field($fields, $ref, $formName, '指标');
        $agg = $agg !== '' ? $agg : (self::isNumber($field['type']) ? 'sum' : 'count');

        if (in_array($agg, ['sum', 'avg', 'max', 'min'], true) && ! self::isNumber($field['type'])) {
            throw new InvalidArgumentException('「'.$field['label'].'」不是数字，不能算'.DashboardThemes::AGGREGATIONS[$agg].'；要么改成 count 数条数，要么换一个数字项：'
                .self::fieldList(array_values(array_filter($fields, static fn (array $f): bool => self::isNumber($f['type'])))).'。');
        }

        if ($needsNumber && ! self::isNumber($field['type'])) {
            throw new InvalidArgumentException('进度图的当前值要是数字项，「'.$field['label'].'」不是。');
        }

        $alias = trim((string) ($metricArr['alias'] ?? ''));

        return [
            'code' => $field['code'],
            'label' => $field['label'],
            'aggregation' => $agg,
            'alias' => $alias !== '' ? mb_substr($alias, 0, 16) : ($agg === 'count' ? '条数' : $field['label']),
        ];
    }

    /** @return array{code: string, label: string, aggregation: string} */
    private static function target(array $fields, array $raw, string $formName): array
    {
        $targetRaw = $raw['target'] ?? null;
        $field = self::field($fields, $targetRaw, $formName, '进度图的目标值');

        if (! self::isNumber($field['type'])) {
            throw new InvalidArgumentException('进度图的目标值要是数字项，「'.$field['label'].'」不是。');
        }

        return ['code' => $field['code'], 'label' => $field['label'], 'aggregation' => 'sum'];
    }

    /** @return array{code: string, label: string, granularity?: string} */
    private static function dimension(array $fields, array $raw, string $formName, string $kind): array
    {
        $dimRaw = $raw['dimension'] ?? $raw['group_by'] ?? $raw['groupBy'] ?? null;
        $field = self::field($fields, $dimRaw, $formName, '分组维度');

        if (self::isNumber($field['type'])) {
            throw new InvalidArgumentException('「'.$field['label'].'」是数字，不适合当分组维度；数字项放在 metric 里算合计 / 平均。');
        }

        $out = ['code' => $field['code'], 'label' => $field['label']];
        $granularity = trim((string) (is_array($dimRaw) ? ($dimRaw['granularity'] ?? '') : '') ?: (string) ($raw['granularity'] ?? ''));

        if (self::isDate($field['type'])) {
            if ($kind === 'pie') {
                throw new InvalidArgumentException('饼图看的是占比，不能按日期「'.$field['label'].'」分组；按日期看变化用 line。');
            }

            $out['granularity'] = isset(DashboardThemes::GRANULARITIES[$granularity]) ? $granularity : 'year_month';
        }

        return $out;
    }

    /** @return list<array{code: string, label: string}> */
    private static function tableFields(array $fields, array $raw, string $formName): array
    {
        $refs = is_array($raw['fields'] ?? null) ? $raw['fields'] : [];
        $out = [];

        foreach ($refs as $ref) {
            $field = self::field($fields, $ref, $formName, '明细表的列');
            $out[$field['code']] = ['code' => $field['code'], 'label' => $field['label']];
        }

        if ($out === []) {
            foreach (array_slice($fields, 0, 6) as $field) {
                $out[$field['code']] = ['code' => $field['code'], 'label' => $field['label']];
            }
        }

        return array_slice(array_values($out), 0, self::MAX_TABLE_FIELDS);
    }

    /** 常见的符号 / SQL 写法 → 平台的筛选算子 */
    public const OPERATOR_ALIASES = [
        '=' => 'eq', '==' => 'eq', 'equals' => 'eq', 'is' => 'eq', 'equal' => 'eq',
        '!=' => 'neq', '<>' => 'neq', 'ne' => 'neq', 'not_eq' => 'neq', 'not_equal' => 'neq',
        '>' => 'gt', '>=' => 'gte', '<' => 'lt', '<=' => 'lte', 'ge' => 'gte', 'le' => 'lte',
        'in_list' => 'in', 'not in' => 'not_in', 'notin' => 'not_in', 'nin' => 'not_in',
        'like' => 'contains', 'not like' => 'not_contains', 'not_like' => 'not_contains',
        'empty' => 'is_empty', 'is null' => 'is_empty', 'null' => 'is_empty', 'isnull' => 'is_empty',
        'not_empty' => 'is_not_empty', 'is not null' => 'is_not_empty', 'notnull' => 'is_not_empty', 'not_null' => 'is_not_empty',
    ];

    /**
     * 复测 F11：筛选算子就地规范化。
     *  - 「=」「>=」「like」「not in」这类 → eq / gte / contains / not_in；
     *  - 「within_days N」（近 N 天）：发生类日期（登记 / 发生 / 提交…）改成 time_range = recent_days N；
     *    到期类日期（到期 / 有效期 / 截止 / 下次…）改成同一张单据上「…剩余天数」这一项 lte N（有这一项时）；都不行的照旧打回。
     *
     * @param  array<string, mixed>  $raw
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function preFilters(array $raw, array $fields): array
    {
        if (! is_array($raw['filters'] ?? null)) {
            return $raw;
        }
        $out = [];
        foreach ($raw['filters'] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $op = strtolower(trim((string) ($item['operator'] ?? $item['op'] ?? 'eq')));
            $op = self::OPERATOR_ALIASES[$op] ?? $op;
            $item['operator'] = $op;
            unset($item['op']);
            if (in_array($op, ['eq', 'neq'], true) && is_array($item['value'] ?? null)) {
                $item['operator'] = $op === 'eq' ? 'in' : 'not_in';
            }
            if (in_array($op, ['within_days', 'within', 'recent_days', 'last_days', 'in_days', 'days_within'], true)) {
                $days = (int) (is_array($item['value'] ?? null) ? ($item['value'][0] ?? 0) : ($item['value'] ?? $item['days'] ?? 0));
                $ref = (string) ($item['field'] ?? $item['code'] ?? '');
                $date = null;
                foreach ($fields as $f) {
                    if ($ref !== '' && ((string) $f['code'] === $ref || (string) $f['label'] === $ref || (string) ($f['id'] ?? '') === $ref)) {
                        $date = $f;
                    }
                }
                // 复测 F12（HK12 轻微）：类型写成 date / datetime 的日期项也认（以前只认平台的 date_time，「有效期至」原样打回）
                if ($date !== null && $days > 0 && (self::isDate((string) $date['type']) || in_array((string) $date['type'], ['date', 'datetime', 'date_picker'], true))) {
                    if (preg_match('/到期|有效期|截止|期限|下次|计划|预计|应/u', (string) $date['label']) !== 1) {
                        if (! isset($raw['time_range']) && ! isset($raw['timeRange'])) {
                            $raw['time_range'] = ['field' => $date['code'], 'preset' => 'recent_days', 'days' => $days];
                        }

                        continue;
                    }
                    $stem = mb_substr((string) preg_replace('/(到期|有效期|截止|期限)?(日期|日|时间|至|止)$/u', '', (string) $date['label']), 0, 2);
                    $left = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) $f['type'], ['number', 'formula'], true) && preg_match('/剩余|天数/u', (string) $f['label']) === 1));
                    foreach ($left as $f) {
                        if ($stem === '' || str_contains((string) $f['label'], $stem)) {
                            $out[] = ['field' => $f['code'], 'operator' => 'lte', 'value' => (string) $days];

                            continue 2;
                        }
                    }
                    // 名字前缀对不上，但这张单据上只有一个「…剩余天数」：就是它
                    if (count($left) === 1 && preg_match('/剩余/u', (string) $left[0]['label']) === 1) {
                        $out[] = ['field' => $left[0]['code'], 'operator' => 'lte', 'value' => (string) $days];

                        continue;
                    }
                }
            }
            $out[] = $item;
        }
        $raw['filters'] = $out;

        return $raw;
    }

    /** @return list<array{code: string, label: string, operator: string, value: mixed}> */
    private static function filters(array $fields, array $raw, string $formName): array
    {
        $out = [];

        foreach (is_array($raw['filters'] ?? null) ? $raw['filters'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $field = self::field($fields, $item['field'] ?? $item['code'] ?? null, $formName, '筛选条件');
            $operator = strtolower(trim((string) ($item['operator'] ?? $item['op'] ?? 'eq')));

            if (isset(DashboardThemes::TIME_RANGES[$operator])) {
                continue; // 时间范围走 time_range
            }

            if (! in_array($operator, DashboardThemes::FILTER_OPERATORS, true)) {
                throw new InvalidArgumentException('筛选算子「'.$operator.'」平台没有，只能用：'.implode('、', DashboardThemes::FILTER_OPERATORS).'（近 N 天写 time_range: {field, preset: "recent_days", days: N}；快到期的用「…剩余天数」这一项 lte N）。');
            }

            $value = $item['value'] ?? null;

            if (! in_array($operator, ['is_empty', 'is_not_empty'], true) && ($value === null || $value === '' || $value === [])) {
                throw new InvalidArgumentException('筛选「'.$field['label'].'」要给 value。');
            }

            if (is_array($value)) {
                $value = array_values(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $value));
            } elseif (is_scalar($value)) {
                $value = trim((string) $value);
            }

            $out[] = ['code' => $field['code'], 'label' => $field['label'], 'operator' => $operator, 'value' => $value];
        }

        return array_slice($out, 0, 5);
    }

    /** @return array{code: string, label: string, preset: string, days?: int}|null */
    private static function timeRange(array $fields, array $raw, string $formName): ?array
    {
        $range = $raw['time_range'] ?? $raw['timeRange'] ?? null;
        $fieldRef = null;
        $days = 0;

        if (is_array($range)) {
            $fieldRef = $range['field'] ?? $range['code'] ?? null;
            $days = (int) ($range['days'] ?? 0);
            $range = $range['preset'] ?? $range['range'] ?? null;
        }

        $range = strtolower(trim((string) $range));

        if ($range === '' || in_array($range, ['all', 'none', '全部'], true)) {
            return null;
        }

        if (preg_match('/^recent_?(\d+)$/', $range, $m) === 1) {
            [$range, $days] = ['recent_days', (int) $m[1]];
        }

        if (! isset(DashboardThemes::TIME_RANGES[$range])) {
            throw new InvalidArgumentException('时间范围「'.$range.'」平台没有，只能用：'.implode('、', array_keys(DashboardThemes::TIME_RANGES)).'（或 all 不限）。');
        }

        $dates = array_values(array_filter($fields, static fn (array $f): bool => self::isDate($f['type'])));

        if ($fieldRef !== null && trim((string) $fieldRef) !== '') {
            $field = self::field($fields, $fieldRef, $formName, '时间范围的日期项');

            if (! self::isDate($field['type'])) {
                throw new InvalidArgumentException('时间范围要按日期项算，「'.$field['label'].'」不是日期。');
            }
        } elseif (is_array($raw['dimension'] ?? null) || is_string($raw['dimension'] ?? null)) {
            // 维度本身是日期时就按它算
            $dim = null;

            try {
                $dim = self::field($fields, $raw['dimension'], $formName, '维度');
            } catch (InvalidArgumentException) {
            }

            $field = $dim !== null && self::isDate($dim['type']) ? $dim : ($dates[0] ?? null);
        } else {
            $field = $dates[0] ?? null;
        }

        if ($field === null) {
            throw new InvalidArgumentException('「'.$formName.'」上没有日期项，没法按「'.DashboardThemes::TIME_RANGES[$range].'」筛。');
        }

        $out = ['code' => $field['code'], 'label' => $field['label'], 'preset' => $range];

        if ($range === 'recent_days') {
            $out['days'] = max(1, min(3650, $days > 0 ? $days : 30));
        }

        return $out;
    }

    private static function filterKind(string $type): string
    {
        return match (true) {
            self::isDate($type) => 'time',
            self::isNumber($type) => 'range',
            default => 'dropdown',
        };
    }

    private static function title(array $raw, array $widget, string $formName): string
    {
        $title = trim((string) ($raw['title'] ?? ''));

        if ($title !== '') {
            return mb_substr(self::titleMatchingDimension($title, $widget), 0, 30);
        }

        $form = mb_substr($formName, 0, 10);
        $range = isset($widget['time_range']) ? DashboardThemes::TIME_RANGES[$widget['time_range']['preset']] : '';
        $range = $range === '最近 N 天' ? '近'.($widget['time_range']['days'] ?? 30).'天' : $range;
        $metric = $widget['metric'] ?? null;
        $what = $metric === null ? '' : ($metric['aggregation'] === 'count' ? '数量' : $metric['label'].DashboardThemes::AGGREGATIONS[$metric['aggregation']]);

        return mb_substr(match ($widget['kind']) {
            'metric' => $range.$form.$what,
            'table' => $form.'明细',
            'filter' => '按'.$widget['dimension']['label'].'筛选',
            'progress' => $form.$metric['label'].'完成率',
            'line' => $range.$form.(isset($widget['dimension']['granularity']) ? DashboardThemes::GRANULARITIES[$widget['dimension']['granularity']] : '按'.$widget['dimension']['label']).'趋势',
            'ranking' => $range.$form.'按'.$widget['dimension']['label'].'排行',
            'pie' => $range.$form.$widget['dimension']['label'].'占比',
            default => $range.$form.'按'.$widget['dimension']['label'].'分布',
        }, 0, 30);
    }

    /**
     * 复测 F6 · 轻微：标题写「来料不合格批数月度趋势（按供应商）」，组件只按月分（一个组件只有一个分组维度），标题与内容不符。
     * 标题里「（按X）」「按X」说的不是这个组件真实的分组维度（也不是年 / 季 / 月 / 周 / 日）时，把这段去掉。
     */
    public static function titleMatchingDimension(string $title, array $widget): string
    {
        $dimension = is_array($widget['dimension'] ?? null) ? (string) ($widget['dimension']['label'] ?? '') : '';
        if ($dimension === '' || ($widget['kind'] ?? '') === 'filter') {
            return $title;
        }
        $fits = static function (string $x) use ($dimension): bool {
            $x = trim($x);

            return $x === '' || str_contains($dimension, $x) || str_contains($x, $dimension)
                || preg_match('/^(?:年|年度|季|季度|月|月份|月度|周|日|天|日期|时间|年月|每月|每周|每天|每日)$/u', $x) === 1;
        };
        $out = (string) preg_replace_callback('/\s*[（(]\s*(?:按|分)([^（）()]{1,12})[）)]/u', static fn (array $m): string => $fits($m[1]) ? $m[0] : '', $title);
        $out = (string) preg_replace_callback('/按([^\s按（）()]{1,8}?)(?=分布|排行|排名|占比|趋势|统计|对比|汇总|$)/u', static fn (array $m): string => $fits($m[1]) ? $m[0] : '', $out);
        // 复测 F8 · 轻微：「各项目实际成本排行」实际按「项目经理」分组 —— 「各」后面和维度只对上前半截的，改成真实维度
        $at = mb_strpos($out, '各');
        if ($at !== false && $at <= 6 && ! in_array($widget['kind'] ?? '', ['line', 'table', 'metric'], true)) {
            $after = mb_substr($out, $at + 1);
            $role = '/^(?:经理|负责人|主管|人|员|长)/u';
            $common = 0;
            while ($common < min(mb_strlen($after), mb_strlen($dimension)) && mb_substr($after, $common, 1) === mb_substr($dimension, $common, 1)) {
                $common++;
            }
            $short = $common >= 2 && $common < mb_strlen($dimension) && preg_match($role, mb_substr($dimension, $common)) === 1;
            $long = $common === mb_strlen($dimension) && preg_match($role, mb_substr($after, $common)) === 1;
            if ($short) {
                $out = mb_substr($out, 0, $at + 1).$dimension.mb_substr($after, $common);
            } elseif ($long) {
                $out = mb_substr($out, 0, $at + 1).$dimension.(string) preg_replace($role, '', mb_substr($after, $common));
            }
        }
        $out = trim($out);

        return mb_strlen($out) >= 2 ? $out : $title;
    }

    /** 尺寸、配色这些和取数无关的展示设置 */
    private static function finish(array $widget, array $raw, string $kind): array
    {
        $scheme = trim((string) ($raw['colorScheme'] ?? $raw['color_scheme'] ?? ''));

        if ($scheme !== '') {
            $resolved = DashboardThemes::resolveScheme($scheme);

            if ($resolved === null) {
                throw new InvalidArgumentException('配色「'.$scheme.'」没有，只能用：'.implode('、', array_keys(DashboardThemes::SCHEMES)).'。');
            }

            $widget['color_scheme'] = $resolved;
        }

        $width = $raw['width'] ?? $raw['size']['w'] ?? null;
        $height = $raw['height'] ?? $raw['size']['h'] ?? null;

        if ($width !== null || $height !== null) {
            $widget['size'] = DashboardLayout::size($kind, $width, $height);
        }

        return $widget;
    }
}
