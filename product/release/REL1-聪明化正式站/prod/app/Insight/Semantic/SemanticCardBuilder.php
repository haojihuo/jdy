<?php

namespace App\Insight\Semantic;

/**
 * 把一张表单的设计器 fieldSchema 翻成「语义卡」。
 *
 * 语义卡回答的是问数 Agent 在选表选字段时要问的那几个问题：
 *  - 这张表是干什么的（name / purpose）
 *  - 哪个字段是业务日期（business_date_field）——「今天」「本周」按它筛
 *  - 哪些字段能 sum / avg（metrics），哪些能分组（dimensions），各自的选项值是什么
 *  - 哪些字段指向别的表（relations），子表里有什么（subforms）
 *
 * 全部按字段类型和名字确定性推导，不调模型；模型补充的用途 / 同义词由 SemanticEnricher 叠在上面。
 *
 * card 结构：
 * {
 *   "form_key": "frm_daily_report", "name": "生产日报", "node_type": "form", "purpose": "…",
 *   "business_date_field": "report_date",
 *   "fields": [ { "code","label","type","role","options"?,"format"?,"unit"?,"target_form_key"?,"parent"? } ],
 *   "metrics": ["qualified_qty", …], "dimensions": ["line", …], "date_fields": ["report_date"],
 *   "relations": [ { "field": "work_order", "target_form_key": "frm_work_order" } ],
 *   "subforms": [ { "code": "items", "label": "明细", "children": ["sku", "qty"] } ],
 *   "synonyms": [], "caveats": ["统计默认排除草稿"]
 * }
 */
final class SemanticCardBuilder
{
    public const ROLE_METRIC = 'metric';

    public const ROLE_DIMENSION = 'dimension';

    public const ROLE_DATE = 'date';

    public const ROLE_DATE_RANGE = 'date_range';

    public const ROLE_IDENTIFIER = 'identifier';

    public const ROLE_TEXT = 'text';

    public const ROLE_PERSON = 'person';

    public const ROLE_DEPARTMENT = 'department';

    public const ROLE_RELATION = 'relation';

    public const ROLE_SUBFORM = 'subform';

    public const ROLE_ATTACHMENT = 'attachment';

    /** 没有任何数据价值的控件：分割线、标签页、查询控件 */
    private const LAYOUT_TYPES = ['divider', 'tabs', 'query', 'description', 'grid'];

    /** 业务日期字段名里常见的词：命中的优先当「业务日期」 */
    private const DATE_HINTS = ['日期', '时间', '日', 'date', 'time', '报工', '发生', '提交', '申请', '下单', '登记', '检查', '巡检', '入库', '出库', '生产', '签订'];

    /**
     * @param  array<string, mixed>  $column  蓝图栏目（key / name / node_type / description）或自己拼的 ['key'=>…,'name'=>…]
     * @param  array<int, array<string, mixed>>  $fieldSchema  设计器扁平字段
     * @param  array<string, string>  $targetKeyByColumnId  select_data 的 sourceColumnId → 目标表单 key（没有就传空）
     * @return array<string, mixed>
     */
    public function build(array $column, array $fieldSchema, array $targetKeyByColumnId = []): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field) && isset($field['id'])) {
                $byId[(string) $field['id']] = $field;
            }
        }

        $fields = [];
        $metrics = [];
        $dimensions = [];
        $dateFields = [];
        $relations = [];
        $subforms = [];

        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }

            $type = (string) ($field['type'] ?? '');
            $code = trim((string) ($field['code'] ?? ''));

            if ($code === '' || in_array($type, self::LAYOUT_TYPES, true)) {
                continue;
            }

            if (($field['visible'] ?? true) === false && $type !== 'subform') {
                // 隐藏字段多半是公式中间量，仍可查询，但不参与推荐
            }

            $parentId = $field['parentId'] ?? null;
            $parent = null;
            if ($parentId !== null && isset($byId[(string) $parentId])) {
                $parent = trim((string) ($byId[(string) $parentId]['code'] ?? '')) ?: null;
            }

            $label = trim((string) ($field['label'] ?? '')) ?: $code;
            $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            $role = $this->roleFor($type);

            $entry = [
                'code' => $code,
                'label' => $label,
                'type' => $type,
                'role' => $role,
            ];

            if ($parent !== null) {
                $entry['parent'] = $parent;
            }

            if ($field['required'] ?? false) {
                $entry['required'] = true;
            }

            $description = trim((string) ($field['description'] ?? ''));
            if ($description !== '') {
                $entry['description'] = mb_substr($description, 0, 120);
            }

            if (in_array($type, ['select', 'radio', 'checkbox', 'multi_select'], true)) {
                $options = $this->optionLabels($settings['options'] ?? null);
                if ($options !== []) {
                    $entry['options'] = $options;
                }
                $entry['multiple'] = in_array($type, ['checkbox', 'multi_select'], true);
            }

            if ($type === 'number') {
                if (($settings['numberFormat'] ?? '') === 'percent') {
                    $entry['unit'] = '%';
                } elseif (! empty($settings['showThousandsSeparator']) && (int) ($settings['precision'] ?? 0) === 2) {
                    $entry['unit'] = '元';
                }
                $unitHint = $this->unitFromLabel($label);
                if ($unitHint !== null && ! isset($entry['unit'])) {
                    $entry['unit'] = $unitHint;
                }
                if (isset($settings['formula']) && is_string($settings['formula']) && $settings['formula'] !== '') {
                    $entry['formula'] = $settings['formula'];
                }
            }

            if ($type === 'date_time') {
                $entry['format'] = (string) ($settings['format'] ?? 'YYYY-MM-DD');
            }

            if ($type === 'select_data') {
                $target = $this->relationTarget($settings, $targetKeyByColumnId);
                if ($target !== null) {
                    $entry['target_form_key'] = $target;
                    $relations[] = ['field' => $code, 'label' => $label, 'target_form_key' => $target];
                }
                $display = $settings['selectedDisplayFields'] ?? null;
                if (is_array($display) && $display !== []) {
                    $entry['display_fields'] = array_values(array_filter(array_map('strval', $display)));
                }
            }

            $fields[] = $entry;

            // 子表里的字段不能直接当顶层维度 / 度量：聚合接口要带 subform_specs 展开，第一期先只读顶层
            if ($parent !== null) {
                continue;
            }

            match ($role) {
                self::ROLE_METRIC => $metrics[] = $code,
                self::ROLE_DIMENSION, self::ROLE_PERSON, self::ROLE_DEPARTMENT, self::ROLE_RELATION => $dimensions[] = $code,
                self::ROLE_DATE => $dateFields[] = $code,
                default => null,
            };
        }

        foreach ($fields as $entry) {
            if ($entry['role'] === self::ROLE_SUBFORM) {
                $children = [];
                foreach ($fields as $child) {
                    if (($child['parent'] ?? null) === $entry['code']) {
                        $children[] = $child['code'];
                    }
                }
                $subforms[] = ['code' => $entry['code'], 'label' => $entry['label'], 'children' => $children];
            }
        }

        $businessDate = $this->pickBusinessDate($fields);

        $caveats = ['统计默认只算已提交数据（排除草稿）；用户明确要看草稿时再带 exclude_drafts=false。'];
        if ($businessDate === null) {
            $caveats[] = '这张表没有日期字段，无法按时间筛选；涉及「今天 / 本周」的问题只能回答累计值并说明。';
        }
        if ($subforms !== []) {
            $caveats[] = '子表字段（'.implode('、', array_map(static fn (array $s): string => $s['label'], $subforms)).'）第一期不参与聚合，只能通过 query_rows 看明细。';
        }

        return [
            'form_key' => (string) ($column['key'] ?? ''),
            'name' => (string) ($column['name'] ?? '未命名表单'),
            'node_type' => (string) ($column['node_type'] ?? 'form'),
            'purpose' => trim((string) ($column['description'] ?? '')),
            'business_date_field' => $businessDate,
            'fields' => $fields,
            'metrics' => $metrics,
            'dimensions' => $dimensions,
            'date_fields' => $dateFields,
            'relations' => $relations,
            'subforms' => $subforms,
            'synonyms' => [],
            'caveats' => $caveats,
        ];
    }

    /**
     * 变更指纹：字段 code / type / label 任一变化都算结构变了，用来判断卡片是否过期。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     */
    public static function fingerprint(array $fieldSchema): string
    {
        $parts = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $parts[] = implode('|', [
                (string) ($field['code'] ?? ''),
                (string) ($field['type'] ?? ''),
                (string) ($field['label'] ?? ''),
                (string) ($field['parentId'] ?? ''),
            ]);
        }
        sort($parts);

        return sha1(implode("\n", $parts));
    }

    private function roleFor(string $type): string
    {
        return match ($type) {
            'number' => self::ROLE_METRIC,
            'date_time' => self::ROLE_DATE,
            'date_range' => self::ROLE_DATE_RANGE,
            'select', 'radio', 'checkbox', 'multi_select' => self::ROLE_DIMENSION,
            'member_picker', 'member_multi' => self::ROLE_PERSON,
            'department_picker', 'department_multi' => self::ROLE_DEPARTMENT,
            'select_data' => self::ROLE_RELATION,
            'subform' => self::ROLE_SUBFORM,
            'attachment', 'image_upload' => self::ROLE_ATTACHMENT,
            'input_text', 'serial_number' => self::ROLE_IDENTIFIER,
            default => self::ROLE_TEXT,
        };
    }

    /** @return list<string> */
    private function optionLabels(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $labels = [];
        foreach ($options as $option) {
            if (is_array($option)) {
                $label = trim((string) ($option['label'] ?? $option['value'] ?? ''));
            } else {
                $label = trim((string) $option);
            }
            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        return array_slice($labels, 0, 60);
    }

    private function unitFromLabel(string $label): ?string
    {
        if (preg_match('/[（(]\s*([^（）()]{1,6})\s*[)）]\s*$/u', $label, $m) === 1) {
            return $m[1];
        }

        foreach (['金额' => '元', '单价' => '元', '费用' => '元', '成本' => '元', '收入' => '元', '产值' => '元', '件数' => '件', '数量' => null, '时长' => '分钟', '工时' => '小时', '重量' => 'kg', '率' => '%'] as $hint => $unit) {
            if ($unit !== null && str_contains($label, $hint)) {
                return $unit;
            }
        }

        return null;
    }

    /** @param  array<string, string>  $targetKeyByColumnId */
    private function relationTarget(array $settings, array $targetKeyByColumnId): ?string
    {
        $key = $settings['__targetFormKey'] ?? null;
        if (is_string($key) && $key !== '') {
            return $key;
        }

        $columnId = $settings['sourceColumnId'] ?? null;
        if ($columnId !== null && isset($targetKeyByColumnId[(string) $columnId])) {
            return $targetKeyByColumnId[(string) $columnId];
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $fields */
    private function pickBusinessDate(array $fields): ?string
    {
        $candidates = array_values(array_filter(
            $fields,
            static fn (array $f): bool => $f['role'] === self::ROLE_DATE && ! isset($f['parent']),
        ));

        if ($candidates === []) {
            return null;
        }

        // 名字里带业务动作的日期优先（报工日期 > 创建时间）；都没有就取第一个
        foreach (self::DATE_HINTS as $hint) {
            foreach ($candidates as $field) {
                if (mb_stripos($field['label'], $hint) !== false) {
                    return $field['code'];
                }
            }
        }

        return $candidates[0]['code'];
    }
}
