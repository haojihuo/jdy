<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 一张统计报表的「版式」（和知识包 data_flows 同构），边改边保持能展开成合法的数据工厂画布。
 *
 * 新建（ReportSpec::compile）和改已有的（ReportSpec::amend）走同一套积木：
 *  - 加分组维度（多维：等级 × 部门；日期按日 / 周 / 月 / 季 / 年）；
 *  - 加度量（条数、合计、平均、最大、最小、去重条数、某个值的条数、某个值的占比、两个日期之间的天数）；
 *  - 加筛选条件（等于 / 不等于 / 大小 / 在其中 / 包含 / 为空 / 最近 N 天）；
 *  - 到期预警（距今 N 天内，含已过期）。
 *
 * 改已有的报表是在原版式上「加一块」，不推倒重来：知识包里写好的闭环率、超期率这些行业口径原样留着。
 * 列名、槽位在这里一次定死，DataFlowBuilder 只负责把它展开成节点图、自检。
 */
final class ReportDraft
{
    public const GRAINS = ['day', 'week', 'month', 'quarter', 'year'];

    public const FUNCS = ['count', 'sum', 'avg', 'max', 'min', 'count_distinct', 'count_if', 'ratio'];

    public const MAX_DIMENSIONS = 3;

    public const MAX_MEASURES = 8;

    /** 不能拿来分组的字段类型 */
    public const NOT_GROUPABLE = ['subform', 'image_upload', 'attachment', 'file_upload', 'signature', 'divider', 'rich_text', 'textarea', 'description', 'tabs', 'grid'];

    private const DATE_TYPES = ['date_time', 'date', 'datetime'];

    private const NUMBER_TYPES = ['number'];

    /** @var array<string, mixed> */
    private array $def;

    /** @var array<string, array<string, mixed>> code => 主表字段 */
    private array $fields = [];

    /** @var list<string> 给人看的「这次实际做了什么」 */
    private array $done = [];

    /** @var list<string> 做不到的（为什么） */
    private array $refused = [];

    /**
     * @param  array<string, mixed>  $definition  版式
     * @param  array<int, array<string, mixed>>  $fields  数据源表单的扁平字段（蓝图形态）
     * @param  array<string, array<string, mixed>>  $resolved  这条流现在实际对上的槽位（flow.slots）：先把槽位钉到真实字段上
     */
    public function __construct(array $definition, array $fields, array $resolved = [])
    {
        foreach ($fields as $field) {
            if (is_array($field) && ($field['parentId'] ?? null) === null && (string) ($field['code'] ?? '') !== '') {
                $this->fields[(string) $field['code']] = $field;
            }
        }

        $definition['source'] = is_array($definition['source'] ?? null) ? $definition['source'] : [];
        $definition['source']['slots'] = is_array($definition['source']['slots'] ?? null) ? $definition['source']['slots'] : [];

        // 槽位钉死：知识包写的 code 是蓝本里的（owner_dept），这套系统可能叫 dept；改过之后不能再靠别名去猜
        foreach ($definition['source']['slots'] as $slot => $spec) {
            $code = (string) ($resolved[$slot]['code'] ?? '');

            if ($code !== '' && is_array($spec)) {
                $definition['source']['slots'][$slot]['code'] = $code;
                $definition['source']['slots'][$slot]['label'] = (string) ($resolved[$slot]['label'] ?? $spec['label'] ?? $slot);
                unset($definition['source']['slots'][$slot]['aliases']);
            }
        }

        $steps = array_values(array_filter(is_array($definition['steps'] ?? null) ? $definition['steps'] : [], 'is_array'));

        if (($steps[0]['type'] ?? '') !== 'clean') {
            array_unshift($steps, ['type' => 'clean', 'name' => '列设置', 'keep' => [], 'formulas' => []]);
        }

        $steps[0]['keep'] = array_values(array_filter(is_array($steps[0]['keep'] ?? null) ? $steps[0]['keep'] : [], 'is_array'));
        $steps[0]['formulas'] = array_values(array_filter(is_array($steps[0]['formulas'] ?? null) ? $steps[0]['formulas'] : [], 'is_array'));
        $definition['steps'] = $steps;
        $definition['output'] = is_array($definition['output'] ?? null) ? $definition['output'] : ['name' => '输出'];
        unset($definition['custom']);

        $this->def = $definition;
    }

    /** 空白版式：新建一张报表从这里起步 */
    public static function blank(string $code, string $name, string $formKey, string $formName, array $fields): self
    {
        return new self([
            'code' => $code,
            'name' => $name,
            'kind' => 'report',
            'priority' => 300,
            'schedule' => 'daily_1',
            'description' => '对话里按要求搭的统计报表。',
            'source' => ['form_key' => $formKey, 'form_name' => $formName, 'slots' => []],
            'steps' => [['type' => 'clean', 'name' => '列设置', 'keep' => [], 'formulas' => []]],
            'output' => ['name' => '输出', 'dataset_name' => $name],
        ], $fields);
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $def = $this->def;
        // 没有任何列的 row_filter / derive 会让展开失败，交出去之前清掉空壳
        $def['steps'] = array_values(array_filter($def['steps'], static function (array $step): bool {
            return match ((string) ($step['type'] ?? '')) {
                'row_filter' => ($step['conditions'] ?? []) !== [],
                'derive' => ($step['formulas'] ?? []) !== [],
                'aggregate' => ($step['group'] ?? []) !== [] || ($step['metrics'] ?? []) !== [],
                default => true,
            };
        }));

        return $def;
    }

    /** @return list<string> */
    public function done(): array
    {
        return array_values(array_unique($this->done));
    }

    /** @return list<string> */
    public function refused(): array
    {
        return array_values(array_unique($this->refused));
    }

    public function setName(string $name): void
    {
        $name = mb_substr(trim($name), 0, 60);

        if ($name !== '') {
            $this->def['name'] = $name;
            $this->def['output']['dataset_name'] = $name;
        }
    }

    public function setKind(string $kind): void
    {
        $this->def['kind'] = $kind === 'alert' ? 'alert' : 'report';
    }

    public function setSchedule(string $schedule): void
    {
        if (in_array($schedule, DataFlowBuilder::SCHEDULES, true)) {
            $this->def['schedule'] = $schedule;
        }
    }

    public function isGrouped(): bool
    {
        return $this->aggregateIndex() !== null;
    }

    /** @return list<string> 现在按哪几列分组 */
    public function groupColumns(): array
    {
        $at = $this->aggregateIndex();

        return $at === null ? [] : array_values(array_map(static fn (array $g): string => (string) ($g['column'] ?? ''), $this->def['steps'][$at]['group'] ?? []));
    }

    // ---------- 维度 ----------

    /**
     * 加一个分组维度。日期字段按粒度（默认按月）。
     *
     * @return string|null 分组用的列名；已经按它分过组时返回 null
     */
    public function addDimension(array $field, ?string $grain = null): ?string
    {
        $type = (string) ($field['type'] ?? '');
        $label = self::clean((string) ($field['label'] ?? ''));

        if (in_array($type, self::NOT_GROUPABLE, true)) {
            $this->refused[] = '「'.$label.'」是'.self::typeName($type).'，不能拿来分组。';

            return null;
        }

        if (in_array($type, self::DATE_TYPES, true)) {
            $grain = in_array($grain, self::GRAINS, true) ? $grain : 'month';
            $column = $this->grainColumn($field, $grain);
            $text = '按'.$this->grainWord($grain).'（'.$label.'）';
        } else {
            $column = $this->keepColumn($field);
            $text = '按「'.$label.'」';
        }

        $at = $this->ensureAggregate();
        $groups = $this->def['steps'][$at]['group'] ?? [];

        foreach ($groups as $g) {
            if (($g['column'] ?? '') === $column) {
                return null;
            }
        }

        if (count($groups) >= self::MAX_DIMENSIONS) {
            $this->refused[] = '一张报表最多按 '.self::MAX_DIMENSIONS.' 项分组，「'.$label.'」没有再加（可以另建一张）。';

            return null;
        }

        $this->def['steps'][$at]['group'][] = ['column' => $column, 'type' => 'string'];
        $this->done[] = $text.'分开统计';

        return $column;
    }

    /** 去掉一个分组维度（按列名里含这个词认） */
    public function removeDimension(string $word): bool
    {
        $at = $this->aggregateIndex();

        if ($at === null || trim($word) === '') {
            return false;
        }

        $groups = $this->def['steps'][$at]['group'] ?? [];
        $kept = array_values(array_filter($groups, static fn (array $g): bool => mb_strpos((string) ($g['column'] ?? ''), $word) === false));

        if (count($kept) === count($groups)) {
            return false;
        }

        $this->def['steps'][$at]['group'] = $kept;
        $this->done[] = '不再按「'.$word.'」分组';

        return true;
    }

    /** 日期维度换粒度（按月 → 按季度）：去掉原来那一列分组，按新粒度加回去 */
    public function regrain(array $field, string $grain): bool
    {
        $at = $this->aggregateIndex();

        if ($at === null || ! in_array($grain, self::GRAINS, true)) {
            return false;
        }

        $code = (string) ($field['code'] ?? '');
        $formulas = $this->def['steps'][0]['formulas'];
        $changed = false;

        foreach ($this->def['steps'][$at]['group'] as $i => $g) {
            foreach ($formulas as $f) {
                if (($f['name'] ?? '') === ($g['column'] ?? '') && $this->formulaUsesField((string) ($f['expression'] ?? ''), $code)) {
                    unset($this->def['steps'][$at]['group'][$i]);
                    $changed = true;
                }
            }
        }

        $this->def['steps'][$at]['group'] = array_values($this->def['steps'][$at]['group']);

        if (! $changed) {
            return false;
        }

        $column = $this->grainColumn($field, $grain);
        array_unshift($this->def['steps'][$at]['group'], ['column' => $column, 'type' => 'string']);
        $this->done[] = '时间改成'.$this->grainWord($grain).'统计';

        return true;
    }

    // ---------- 度量 ----------

    /**
     * 加一个度量。
     *
     * @param  array{func: string, field?: array|null, values?: list<string>, between?: array{0: array, 1: array}, as?: string}  $m
     * @return string|null 输出列名；做不到或已经有了返回 null
     */
    public function addMeasure(array $m): ?string
    {
        $func = strtolower(trim((string) ($m['func'] ?? 'count')));
        $field = is_array($m['field'] ?? null) ? $m['field'] : null;
        $as = trim((string) ($m['as'] ?? ''));

        if (! in_array($func, self::FUNCS, true)) {
            $this->refused[] = '「'.$func.'」这种算法数据工厂没有。';

            return null;
        }

        $at = $this->ensureAggregate();

        if (count($this->def['steps'][$at]['metrics'] ?? []) >= self::MAX_MEASURES) {
            $this->refused[] = '一张报表最多算 '.self::MAX_MEASURES.' 个数，其余没有再加。';

            return null;
        }

        // 两个日期之间隔几天（整改用了几天）：先算出天数列，再按数值求平均 / 合计 / 最大
        if (is_array($m['between'] ?? null) && count($m['between']) === 2) {
            [$from, $to] = array_values($m['between']);
            $name = $this->unique(self::stem((string) ($to['label'] ?? '')).'用时天数');
            $this->addFormula($name, 'number', PlatformFormula::daysBetween($this->ref($from), $this->ref($to)));
            $func = in_array($func, ['sum', 'max', 'min'], true) ? $func : 'avg';

            return $this->metric($at, $func, $name, 'number', $as !== '' ? $as : self::FUNC_WORDS[$func].$name, '「'.self::clean((string) ($from['label'] ?? '')).'」到「'.self::clean((string) ($to['label'] ?? '')).'」的'.self::FUNC_WORDS[$func].'天数');
        }

        switch ($func) {
            case 'count':
                $column = $this->countColumn();

                return $column === null ? null : $this->metric($at, 'count', $column, 'string', $as !== '' ? $as : $this->countName(), '条数');

            case 'count_distinct':
                if ($field === null) {
                    return null;
                }
                $column = $this->keepColumn($field);
                $label = self::clean((string) ($field['label'] ?? ''));

                return $this->metric($at, 'count_distinct', $column, 'string', $as !== '' ? $as : $label.'数（去重）', '有几个不同的「'.$label.'」');

            case 'count_if':
            case 'ratio':
                return $field === null ? null : $this->valueMeasure($at, $func, $field, array_values(array_filter(array_map('strval', (array) ($m['values'] ?? [])))), $as);

            default:
                if ($field === null) {
                    return null;
                }

                $label = self::clean((string) ($field['label'] ?? ''));

                if (! in_array((string) ($field['type'] ?? ''), self::NUMBER_TYPES, true)) {
                    $this->refused[] = '「'.$label.'」不是数字，算不了'.self::FUNC_WORDS[$func].'（可以按它分组数条数）。';

                    return null;
                }

                $column = $this->keepColumn($field);

                return $this->metric($at, $func, $column, 'number', $as !== '' ? $as : self::short($label).self::FUNC_SUFFIX[$func], '「'.$label.'」'.self::FUNC_SUFFIX[$func]);
        }
    }

    /** 已经有的度量（输出列名） @return list<string> */
    public function measures(): array
    {
        $at = $this->aggregateIndex();
        $out = $at === null ? [] : array_map(static fn (array $m): string => (string) ($m['as'] ?? ''), $this->def['steps'][$at]['metrics'] ?? []);

        foreach ($this->def['steps'] as $step) {
            if (($step['type'] ?? '') === 'derive') {
                foreach ($step['formulas'] ?? [] as $f) {
                    $out[] = (string) ($f['name'] ?? '');
                }
            }
        }

        return array_values(array_filter($out));
    }

    // ---------- 筛选 ----------

    /**
     * 只算满足条件的单子。
     *
     * @param  string  $op  = != > >= < <= in not_in contains empty not_empty within_days
     */
    public function addFilter(array $field, string $op, mixed $value = null): bool
    {
        $label = self::clean((string) ($field['label'] ?? ''));
        $op = strtolower(trim($op));

        if ($op === 'within_days') {
            $days = max(1, (int) $value);
            $name = $this->unique(self::stem($label).'距今天数');
            $this->addFormula($name, 'integer', PlatformFormula::daysSince($this->ref($field)));
            $this->condition($name, '<=', (string) $days);
            $this->condition($name, '>=', '0');
            $this->done[] = '只算「'.$label.'」在最近 '.$days.' 天内的';

            return true;
        }

        $map = ['=' => '=', '==' => '=', '!=' => '!=', '<>' => '!=', '>' => '>', '>=' => '>=', '<' => '<', '<=' => '<=',
            'in' => 'IN', 'not_in' => 'NOT IN', 'contains' => 'LIKE', 'empty' => 'IS NULL', 'not_empty' => 'IS NOT NULL'];

        if (! isset($map[$op])) {
            $this->refused[] = '筛选条件「'.$op.'」数据工厂不支持。';

            return false;
        }

        $values = is_array($value) ? array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $value))) : [trim((string) $value)];
        $operator = $map[$op];

        if (count($values) > 1 && $operator === '=') {
            $operator = 'IN';
        }

        if (count($values) > 1 && $operator === '!=') {
            $operator = 'NOT IN';
        }

        $column = $this->keepColumn($field);
        $text = in_array($operator, ['IS NULL', 'IS NOT NULL'], true) ? '' : implode(',', $values);
        $this->condition($column, $operator, $text);
        $this->done[] = match ($operator) {
            'IN', '=' => '只算「'.$label.'」是'.implode('、', $values).'的',
            'NOT IN', '!=' => '不算「'.$label.'」是'.implode('、', $values).'的',
            'LIKE' => '只算「'.$label.'」里有「'.$text.'」的',
            'IS NULL' => '只算「'.$label.'」没填的',
            'IS NOT NULL' => '只算「'.$label.'」填了的',
            default => '只算「'.$label.'」'.$operator.' '.$text.' 的',
        };

        return true;
    }

    // ---------- 到期预警 ----------

    /**
     * 到期预警：算出距今剩余天数和预警级别，只留 N 天内到期（含已过期）的。
     *
     * @return string 剩余天数那一列的列名
     */
    public function expiry(array $field, int $days): string
    {
        $days = max(1, min(3650, $days));
        $ref = $this->ref($field);
        $left = $this->unique('剩余天数');
        $this->addFormula($left, 'integer', PlatformFormula::daysUntil($ref));
        $level = $this->unique('预警级别');
        $urgent = min(30, max(1, intdiv($days, 2)));
        $expr = PlatformFormula::daysUntil($ref);
        $this->addFormula($level, 'string', "IFS(({$expr})<0,'已过期',({$expr})<={$urgent},'紧急',TRUE(),'关注')");
        $this->condition($left, '<=', (string) $days);
        $this->done[] = '列出「'.self::clean((string) ($field['label'] ?? '')).'」在 '.$days.' 天内到期（含已过期）的';

        return $left;
    }

    /**
     * 改到期预警的天数窗口（60 天 → 30 天）。认「剩余天数 <= N」这条筛选。
     */
    public function setWindow(int $days): bool
    {
        foreach ($this->def['steps'] as $i => $step) {
            if (($step['type'] ?? '') !== 'row_filter') {
                continue;
            }

            foreach ($step['conditions'] ?? [] as $j => $cond) {
                if (preg_match('/剩余|距|天数/u', (string) ($cond['column'] ?? '')) === 1 && in_array((string) ($cond['operator'] ?? ''), ['<=', '<'], true)) {
                    $this->def['steps'][$i]['conditions'][$j]['value'] = (string) max(1, $days);
                    $this->done[] = '预警范围改成 '.$days.' 天内';

                    return true;
                }
            }
        }

        return false;
    }

    /** 到期预警里那一列「剩余天数」对应的日期字段（code）；没有返回 null */
    public function expiryField(): ?string
    {
        foreach ($this->def['steps'][0]['formulas'] as $f) {
            $expr = (string) ($f['expression'] ?? '');

            if (preg_match('/DATEDIFF\(\s*\[\{\{\s*([a-z0-9_]+)\s*\}\}\]\s*,\s*TODAY/i', $expr, $m) === 1) {
                return (string) ($this->def['source']['slots'][$m[1]]['code'] ?? '') ?: null;
            }

            if (preg_match('/^IF\(YEAR\(\[\{\{\s*([a-z0-9_]+)\s*\}\}\]\)>0,ROUND\(\(YEAR\(\[/', $expr, $m) === 1 && str_contains($expr, '-YEAR(NOW())')) {
                return (string) ($this->def['source']['slots'][$m[1]]['code'] ?? '') ?: null;
            }

            // 复测 F8：现在的「剩余天数」是 PlatformFormula::daysUntil（日序号相减：到期日的序号在前、今天的在后）。
            // 以前只认 DATEDIFF / 按年月日拼的老写法，改新建的预警报表就「认不出按哪个日期预警」，白白多一轮修复
            if (preg_match('/^IF\(YEAR\(\[\{\{\s*([a-z0-9_]+)\s*\}\}\]\)>0,\(DAY\(\[\{\{\s*\1\s*\}\}\]\)/', $expr, $m) === 1 && str_contains($expr, '-(DAY(NOW())')) {
                return (string) ($this->def['source']['slots'][$m[1]]['code'] ?? '') ?: null;
            }
        }

        return null;
    }

    /** 预警窗口天数（剩余天数 <= N 的 N）；不是预警返回 null */
    public function window(): ?int
    {
        foreach ($this->def['steps'] as $step) {
            if (($step['type'] ?? '') !== 'row_filter') {
                continue;
            }

            foreach ($step['conditions'] ?? [] as $cond) {
                if (preg_match('/剩余|天数/u', (string) ($cond['column'] ?? '')) === 1 && in_array((string) ($cond['operator'] ?? ''), ['<=', '<'], true) && is_numeric($cond['value'] ?? null)) {
                    return (int) $cond['value'];
                }
            }
        }

        return null;
    }

    /** 到期统计里「已过期」的条数（到期日距今 < 0 天） */
    public function addExpiredCount(array $field): ?string
    {
        $at = $this->ensureAggregate();
        $flag = $this->unique('已过期标记');
        $this->addFormula($flag, 'integer', PlatformFormula::flagWhen(PlatformFormula::daysUntil($this->ref($field)), '<', 0));

        return $this->metric($at, 'sum', $flag, 'integer', '已过期数', '其中已过期的条数');
    }

    /** 明细型（预警清单）要多列出来的项 */
    public function show(array $field): void
    {
        $slot = $this->slotFor($field);
        $had = array_filter($this->def['steps'][0]['keep'], static fn (array $k): bool => ($k['slot'] ?? '') === $slot) !== [];
        $name = $this->keepColumn($field);
        // 复测 F8：清单上多列几项也算改了（以前不记，改预警清单「把回复期限列进去」被当成「没认出要改成什么样」）
        if (! $had) {
            $this->done[] = '清单里多列出「'.$name.'」';
        }
    }

    /**
     * 复测 F10：这张报表上落在「表单字段」上的筛选（不含剩余天数这类公式列），给另起的汇总表照抄。
     *
     * @return list<array{code: string, operator: string, value: string, column: string}>
     */
    public function fieldConditions(): array
    {
        $bySlotName = [];
        foreach ($this->def['steps'][0]['keep'] as $keep) {
            $code = (string) ($this->def['source']['slots'][(string) ($keep['slot'] ?? '')]['code'] ?? '');
            if ($code !== '' && isset($keep['as'])) {
                $bySlotName[(string) $keep['as']] = $code;
            }
        }
        $limit = $this->aggregateIndex() ?? count($this->def['steps']);
        $out = [];
        for ($i = 0; $i < $limit; $i++) {
            $step = $this->def['steps'][$i];
            if (($step['type'] ?? '') !== 'row_filter' || strtoupper((string) ($step['logic'] ?? 'AND')) !== 'AND') {
                continue;
            }
            foreach ($step['conditions'] ?? [] as $cond) {
                $column = (string) ($cond['column'] ?? '');
                if (isset($bySlotName[$column])) {
                    $out[] = ['code' => $bySlotName[$column], 'operator' => (string) ($cond['operator'] ?? ''), 'value' => (string) ($cond['value'] ?? ''), 'column' => $column];
                }
            }
        }

        return $out;
    }

    /** 复测 F10：把另一张报表（原预警）上落在字段上的筛选照抄过来 */
    public function inheritFilters(self $from): void
    {
        foreach ($from->fieldConditions() as $c) {
            $field = $this->fields[$c['code']] ?? null;
            if ($field !== null) {
                $this->condition($this->keepColumn($field), $c['operator'], $c['value']);
            }
        }
    }

    /** @return list<string> 现在的筛选（给人看）：「使用限制 != 停用」 */
    public function filterTexts(): array
    {
        $limit = $this->aggregateIndex() ?? count($this->def['steps']);
        $out = [];
        for ($i = 0; $i < $limit; $i++) {
            if (($this->def['steps'][$i]['type'] ?? '') !== 'row_filter') {
                continue;
            }
            foreach ($this->def['steps'][$i]['conditions'] ?? [] as $cond) {
                $out[] = trim((string) ($cond['column'] ?? '').' '.(string) ($cond['operator'] ?? '').' '.(string) ($cond['value'] ?? ''));
            }
        }

        return array_values(array_unique($out));
    }

    // ---------- 内部 ----------

    private const FUNC_WORDS = ['sum' => '合计', 'avg' => '平均', 'max' => '最长', 'min' => '最短', 'count' => '', 'count_distinct' => '', 'count_if' => '', 'ratio' => ''];

    private const FUNC_SUFFIX = ['sum' => '合计', 'avg' => '平均', 'max' => '最高', 'min' => '最低', 'count' => '', 'count_distinct' => '', 'count_if' => '', 'ratio' => ''];

    private function valueMeasure(int $at, string $func, array $field, array $values, string $as): ?string
    {
        $label = self::clean((string) ($field['label'] ?? ''));

        if ($values === []) {
            $this->refused[] = '「'.$label.'」要按哪个值算占比没说清楚。';

            return null;
        }

        $word = mb_substr(implode('', $values), 0, 10);
        $flagName = $this->unique($word.'标记');
        $this->addFormula($flagName, 'integer', PlatformFormula::flag($this->ref($field), $values));
        $countName = $this->metric($at, 'sum', $flagName, 'integer', $this->unique($word.'数'), '「'.$label.'」是'.implode('、', $values).'的条数');

        if ($func === 'count_if' || $countName === null) {
            return $countName;
        }

        $total = $this->totalMetric($at);

        if ($total === null) {
            return $countName;
        }

        foreach ($this->def['steps'] as $step) {
            foreach (($step['type'] ?? '') === 'derive' ? ($step['formulas'] ?? []) : [] as $f) {
                if (str_contains((string) ($f['expression'] ?? ''), '['.$countName.']/['.$total.']')) {
                    return (string) $f['name'];
                }
            }
        }

        $rate = $this->unique($as !== '' ? $as : $word.'占比');
        $this->addDerived($rate, "ROUND([{$countName}]/[{$total}]*100,1)");
        $this->done[] = '算「'.$label.'」是'.implode('、', $values).'的占比（%）';

        return $rate;
    }

    /** 已有的「总条数」指标；没有就加一个 */
    private function totalMetric(int $at): ?string
    {
        foreach ($this->def['steps'][$at]['metrics'] ?? [] as $m) {
            if (($m['func'] ?? '') === 'count') {
                return (string) $m['as'];
            }
        }

        $column = $this->countColumn();

        return $column === null ? null : $this->metric($at, 'count', $column, 'string', $this->countName(), '条数');
    }

    private function metric(int $at, string $func, string $column, string $type, string $alias, string $text): ?string
    {
        foreach ($this->def['steps'][$at]['metrics'] ?? [] as $m) {
            if (($m['func'] ?? '') === $func && ($m['column'] ?? '') === $column) {
                return (string) ($m['as'] ?? $alias);
            }
        }

        $alias = $this->unique(mb_substr($alias, 0, 24));
        $this->def['steps'][$at]['metrics'][] = ['func' => $func, 'column' => $column, 'type' => $type, 'as' => $alias];

        if ($text !== '') {
            $this->done[] = '算'.$text;
        }

        return $alias;
    }

    private function addDerived(string $name, string $expression): void
    {
        $at = null;

        foreach ($this->def['steps'] as $i => $step) {
            if (($step['type'] ?? '') === 'derive') {
                $at = $i;
            }
        }

        if ($at === null) {
            $this->def['steps'][] = ['type' => 'derive', 'name' => '指标计算', 'formulas' => []];
            $at = array_key_last($this->def['steps']);
        }

        $this->def['steps'][$at]['formulas'][] = ['name' => $name, 'type' => 'number', 'expression' => $expression];
    }

    /** 分组节点的位置；没有就在第一个 derive 之前（没有 derive 就放最后）插一个 */
    private function ensureAggregate(): int
    {
        $at = $this->aggregateIndex();

        if ($at !== null) {
            return $at;
        }

        $insert = count($this->def['steps']);

        foreach ($this->def['steps'] as $i => $step) {
            if (($step['type'] ?? '') === 'derive') {
                $insert = $i;
                break;
            }
        }

        array_splice($this->def['steps'], $insert, 0, [['type' => 'aggregate', 'name' => '分组', 'group' => [], 'metrics' => []]]);

        return $insert;
    }

    private function aggregateIndex(): ?int
    {
        foreach ($this->def['steps'] as $i => $step) {
            if (($step['type'] ?? '') === 'aggregate') {
                return $i;
            }
        }

        return null;
    }

    /** 加一条筛选条件：放在分组之前的那个 row_filter 里，没有就在列设置后面插一个 */
    private function condition(string $column, string $operator, string $value): void
    {
        $limit = $this->aggregateIndex() ?? count($this->def['steps']);
        $at = null;

        for ($i = 0; $i < $limit; $i++) {
            if (($this->def['steps'][$i]['type'] ?? '') === 'row_filter' && strtoupper((string) ($this->def['steps'][$i]['logic'] ?? 'AND')) === 'AND') {
                $at = $i;
            }
        }

        if ($at === null) {
            array_splice($this->def['steps'], 1, 0, [['type' => 'row_filter', 'name' => '筛选', 'logic' => 'AND', 'conditions' => []]]);
            $at = 1;
        }

        foreach ($this->def['steps'][$at]['conditions'] as $cond) {
            if (($cond['column'] ?? '') === $column && ($cond['operator'] ?? '') === $operator && (string) ($cond['value'] ?? '') === $value) {
                return;
            }
        }

        $this->def['steps'][$at]['conditions'][] = ['column' => $column, 'operator' => $operator, 'value' => $value];
    }

    /** 数条数用的列：已有 count 指标用的那列 → 编号槽位 → 流水号 → 必填项 → 第一列 */
    private function countColumn(): ?string
    {
        $at = $this->aggregateIndex();

        foreach ($at === null ? [] : ($this->def['steps'][$at]['metrics'] ?? []) as $m) {
            if (($m['func'] ?? '') === 'count') {
                return (string) $m['column'];
            }
        }

        $slots = $this->def['source']['slots'];

        if (isset($slots['no'])) {
            $field = $this->fields[(string) ($slots['no']['code'] ?? '')] ?? null;

            if ($field !== null) {
                return $this->keepColumn($field);
            }
        }

        foreach (['serial_number', 'input_text', 'select', 'radio', 'department_picker', 'member_picker', 'date_time'] as $type) {
            foreach ($this->fields as $field) {
                if ((string) ($field['type'] ?? '') === $type && (($field['required'] ?? false) || $type === 'serial_number')) {
                    return $this->keepColumn($field);
                }
            }
        }

        foreach ($this->def['steps'][0]['keep'] as $keep) {
            return (string) ($keep['as'] ?? '');
        }

        $first = array_values(array_filter($this->fields, static fn (array $f): bool => ! in_array((string) ($f['type'] ?? ''), self::NOT_GROUPABLE, true)))[0] ?? null;

        return $first === null ? null : $this->keepColumn($first);
    }

    /** 「隐患数」「证书数」：按数据源表单名起 */
    private function countName(): string
    {
        $form = (string) ($this->def['source']['form_name'] ?? '');
        $stem = (string) preg_replace('/(台账|登记表|登记|记录表|记录|档案|清单|报告|申请单|申请|单|表|管理)$/u', '', $form);
        $stem = mb_strlen($stem) >= 2 && mb_strlen($stem) <= 6 ? $stem : '';

        return $stem !== '' ? $stem.'数' : '条数';
    }

    /** 这个字段在列设置里的列名；还没留就留下 */
    private function keepColumn(array $field): string
    {
        $slot = $this->slotFor($field);

        foreach ($this->def['steps'][0]['keep'] as $keep) {
            if (($keep['slot'] ?? '') === $slot) {
                return (string) ($keep['as'] ?? self::clean((string) ($field['label'] ?? $slot)));
            }
        }

        $name = $this->unique(self::clean((string) ($field['label'] ?? $slot)) ?: $slot);
        $keep = ['slot' => $slot, 'as' => $name];

        if (in_array((string) ($field['type'] ?? ''), self::NUMBER_TYPES, true)) {
            $keep['type'] = 'number';
        }

        $this->def['steps'][0]['keep'][] = $keep;

        return $name;
    }

    private function grainColumn(array $field, string $grain): string
    {
        $ref = $this->ref($field);
        $expr = PlatformFormula::grain($ref, $grain);

        foreach ($this->def['steps'][0]['formulas'] as $f) {
            if (($f['expression'] ?? '') === $expr) {
                return (string) $f['name'];
            }
        }

        $name = $this->unique(self::stem(self::clean((string) ($field['label'] ?? ''))).PlatformFormula::grainLabel($grain));
        $this->addFormula($name, 'string', $expr);

        return $name;
    }

    private function addFormula(string $name, string $type, string $expression): void
    {
        $this->def['steps'][0]['formulas'][] = ['name' => $name, 'type' => $type, 'expression' => $expression];
    }

    /** 公式里引用这个字段：[{{槽位}}]，展开时换成字段 code */
    private function ref(array $field): string
    {
        return '[{{'.$this->slotFor($field).'}}]';
    }

    private function formulaUsesField(string $expression, string $code): bool
    {
        foreach ($this->def['source']['slots'] as $slot => $spec) {
            if ((string) ($spec['code'] ?? '') === $code && str_contains($expression, '{{'.$slot.'}}')) {
                return true;
            }
        }

        return str_contains($expression, '['.$code.']');
    }

    /** 字段对应的槽位；没有就按语义起一个（dept / level / type / status / amount / ……，PageBuilder 认这些名字） */
    private function slotFor(array $field): string
    {
        $code = (string) ($field['code'] ?? '');

        foreach ($this->def['source']['slots'] as $slot => $spec) {
            if ((string) ($spec['code'] ?? '') === $code) {
                return (string) $slot;
            }
        }

        $slot = self::semanticSlot($field);

        if (isset($this->def['source']['slots'][$slot])) {
            $slot = 'f_'.substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower($code)) ?: substr(sha1($code), 0, 8), 0, 24);
        }

        $n = 2;
        $base = $slot;

        while (isset($this->def['source']['slots'][$slot])) {
            $slot = $base.'_'.$n++;
        }

        $type = (string) ($field['type'] ?? '');
        $this->def['source']['slots'][$slot] = [
            'code' => $code,
            'label' => (string) ($field['label'] ?? $code),
            'type' => in_array($type, self::NUMBER_TYPES, true) ? 'number' : (in_array($type, self::DATE_TYPES, true) ? 'date' : 'string'),
        ];

        return $slot;
    }

    public static function semanticSlot(array $field): string
    {
        $type = (string) ($field['type'] ?? '');
        $label = (string) ($field['label'] ?? '');

        return match (true) {
            $type === 'serial_number' => 'no',
            in_array($type, ['department_picker', 'department_multi'], true) => 'dept',
            in_array($type, self::DATE_TYPES, true) => preg_match('/到期|有效期|期限|截止|复审|下次|届满/u', $label) === 1 ? 'due' : 'date',
            in_array($type, self::NUMBER_TYPES, true) => match (true) {
                preg_match('/损失/u', $label) === 1 => 'loss',
                preg_match('/金额|费用|成本|投入|价|款|钱|罚|奖/u', $label) === 1 => 'amount',
                preg_match('/学时|工时|时长|小时|天数|用时|耗时/u', $label) === 1 => 'hours',
                preg_match('/伤亡/u', $label) === 1 => 'casualty',
                preg_match('/数量|人数|件数|个数|次数/u', $label) === 1 => 'qty',
                default => 'value',
            },
            preg_match('/等级|级别/u', $label) === 1 => 'level',
            preg_match('/类型|类别|种类|分类/u', $label) === 1 => 'type',
            preg_match('/状态/u', $label) === 1 => 'status',
            preg_match('/结果|结论/u', $label) === 1 => 'result',
            preg_match('/位置|地点|区域|车间|场所/u', $label) === 1 => 'location',
            default => 'category',
        };
    }

    /** 列名不能重复：已经有了就加后缀 */
    private function unique(string $name): string
    {
        $name = trim($name) === '' ? '列' : trim($name);
        $taken = $this->columnNames();

        if (! in_array($name, $taken, true)) {
            return $name;
        }

        for ($i = 2; $i < 50; $i++) {
            if (! in_array($name.$i, $taken, true)) {
                return $name.$i;
            }
        }

        return $name.'_'.substr(sha1($name.count($taken)), 0, 4);
    }

    /** @return list<string> */
    private function columnNames(): array
    {
        $names = [];

        foreach ($this->def['steps'] as $step) {
            foreach ($step['keep'] ?? [] as $k) {
                $names[] = (string) ($k['as'] ?? '');
            }
            foreach ($step['formulas'] ?? [] as $f) {
                $names[] = (string) ($f['name'] ?? '');
            }
            foreach ($step['metrics'] ?? [] as $m) {
                $names[] = (string) ($m['as'] ?? '');
            }
        }

        return $names;
    }

    private function grainWord(string $grain): string
    {
        return match ($grain) {
            'day' => '每天',
            'week' => '每周',
            'quarter' => '每季度',
            'year' => '每年',
            default => '每月',
        };
    }

    private static function typeName(string $type): string
    {
        return match ($type) {
            'image_upload' => '图片',
            'attachment', 'file_upload' => '附件',
            'subform' => '明细',
            'textarea', 'rich_text' => '大段文字',
            'signature' => '签名',
            default => '这一类',
        };
    }

    /** 列名：去掉括号里的单位和标点 */
    public static function clean(string $label): string
    {
        $label = (string) preg_replace('/[（(][^）)]*[）)]/u', '', $label);

        return mb_substr(trim((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $label)), 0, 20);
    }

    /** 「发现日期」→「发现」：后面要接「月份」「天数」 */
    private static function stem(string $label): string
    {
        $stem = (string) preg_replace('/(日期|时间|日)$/u', '', self::clean($label));

        return $stem === '' ? self::clean($label) : $stem;
    }

    /** 「直接经济损失元」→「直接经济损失」，太长截到 10 个字 */
    private static function short(string $label): string
    {
        return mb_substr(self::clean($label), 0, 10);
    }
}
