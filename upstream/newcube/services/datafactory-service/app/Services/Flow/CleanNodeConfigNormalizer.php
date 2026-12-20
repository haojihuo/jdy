<?php

namespace App\Services\Flow;

/**
 * 清洗节点配置归一化。
 *
 * 与前端 `node.config` 及表 `df_node_filter_config.clean_rules_json` / `filter_conditions_json` 字段对齐，
 * 统一为后端构建预览与物化数据使用的结构。
 */
class CleanNodeConfigNormalizer
{
    /**
     * @param  array<string, mixed>  $config  画布节点 config_json 与库表字段合并后的数组
     * @return array{
     *     selected_fields: list<array{field_code: string, name: string, type: string, enabled: bool, source_column: string}>,
     *     formula_fields: list<array{name: string, type: string, expression: string}>,
     *     filters: array{logic: string, children: list<array<string, mixed>>}
     * }
     */
    public function normalize(array $config): array
    {
        $clean = $config['clean_rules'] ?? $config['cleanRules'] ?? null;
        if (is_array($clean)) {
            $config = array_merge($config, $clean);
        }

        $selRaw = $config['selected_fields'] ?? $config['selectedFields'] ?? [];
        $selected = [];
        if (is_array($selRaw)) {
            foreach ($selRaw as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $code = trim((string) ($row['field_code'] ?? $row['fieldCode'] ?? ''));
                $name = trim((string) ($row['name'] ?? $row['field_name'] ?? $row['fieldName'] ?? ''));
                $type = strtolower(trim((string) ($row['type'] ?? $row['field_type'] ?? $row['fieldType'] ?? 'string')));
                if ($type === '') {
                    $type = 'string';
                }
                $enabled = $row['enabled'] ?? $row['is_enabled'] ?? true;
                $enabled = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($enabled === null) {
                    $enabled = true;
                }
                $src = trim((string) ($row['source_column'] ?? $row['sourceColumn'] ?? $row['original_field_name'] ?? $row['originalFieldName'] ?? $row['original_name'] ?? ''));
                if ($src === '' && $name !== '') {
                    $src = $name;
                }
                if ($code === '' && $name !== '') {
                    $code = $name;
                }
                if ($name === '' && $code !== '') {
                    $name = $code;
                }
                if ($code === '' && $name === '') {
                    continue;
                }
                $selected[] = [
                    'field_code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'enabled' => $enabled,
                    'source_column' => $src !== '' ? $src : $name,
                    'sort_order' => self::readSortOrder($row['sort_order'] ?? $row['sortOrder'] ?? null, count($selected)),
                ];
            }
        }

        $formRaw = $config['formula_fields'] ?? $config['formulaFields'] ?? [];
        $formulas = [];
        if (is_array($formRaw)) {
            foreach ($formRaw as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $fn = trim((string) ($row['name'] ?? $row['field_name'] ?? ''));
                $expr = trim((string) ($row['expression'] ?? $row['expr'] ?? ''));
                $type = strtolower(trim((string) ($row['type'] ?? 'string')));
                if ($type === '') {
                    $type = 'string';
                }
                $kind = strtolower(trim((string) ($row['calc_kind'] ?? $row['calcKind'] ?? 'formula')));
                if ($kind !== 'rank' && $kind !== 'cumulative') {
                    $kind = 'formula';
                }
                $srcField = trim((string) ($row['source_field'] ?? $row['sourceField'] ?? ''));
                if ($fn === '') {
                    continue;
                }
                if ($kind === 'formula' && $expr === '') {
                    continue;
                }
                if (($kind === 'rank' || $kind === 'cumulative') && $srcField === '' && $expr === '') {
                    continue;
                }
                $item = [
                    'name' => $fn,
                    'type' => $type,
                    'expression' => $expr !== '' ? $expr : $srcField,
                    'calc_kind' => $kind,
                    'sort_order' => self::readSortOrder($row['sort_order'] ?? $row['sortOrder'] ?? null, count($selected) + count($formulas)),
                ];
                if ($srcField !== '') {
                    $item['source_field'] = $srcField;
                }
                $remark = trim((string) ($row['remark'] ?? $row['note'] ?? ''));
                if ($remark !== '') {
                    $item['remark'] = $remark;
                }
                $defaultValue = trim((string) ($row['default_value'] ?? $row['defaultValue'] ?? ''));
                if ($defaultValue !== '') {
                    $item['default_value'] = $defaultValue;
                } elseif ($kind === 'formula' && $type === 'string' && $this->isPlainTextLiteral($expr)) {
                    $item['default_value'] = $expr;
                }
                $formulas[] = $item;
            }
        }

        $filters = $this->normalizeFilters(
            $config['filters'] ?? null,
            $config['filter_conditions_json'] ?? $config['filterConditions'] ?? null,
        );

        $norm = [
            'selected_fields' => $selected,
            'formula_fields' => $formulas,
            'filters' => $filters,
        ];

        return $this->applyDefaultSortOrders($norm);
    }

    /**
     * @param  mixed  $raw
     */
    private static function readSortOrder(mixed $raw, int $fallback): int
    {
        if (is_int($raw) || is_float($raw)) {
            return (int) $raw;
        }
        if (is_string($raw) && trim($raw) !== '' && is_numeric($raw)) {
            return (int) $raw;
        }

        return $fallback;
    }

    /**
     * @param  array{selected_fields: list<array<string, mixed>>, formula_fields: list<array<string, mixed>>, filters: array<string, mixed>}  $norm
     * @return array{selected_fields: list<array<string, mixed>>, formula_fields: list<array<string, mixed>>, filters: array<string, mixed>}
     */
    public function applyDefaultSortOrders(array $norm): array
    {
        $n = count($norm['selected_fields']);
        foreach ($norm['selected_fields'] as $i => $f) {
            if (! isset($f['sort_order']) || $f['sort_order'] === '' || $f['sort_order'] === null) {
                $norm['selected_fields'][$i]['sort_order'] = $i;
            } else {
                $norm['selected_fields'][$i]['sort_order'] = (int) $f['sort_order'];
            }
        }
        foreach ($norm['formula_fields'] as $i => $ff) {
            if (! isset($ff['sort_order']) || $ff['sort_order'] === '' || $ff['sort_order'] === null) {
                $norm['formula_fields'][$i]['sort_order'] = $n + $i;
            } else {
                $norm['formula_fields'][$i]['sort_order'] = (int) $ff['sort_order'];
            }
        }

        return $norm;
    }

    /**
     * @param  array{selected_fields: list<array<string, mixed>>, formula_fields: list<array<string, mixed>>, filters?: array<string, mixed>}  $norm
     * @return list<array{kind: string, field: array<string, mixed>}>
     */
    public function orderedItems(array $norm): array
    {
        $norm = $this->applyDefaultSortOrders($norm);
        $items = [];
        foreach ($norm['selected_fields'] as $i => $f) {
            $items[] = [
                'kind' => 'source',
                'field' => $f,
                'order' => (int) ($f['sort_order'] ?? $i),
                'tie' => $i,
            ];
        }
        foreach ($norm['formula_fields'] as $i => $ff) {
            $items[] = [
                'kind' => 'formula',
                'field' => $ff,
                'order' => (int) ($ff['sort_order'] ?? (count($norm['selected_fields']) + $i)),
                'tie' => 10000 + $i,
            ];
        }
        usort($items, static fn ($a, $b) => $a['order'] <=> $b['order'] ?: $a['tie'] <=> $b['tie']);

        return array_map(static fn ($it) => ['kind' => $it['kind'], 'field' => $it['field']], $items);
    }

    /**
     * @param  array{selected_fields: list<array<string, mixed>>, formula_fields: list<array<string, mixed>>, filters?: array<string, mixed>}  $norm
     * @return list<array{kind: string, field: array<string, mixed>}>
     */
    public function orderedOutputItems(array $norm): array
    {
        $out = [];
        foreach ($this->orderedItems($norm) as $it) {
            if ($it['kind'] === 'source' && ($it['field']['enabled'] ?? true) !== true) {
                continue;
            }
            $out[] = $it;
        }

        return $out;
    }

    /**
     * @param  mixed  $filters
     * @param  mixed  $legacy
     * @return array{logic: string, children: list<array<string, mixed>>}
     */
    private function normalizeFilters(mixed $filters, mixed $legacy): array
    {
        $src = is_array($filters) && $filters !== [] ? $filters : (is_array($legacy) ? $legacy : []);
        $logic = strtoupper(trim((string) ($src['logic'] ?? 'AND')));
        if ($logic !== 'OR') {
            $logic = 'AND';
        }
        if (isset($src['children']) && is_array($src['children'])) {
            return [
                'logic' => $logic,
                'children' => $this->normalizeFilterChildren($src['children']),
            ];
        }
        $conds = [];
        $rawConds = $src['conditions'] ?? $src['condition_list'] ?? [];
        if (is_array($rawConds)) {
            foreach ($rawConds as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $field = trim((string) ($row['field'] ?? $row['column'] ?? ''));
                $op = trim((string) ($row['operator'] ?? $row['op'] ?? ''));
                $value = $row['value'] ?? '';
                if ($field === '' || $op === '') {
                    continue;
                }
                if (! is_string($value)) {
                    $value = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
                }
                $conds[] = [
                    'type' => 'condition',
                    'field' => $field,
                    'operator' => $op,
                    'value' => (string) $value,
                ];
            }
        }

        return ['logic' => $logic, 'children' => $conds];
    }

    /**
     * @param  list<mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private function normalizeFilterChildren(array $raw): array
    {
        $out = [];
        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }
            $t = strtolower(trim((string) ($row['type'] ?? 'condition')));
            if ($t === 'group') {
                $gLogic = strtoupper(trim((string) ($row['logic'] ?? 'AND')));
                if ($gLogic !== 'OR') {
                    $gLogic = 'AND';
                }
                $nested = $row['children'] ?? [];
                $out[] = [
                    'type' => 'group',
                    'logic' => $gLogic,
                    'children' => $this->normalizeFilterChildren(is_array($nested) ? $nested : []),
                ];
            } else {
                $field = trim((string) ($row['field'] ?? $row['column'] ?? ''));
                $op = trim((string) ($row['operator'] ?? $row['op'] ?? ''));
                $value = $row['value'] ?? '';
                if (! is_string($value)) {
                    $value = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
                }
                $out[] = [
                    'type' => 'condition',
                    'field' => $field,
                    'operator' => $op,
                    'value' => (string) $value,
                ];
            }
        }

        return $out;
    }

    /**
     * 是否视为「未配置清洗」：直接透传上游形状（兼容旧画布仅有 filter 节点占位的情况）。
     *
     * @param  array{
     *     selected_fields: list<array<string, mixed>>,
     *     formula_fields: list<array<string, mixed>>,
     *     filters: array{logic: string, children: list<array<string, mixed>>}
     * }  $norm
     */
    public function isPassthrough(array $norm): bool
    {
        if ($norm['formula_fields'] !== []) {
            return false;
        }
        if (CleanFilterTree::hasEffectiveFilter($norm['filters'] ?? [])) {
            return false;
        }
        if ($norm['selected_fields'] === []) {
            return true;
        }
        foreach ($norm['selected_fields'] as $f) {
            if (($f['enabled'] ?? true) !== true) {
                return false;
            }
            $name = (string) ($f['name'] ?? '');
            $src = (string) ($f['source_column'] ?? '');
            $type = strtolower((string) ($f['type'] ?? 'string'));
            if ($type !== 'string') {
                return false;
            }
            if ($name !== $src) {
                return false;
            }
        }

        return true;
    }

    private function isPlainTextLiteral(string $expr): bool
    {
        $t = trim($expr);
        if ($t === '') {
            return false;
        }
        $q = $t[0];
        if (($q === "'" || $q === '"') && strlen($t) >= 2 && str_ends_with($t, $q)) {
            return true;
        }
        if (preg_match('/\[[^\]]+\]/', $t)) {
            return false;
        }
        if (preg_match('/[A-Za-z_\x{4e00}-\x{9fff}][\w\x{4e00}-\x{9fff}]*\s*\(/u', $t)) {
            return false;
        }
        if (preg_match('/^[\d.+\-*\/()\s]+$/', $t)) {
            return false;
        }

        return true;
    }
}
