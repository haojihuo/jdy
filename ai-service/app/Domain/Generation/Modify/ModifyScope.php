<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 用户选区换算成的「允许改动的栏目集合」。
 *
 * 选区有几种粒度（字段、审批节点、栏目、打印模板、数据流），到了栏目这一层它们
 * 都能归结为一个问题：这条 op 要动的是哪个栏目，那个栏目在不在用户划的圈里。
 * 分组展开到全部后代；选中表单时它所在的分组也算「可以往里加东西」的地方，
 * 否则「给这张表旁边再加一张退货单」会被拦下。
 */
final class ModifyScope
{
    public const IN_SCOPE = 'in';

    public const OUT_OF_SCOPE = 'out';

    /**
     * @param  array<string, true>  $columns  选区覆盖的栏目 key（分组已展开）
     * @param  array<string, true>  $parents  可以往下新建栏目的分组 key
     * @param  array<string, true>  $flowCodes  选中的数据流 code
     */
    private function __construct(
        private readonly array $columns,
        private readonly array $parents,
        private readonly array $flowCodes,
        private readonly bool $topLevelAllowed,
        private readonly string $label,
    ) {}

    /**
     * 没选区返回 null —— 那时候没有边界可言，交给意图路由去决定是改还是先出方案。
     *
     * @param  array<string, mixed>  $selection
     */
    public static function fromSelection(Blueprint $blueprint, array $selection): ?self
    {
        $kind = (string) ($selection['kind'] ?? '');
        $ids = array_values(array_filter(array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : [])));
        $formKey = trim((string) ($selection['formKey'] ?? ''));

        if ($kind === '') {
            return null;
        }

        // 选中一条数据流是「我在说这张报表」的焦点，不是边界：用户常常接着说
        // 「第二张也改成每小时」，而第二张可能挂在另一张表单上。这里不设硬边界
        if ($kind === 'data_flow') {
            return null;
        }

        $seeds = $kind === 'column' ? $ids : ($formKey !== '' ? [$formKey] : []);

        if ($seeds === []) {
            return null;
        }

        $columns = [];
        $parents = [];
        $flowCodes = [];
        $topLevel = false;
        $names = [];
        $feeds = [];

        foreach ($seeds as $seed) {
            $column = $blueprint->findColumn($seed);

            if ($column === null) {
                continue;
            }

            $names[] = (string) ($column['name'] ?? $seed);

            // 看板 / 聚合页本身没有能改的东西，内容全来自表单和报表（会话 35：选中「特殊作业许可看板」说
            // 「不能只有动火」，选区里只有看板栏目，任何操作都判在范围外，连 because 放行也用不上，三轮全被驳回）。
            // 把它取数的表单、对应报表一起算进选区
            if (in_array($column['node_type'] ?? '', ['dashboard', 'aggregate'], true)) {
                $sources = self::pageSources($blueprint, $seed);

                foreach ($sources['forms'] as $key) {
                    $columns[$key] = true;
                    $feeds[$key] = (string) ($blueprint->findColumn($key)['name'] ?? $key);
                }

                foreach ($sources['flows'] as $code) {
                    $flowCodes[$code] = true;
                }

                foreach ($sources['parents'] as $key) {
                    $parents[$key] = true;
                }
            }

            foreach (self::withDescendants($blueprint, $seed) as $key) {
                $columns[$key] = true;
            }

            if (($column['node_type'] ?? '') === 'group') {
                $parents[$seed] = true;
                $topLevel = $topLevel || ($column['parent_key'] ?? null) === null;

                continue;
            }

            $parentKey = (string) ($column['parent_key'] ?? '');

            if ($parentKey !== '') {
                $parents[$parentKey] = true;
            } else {
                $topLevel = true;
            }
        }

        if ($columns === []) {
            return null;
        }

        $label = '栏目：'.implode('、', $names);

        if ($feeds !== []) {
            $label .= '（连同它取数的表单：'.implode('、', array_slice(array_values($feeds), 0, 12)).(count($feeds) > 12 ? ' 等' : '').'，以及这些表单上的报表）';
        }

        return new self($columns, $parents, $flowCodes, $topLevel, $label);
    }

    /**
     * 看板 / 聚合页取数的来源：
     *  - forms：组件（widgets[].column_key）指向的表单；业务域看板（frm_cockpit_<模块>）再加上和这些表单同一分组的表单
     *    （看板按业务域出，「特殊作业许可看板不能只有动火」要动的正是同组的其他许可证）；
     *  - flows：这些表单上的报表 code（聚合页就是它那条报表的 pattern_code）；
     *  - parents：这些表单所在的分组（可以往里加新表单）。
     *
     * @return array{forms: list<string>, flows: list<string>, parents: list<string>}
     */
    public static function pageSources(Blueprint $blueprint, string $pageKey): array
    {
        $forms = [];
        $flows = [];
        $isDomainBoard = false;

        foreach ($blueprint->dashboards() as $board) {
            if ((string) ($board['__columnKey'] ?? '') !== $pageKey) {
                continue;
            }

            $isDomainBoard = str_starts_with($pageKey, PageBuilder::DASHBOARD_KEY_PREFIX);

            foreach ((array) ($board['widgets'] ?? []) as $widget) {
                $key = is_array($widget) ? (string) ($widget['column_key'] ?? '') : '';

                if ($key !== '') {
                    $forms[$key] = true;
                }
            }
        }

        foreach ($blueprint->aggregatePages() as $page) {
            if ((string) ($page['__columnKey'] ?? '') !== $pageKey) {
                continue;
            }

            $code = (string) ($page['pattern_code'] ?? '');

            if ($code !== '') {
                $flows[$code] = true;
            }
        }

        // 聚合页的列也可能还没生成（只剩栏目）：按约定的 key 前缀认出它那条报表
        if ($flows === [] && $forms === [] && str_starts_with($pageKey, PageBuilder::AGGREGATE_KEY_PREFIX)) {
            $flows[substr($pageKey, strlen(PageBuilder::AGGREGATE_KEY_PREFIX))] = true;
        }

        foreach ($blueprint->dataFlows() as $flow) {
            $code = (string) ($flow['pattern_code'] ?? '');
            $owner = (string) ($flow['__columnKey'] ?? '');

            if (isset($flows[$code]) && $owner !== '') {
                $forms[$owner] = true;
            }
        }

        $parents = [];

        foreach (array_keys($forms) as $key) {
            $parent = (string) ($blueprint->findColumn((string) $key)['parent_key'] ?? '');

            if ($parent !== '') {
                $parents[$parent] = true;
            }
        }

        if ($isDomainBoard) {
            foreach ($blueprint->columns() as $column) {
                $key = (string) ($column['key'] ?? '');

                if ($key !== '' && isset($parents[(string) ($column['parent_key'] ?? '')]) && $blueprint->isFormColumn($key)) {
                    $forms[$key] = true;
                }
            }
        }

        foreach ($blueprint->dataFlows() as $flow) {
            $code = (string) ($flow['pattern_code'] ?? '');

            if ($code !== '' && isset($forms[(string) ($flow['__columnKey'] ?? '')])) {
                $flows[$code] = true;
            }
        }

        $forms = array_values(array_filter(array_map('strval', array_keys($forms)), static fn (string $k): bool => $blueprint->findColumn($k) !== null));

        return ['forms' => $forms, 'flows' => array_map('strval', array_keys($flows)), 'parents' => array_map('strval', array_keys($parents))];
    }

    public function label(): string
    {
        return $this->label;
    }

    /** 这条 op 落在选区内还是外 */
    public function judge(Blueprint $blueprint, array $op, string $name): string
    {
        switch ($name) {
            case 'add_group':
            case 'add_form':
                $parentKey = trim((string) ($op['parentKey'] ?? ''));

                if ($parentKey === '') {
                    return $this->topLevelAllowed ? self::IN_SCOPE : self::OUT_OF_SCOPE;
                }

                return isset($this->parents[$parentKey]) || isset($this->columns[$parentKey])
                    ? self::IN_SCOPE
                    : self::OUT_OF_SCOPE;

            case 'move_column':
                $target = trim((string) ($op['parentKey'] ?? ''));
                $okTarget = $target === ''
                    ? $this->topLevelAllowed
                    : (isset($this->parents[$target]) || isset($this->columns[$target]));

                return $okTarget && isset($this->columns[(string) ($op['key'] ?? '')])
                    ? self::IN_SCOPE
                    : self::OUT_OF_SCOPE;

            case 'rename_column':
            case 'remove_column':
                return isset($this->columns[(string) ($op['key'] ?? '')]) ? self::IN_SCOPE : self::OUT_OF_SCOPE;

            case 'regenerate_data_flow':
            case 'remove_data_flow':
            case 'set_report':
                $code = (string) ($op['flowCode'] ?? $op['patternCode'] ?? '');

                if (isset($this->flowCodes[$code])) {
                    return self::IN_SCOPE;
                }

                $owner = (string) ($op['formKey'] ?? $this->dataFlowOwner($blueprint, $code));

                return $owner !== '' && isset($this->columns[$owner]) ? self::IN_SCOPE : self::OUT_OF_SCOPE;

            // ---- W1 驾驶舱 / 看板：按看板栏目判；新建看板看能不能在顶层 / 驾驶舱分组下建 ----
            case 'add_dashboard':
                return $this->topLevelAllowed || isset($this->columns[PageBuilder::COCKPIT_GROUP_KEY]) || isset($this->parents[PageBuilder::COCKPIT_GROUP_KEY])
                    ? self::IN_SCOPE
                    : self::OUT_OF_SCOPE;

            case 'add_widget':
            case 'update_widget':
            case 'remove_widget':
            case 'move_widget':
            case 'set_dashboard_theme':
            case 'remove_dashboard':
                return isset($this->columns[Ops\DashboardOps::targetKey($blueprint, $op)]) ? self::IN_SCOPE : self::OUT_OF_SCOPE;

            default:
                $formKey = (string) ($op['formKey'] ?? '');

                return $formKey !== '' && isset($this->columns[$formKey]) ? self::IN_SCOPE : self::OUT_OF_SCOPE;
        }
    }

    /** @param array<int, array> $ops */
    public function anyInScope(Blueprint $blueprint, array $ops): bool
    {
        foreach ($ops as $op) {
            if (! is_array($op)) {
                continue;
            }

            if ($this->judge($blueprint, $op, (string) ($op['op'] ?? '')) === self::IN_SCOPE) {
                return true;
            }
        }

        return false;
    }

    /** 给驳回信息用的目标描述 */
    public function describeTarget(Blueprint $blueprint, array $op): string
    {
        $key = (string) ($op['formKey'] ?? $op['key'] ?? $op['parentKey'] ?? '');

        // W1：看板操作的目标是 dashboardKey
        if (Ops\DashboardOps::handles((string) ($op['op'] ?? ''))) {
            $key = Ops\DashboardOps::targetKey($blueprint, $op);

            if ($key === '') {
                return '新看板';
            }
        }

        if ($key === '') {
            $code = (string) ($op['flowCode'] ?? $op['patternCode'] ?? '');

            return $code !== '' ? '数据流 '.$code : '顶层';
        }

        $column = $blueprint->findColumn($key);

        return $column === null ? $key : (string) ($column['name'] ?? $key).'（'.$key.'）';
    }

    /** @return array<int, string> */
    public function columnKeys(): array
    {
        return array_keys($this->columns);
    }

    private function dataFlowOwner(Blueprint $blueprint, string $code): string
    {
        foreach ($blueprint->dataFlows() as $flow) {
            if ((string) ($flow['pattern_code'] ?? '') === $code) {
                return (string) ($flow['__columnKey'] ?? '');
            }
        }

        return '';
    }

    /** @return array<int, string> */
    private static function withDescendants(Blueprint $blueprint, string $key): array
    {
        $keys = [$key];

        foreach ($blueprint->columns() as $column) {
            if (($column['parent_key'] ?? null) === $key) {
                $keys = array_merge($keys, self::withDescendants($blueprint, (string) ($column['key'] ?? '')));
            }
        }

        return array_values(array_unique($keys));
    }
}
