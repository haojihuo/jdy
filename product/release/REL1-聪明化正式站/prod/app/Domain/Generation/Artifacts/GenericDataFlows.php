<?php

namespace App\Domain\Generation\Artifacts;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 通用模式（没挂专家）的数据流版式：照这套系统真实生成出来的表单现推（契约 17 · A6）。
 *
 * DataFlowCatalog 说得对：「按某个字段分组计数」放到所有行业都一样，没有行业口径的价值。
 * 但通用模式的门槛是「看板也要有」，空着就是一套没有驾驶舱的系统。所以退一步：
 * 每张有「分类 / 状态」下拉字段的业务表单出一条「按分类统计条数（有金额再加金额合计）」的报表流，
 * 槽位名用 PageBuilder 认的 category / amount，后面的驾驶舱、聚合页照常推导。
 *
 * 只在没有专家知识包时叠加（ArtifactsService::dataFlowCatalogFor）；有专家的照旧只用知识包里的行业版式。
 */
final class GenericDataFlows
{
    /** 最多推几条：驾驶舱上图表最多 4 张，再多也摆不下 */
    public const MAX_FLOWS = 4;

    private const DIMENSION_TYPES = ['select', 'radio'];

    private const DEPT_TYPES = ['department_picker'];

    private const ANCHOR_TYPES = ['serial_number', 'input_text'];

    /**
     * @return array<string, array<string, mixed>> code => 版式（与知识包 data_flows 同构）
     */
    public static function definitions(Blueprint $blueprint): array
    {
        $out = [];
        $columns = $blueprint->formColumns();
        // 流程表单（业务单据）排前面：老板关心的数大多在单据上
        usort($columns, static fn (array $a, array $b): int => ((($b['node_type'] ?? '') === 'flow_form') <=> (($a['node_type'] ?? '') === 'flow_form')));

        foreach ($columns as $i => $column) {
            if (count($out) >= self::MAX_FLOWS) {
                break;
            }
            $key = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $key);
            $top = array_values(array_filter($blueprint->fields($key), static fn (array $f): bool => ($f['parentId'] ?? null) === null && (string) ($f['code'] ?? '') !== ''));

            $dim = self::first($top, self::DIMENSION_TYPES) ?? self::first($top, self::DEPT_TYPES);
            $anchor = self::firstRequired($top, self::ANCHOR_TYPES) ?? self::first($top, self::ANCHOR_TYPES);
            if ($key === '' || $dim === null || $anchor === null || $dim['code'] === $anchor['code']) {
                continue;
            }
            $amount = self::first($top, ['number']);

            $dimName = self::name($dim, '分类');
            $anchorName = self::name($anchor, '编号', [$dimName]);
            $slots = [
                'no' => ['code' => $anchor['code'], 'label' => (string) ($anchor['label'] ?? $anchorName), 'type' => 'string'],
                'category' => ['code' => $dim['code'], 'label' => (string) ($dim['label'] ?? $dimName), 'type' => 'string'],
            ];
            $keep = [['slot' => 'no', 'as' => $anchorName], ['slot' => 'category', 'as' => $dimName]];
            $metrics = [['func' => 'count', 'column' => $anchorName, 'type' => 'string', 'as' => '记录数']];
            if ($amount !== null) {
                $amountName = self::name($amount, '数值', [$dimName, $anchorName, '记录数']);
                $slots['amount'] = ['code' => $amount['code'], 'label' => (string) ($amount['label'] ?? $amountName), 'type' => 'number'];
                $keep[] = ['slot' => 'amount', 'as' => $amountName, 'type' => 'number'];
                $metrics[] = ['func' => 'sum', 'column' => $amountName, 'type' => 'number', 'as' => mb_substr($amountName, 0, 12).'合计'];
            }

            $code = 'generic_'.substr(sha1($key), 0, 10);
            $name = mb_substr($formName, 0, 12).'统计';
            $out[$code] = [
                'code' => $code,
                'name' => $name,
                'kind' => 'report',
                'priority' => 500 + $i,
                'schedule' => 'daily_1',
                'description' => "按「{$dimName}」统计《{$formName}》的记录数".($amount !== null ? '与'.self::name($amount, '数值').'合计' : '').'（通用模式自动推导）。',
                'source' => ['form_key' => $key, 'form_name' => $formName, 'slots' => $slots],
                'steps' => [
                    ['type' => 'clean', 'name' => '列设置', 'keep' => $keep, 'formulas' => []],
                    ['type' => 'aggregate', 'name' => '分组', 'group' => [['column' => $dimName, 'type' => 'string']], 'metrics' => $metrics],
                ],
                'output' => ['name' => '输出', 'dataset_name' => $name],
            ];
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $fields */
    private static function first(array $fields, array $types): ?array
    {
        foreach ($fields as $f) {
            if (in_array((string) ($f['type'] ?? ''), $types, true)) {
                return $f;
            }
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $fields */
    private static function firstRequired(array $fields, array $types): ?array
    {
        foreach ($fields as $f) {
            if (($f['required'] ?? false) && in_array((string) ($f['type'] ?? ''), $types, true)) {
                return $f;
            }
        }

        return null;
    }

    /** 业务列名：字段名去掉标点，和已用的名字撞了就换兜底名 */
    private static function name(array $field, string $fallback, array $taken = []): string
    {
        $name = trim((string) preg_replace('/[\s\p{P}]+/u', '', (string) ($field['label'] ?? '')));
        $name = $name === '' ? $fallback : mb_substr($name, 0, 20);

        return in_array($name, $taken, true) ? $fallback.'_'.substr(sha1((string) ($field['code'] ?? '')), 0, 4) : $name;
    }
}
