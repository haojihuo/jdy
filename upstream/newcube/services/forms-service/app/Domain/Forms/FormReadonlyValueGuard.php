<?php

namespace App\Domain\Forms;

/**
 * 表单实例写入前剔除设计器标记为只读的字段值。
 *
 * 前端组装提交数据时已跳过只读字段，但只读只靠前端拦截的话，改页面元素或直接调接口就能写进去。
 * 判定与前端字段树一致：字段自身 readonly=true，或所在标签页/子表容器为只读。
 *
 * 子表内的只读列不在此处剔除：子表保存是整表重写，前端会把只读列的已有值随行带回，
 * 行没有稳定标识，丢掉这些列会把已存值抹掉。整个子表只读时才丢弃该子表的提交。
 *
 * 新增时配了默认值的只读字段放行：只读只是不让填写人改，默认值仍要落库。
 * 其中固定默认值以表单定义为准，提交值对不上就改回定义里的值；当前账号/部门/时间、
 * 数据联动、默认值公式依赖登录态或其它字段，服务端暂不重算，接受前端算好的值。
 * 「是否配了默认值」的判定与前端 hasConfiguredFieldDefault 保持一致。
 *
 * 公式字段（formulaText 非空）新增和编辑都放行：值由页面按依赖字段实时算出，
 * 服务端暂不重算，接受前端算好的值。
 */
class FormReadonlyValueGuard
{
    private const DEFAULT_NONE = 'none';

    private const DEFAULT_STATIC = 'static';

    private const DEFAULT_DYNAMIC = 'dynamic';

    /**
     * 编辑用：只读字段一律剔除，保持库里的原值。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema  扁平的 PersistedFieldSchema 列表
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string|int, mixed>|null  $subformValues  子表字段 id => 行列表
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    public function strip(array $fieldSchema, ?array $rootValues, ?array $subformValues): array
    {
        return $this->guard($fieldSchema, $rootValues, $subformValues, false);
    }

    /**
     * 新增用：配了默认值的只读主表字段保留，固定默认值按表单定义校正；其余同 {@see strip}。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>  $rootValues
     * @param  array<string|int, mixed>  $subformValues
     * @return array{0: array<string, mixed>, 1: array<string|int, mixed>}
     */
    public function stripForCreate(array $fieldSchema, array $rootValues, array $subformValues): array
    {
        /** @var array{0: array<string, mixed>, 1: array<string|int, mixed>} */
        return $this->guard($fieldSchema, $rootValues, $subformValues, true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string|int, mixed>|null  $subformValues
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    private function guard(array $fieldSchema, ?array $rootValues, ?array $subformValues, bool $creating): array
    {
        if ($fieldSchema === []) {
            return [$rootValues, $subformValues];
        }

        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field)) {
                $id = trim((string) ($field['id'] ?? ''));
                if ($id !== '') {
                    $byId[$id] = $field;
                }
            }
        }

        $rootKeys = [];
        $subformKeys = [];
        $staticDefaults = [];
        foreach ($byId as $id => $field) {
            if ($this->hasSubformAncestor($field, $byId) || ! $this->isEffectivelyReadonly($field, $byId)) {
                continue;
            }
            $isSubform = (string) ($field['type'] ?? '') === 'subform';
            if (! $isSubform && $this->isFormulaField($field)) {
                continue;
            }
            // jdy2-g1: 只读的默认值公式字段（如 AI 生成的合计）编辑时也放行，否则依赖字段改了合计不更新。
            // 放行的值由 XI 公式核对兜底（FormulaGate::update：只认库里原值或按当前数据新算的值）；XI 关掉时照旧剔除。
            if (! $isSubform && ! $creating && $this->isCheckedDefaultFormula($field)) {
                continue;
            }
            $keys = $this->fieldKeys($id, $field);
            if ($isSubform) {
                $subformKeys += $keys;

                continue;
            }
            $defaultKind = $creating ? $this->defaultKind($field) : self::DEFAULT_NONE;
            if ($defaultKind === self::DEFAULT_NONE) {
                $rootKeys += $keys;
            } elseif ($defaultKind === self::DEFAULT_STATIC) {
                $staticDefaults[] = [$keys, $field];
            }
        }

        if (is_array($rootValues) && $rootKeys !== []) {
            $rootValues = array_diff_key($rootValues, $rootKeys);
        }
        if (is_array($rootValues)) {
            foreach ($staticDefaults as [$keys, $field]) {
                $rootValues = $this->enforceStaticDefault($rootValues, $keys, $field);
            }
        }
        if (is_array($subformValues) && $subformKeys !== []) {
            $subformValues = array_diff_key($subformValues, $subformKeys);
        }

        return [$rootValues, $subformValues];
    }

    /**
     * 字段配置的默认值类型：无 / 固定值（服务端可校正）/ 动态值（服务端暂不重算）。
     *
     * @param  array<string, mixed>  $field
     */
    private function defaultKind(array $field): string
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $type = (string) ($field['type'] ?? '');

        $currentFlags = [
            'member_picker' => 'defaultCurrentAccount',
            'member_multi' => 'defaultCurrentAccount',
            'department_picker' => 'defaultCurrentDepartment',
            'department_multi' => 'defaultCurrentDepartment',
        ];
        if (isset($currentFlags[$type]) && ($settings[$currentFlags[$type]] ?? false) === true) {
            return self::DEFAULT_DYNAMIC;
        }

        // 生效条件与前端渲染页求值一致：公式按推断模式，联动与自定义值要求显式选中
        $explicit = (string) ($settings['defaultMode'] ?? 'none');
        $dynamicMode = $explicit === 'linkage' || $explicit === 'formula';
        if ($type === 'date_time' && ($settings['defaultCurrentTime'] ?? false) === true && ! $dynamicMode) {
            return self::DEFAULT_DYNAMIC;
        }
        if ($this->resolveDefaultMode($settings) === 'formula') {
            return self::DEFAULT_DYNAMIC;
        }
        if ($explicit === 'linkage') {
            return $this->isLinkageConfigured($settings['defaultLinkage'] ?? null) ? self::DEFAULT_DYNAMIC : self::DEFAULT_NONE;
        }
        if ($explicit === 'custom' && $this->hasCustomDefault($settings['defaultValue'] ?? null)) {
            return self::DEFAULT_STATIC;
        }

        return self::DEFAULT_NONE;
    }

    /**
     * 与前端 readDefaultMode 一致：显式模式有对应配置时以它为准，否则按实际配置推断；都没配返回 none。
     *
     * @param  array<string, mixed>  $settings
     */
    private function resolveDefaultMode(array $settings): string
    {
        $configured = [
            'formula' => trim((string) ($settings['defaultFormulaText'] ?? '')) !== '',
            'linkage' => $this->isLinkageConfigured($settings['defaultLinkage'] ?? null),
            'custom' => $this->hasCustomDefault($settings['defaultValue'] ?? null),
        ];

        $explicit = (string) ($settings['defaultMode'] ?? '');
        if (($configured[$explicit] ?? false) === true) {
            return $explicit;
        }
        foreach ($configured as $mode => $ok) {
            if ($ok) {
                return $mode;
            }
        }

        return self::DEFAULT_NONE;
    }

    private function isLinkageConfigured(mixed $raw): bool
    {
        if (! is_array($raw)) {
            return false;
        }
        $systemId = (int) ($raw['sourceSystemId'] ?? $raw['source_system_id'] ?? 0);
        $columnId = (int) ($raw['sourceColumnId'] ?? $raw['source_column_id'] ?? 0);
        if ($systemId <= 0 || $columnId <= 0) {
            return false;
        }
        foreach (['sourceFieldId', 'source_field_id', 'sourceDisplayPath', 'source_display_path'] as $key) {
            if (trim((string) ($raw[$key] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function hasCustomDefault(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return (string) $value !== '';
    }

    /**
     * 提交了该字段时，值必须等于表单定义里的固定默认值，否则改回定义值。
     * 没提交（如被字段关联隐藏）不补，保持前端的隐藏语义。
     *
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, true>  $keys
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function enforceStaticDefault(array $rootValues, array $keys, array $field): array
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $expected = $this->coerceStaticDefault($settings['defaultValue'] ?? null, (string) ($field['type'] ?? ''));
        $expected = $this->filterOptionDefault($expected, $field, $settings);

        foreach (array_keys($keys) as $key) {
            if (! array_key_exists($key, $rootValues)) {
                continue;
            }
            if ($this->comparableValue($rootValues[$key]) !== $this->comparableValue($expected)) {
                $rootValues[$key] = $expected;
            }
        }

        return $rootValues;
    }

    /** 仅校正新增只读字段的服务端默认值，不过滤历史记录或客户端普通字段值。 */
    private function filterOptionDefault(mixed $value, array $field, array $settings): mixed
    {
        $type = (string) ($field['type'] ?? '');
        if (! in_array($type, ['radio', 'select', 'checkbox', 'multi_select'], true)) {
            return $value;
        }

        // 旧定义可能未存 options；仅在明确提供选项数组时约束有效集合。
        $options = is_array($settings['options'] ?? null) ? $settings['options'] : null;
        $allowed = [];
        foreach ($options ?? [] as $option) {
            if (is_array($option) && array_key_exists('value', $option) && is_scalar($option['value'])) {
                $allowed[] = (string) $option['value'];
            }
        }
        $retired = is_array($settings['retiredOptionValues'] ?? null) ? $settings['retiredOptionValues'] : [];
        $retired = array_map('strval', array_filter($retired, 'is_scalar'));
        $isAllowed = static fn (mixed $item): bool => is_scalar($item)
            && ($options === null || in_array((string) $item, $allowed, true))
            && ! in_array((string) $item, $retired, true);

        if ($type === 'checkbox' || $type === 'multi_select') {
            return array_values(array_filter($value, $isAllowed));
        }

        return $isAllowed($value) ? $value : null;
    }

    /**
     * 与前端 coerceDefaultValueByFieldType + 提交归一化一致：多选拆成字符串数组，数字转数值。
     */
    private function coerceStaticDefault(mixed $raw, string $type): mixed
    {
        if ($type === 'checkbox' || $type === 'multi_select') {
            if (is_array($raw)) {
                return array_map(fn (mixed $item): string => (string) $item, array_values($raw));
            }
            $parts = preg_split('/[,，]/u', (string) $raw) ?: [];

            return array_values(array_filter(array_map('trim', $parts), fn (string $part): bool => $part !== ''));
        }
        if ($type === 'number') {
            if ($raw === null || $raw === '') {
                return null;
            }

            return is_numeric($raw) ? $raw + 0 : $raw;
        }

        return $raw;
    }

    /**
     * 比较用的规范形态：数字与数字字符串、首尾空白不作区分，数组逐项比较。
     */
    private function comparableValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->comparableValue($item), array_values($value));
        }
        if ($value === null) {
            return '';
        }
        if (is_numeric($value)) {
            return (string) ($value + 0);
        }

        return is_scalar($value) ? trim((string) $value) : $value;
    }

    /**
     * jdy2-g1: 默认值按公式生效（与前端 readDefaultMode 一致）且 XI 公式核对没有关掉。
     *
     * @param  array<string, mixed>  $field
     */
    private function isCheckedDefaultFormula(array $field): bool
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        if ($this->resolveDefaultMode($settings) !== 'formula') {
            return false;
        }
        try {
            $mode = strtolower(trim((string) config('jdy2_formula.mode', 'log')));
        } catch (\Throwable) {
            $mode = 'log'; // 没有容器（纯单元测试）时按默认值
        }

        return $mode !== 'off';
    }

    /**
     * 与前端 isFormulaField 一致：formulaText 非空即公式字段。
     *
     * @param  array<string, mixed>  $field
     */
    private function isFormulaField(array $field): bool
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

        return trim((string) ($settings['formulaText'] ?? '')) !== '';
    }

    /**
     * 字段自身只读，或沿 parentId 上溯任一容器只读。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function isEffectivelyReadonly(array $field, array $byId): bool
    {
        $guard = 0;
        $current = $field;
        while ($guard < 32) {
            if (($current['readonly'] ?? false) === true) {
                return true;
            }
            $parentId = trim((string) ($current['parentId'] ?? ''));
            if ($parentId === '' || ! isset($byId[$parentId])) {
                return false;
            }
            $current = $byId[$parentId];
            $guard++;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function hasSubformAncestor(array $field, array $byId): bool
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($byId[$parentId]) && $guard < 32) {
            $parent = $byId[$parentId];
            if ((string) ($parent['type'] ?? '') === 'subform') {
                return true;
            }
            $parentId = trim((string) ($parent['parentId'] ?? ''));
            $guard++;
        }

        return false;
    }

    /**
     * 提交数据的键：前端优先用 code，其次 name，子表按字段 id；三者都收集，避免换个键名绕过。
     *
     * @param  array<string, mixed>  $field
     * @return array<string, true>
     */
    private function fieldKeys(string $id, array $field): array
    {
        $keys = [$id => true];
        foreach (['code', 'name'] as $attr) {
            $value = trim((string) ($field[$attr] ?? ''));
            if ($value !== '') {
                $keys[$value] = true;
            }
        }

        return $keys;
    }
}
