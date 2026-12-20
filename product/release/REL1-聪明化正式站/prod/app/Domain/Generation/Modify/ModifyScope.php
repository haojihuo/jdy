<?php

namespace App\Domain\Generation\Modify;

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
        $topLevel = false;
        $names = [];

        foreach ($seeds as $seed) {
            $column = $blueprint->findColumn($seed);

            if ($column === null) {
                continue;
            }

            $names[] = (string) ($column['name'] ?? $seed);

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

        return new self($columns, $parents, [], $topLevel, '栏目：'.implode('、', $names));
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
                $code = (string) ($op['flowCode'] ?? $op['patternCode'] ?? '');

                if (isset($this->flowCodes[$code])) {
                    return self::IN_SCOPE;
                }

                $owner = (string) ($op['formKey'] ?? $this->dataFlowOwner($blueprint, $code));

                return $owner !== '' && isset($this->columns[$owner]) ? self::IN_SCOPE : self::OUT_OF_SCOPE;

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
