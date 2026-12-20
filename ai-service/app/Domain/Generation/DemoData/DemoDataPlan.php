<?php

namespace App\Domain\Generation\DemoData;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 演示数据的「填表顺序表」。
 *
 * 蓝图里的表单靠 select_data 互相引用：订单选客户、工单选物料。要让关联字段
 * 真的指向一条存在的数据，就必须先填被引用的那张表。这里按引用关系做拓扑排序，
 * 基础资料自然排在单据前面；成环的（A 选 B、B 又选 A）打断最后一条边，那个字段
 * 在填数时留空 —— 比死锁在那里什么都不填强。
 *
 * 字段描述顺便精简成模型和网关都好读的样子：只留 code / label / type 和真正影响
 * 取值的那几项设置（选项、精度、日期格式、关联目标、子表列）。
 */
final class DemoDataPlan
{
    /** 这些类型由网关用企业真实数据填，或者根本不该有值；不交给模型编 */
    public const GATEWAY_FILLED = ['member_picker', 'member_multi', 'department_picker', 'department_multi'];

    public const SKIPPED = ['serial_number', 'attachment', 'image_upload', 'divider', 'tabs', 'rich_text', 'query'];

    /** @return array<string, mixed> */
    public static function build(Blueprint $blueprint): array
    {
        $forms = [];
        $reportFields = self::reportFields($blueprint);

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $fields = $blueprint->fields($key);

            if ($fields === []) {
                continue;
            }

            $forms[$key] = self::describeForm($column, $fields, $blueprint);
            // W2：报表、预警要用到的字段，演示数据在这些字段上要有像样的分布（DemoDataShaper）
            $forms[$key]['report_fields'] = $reportFields[$key] ?? [];
        }

        [$ordered, $broken, $forms] = self::topoSort($forms);

        return [
            'app' => [
                'name' => $blueprint->appName(),
                'domain' => $blueprint->domain(),
                'description' => (string) $blueprint->get('app.description', ''),
            ],
            'forms' => array_values(array_map(fn (string $key): array => $forms[$key], $ordered)),
            // 被打断的边：formKey → 留空的关联字段 code
            'broken_edges' => $broken,
        ];
    }

    /**
     * @param  array<string, mixed>  $column
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function describeForm(array $column, array $fields, Blueprint $blueprint): array
    {
        $byId = [];

        foreach ($fields as $field) {
            if (is_array($field) && isset($field['id'])) {
                $byId[(string) $field['id']] = $field;
            }
        }

        $root = [];
        $subforms = [];
        $parents = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $type = (string) ($field['type'] ?? '');
            $parentId = (string) ($field['parentId'] ?? '');

            if ($type === 'subform') {
                $subforms[(string) $field['id']] = [
                    'id' => (string) $field['id'],
                    'code' => (string) ($field['code'] ?? ''),
                    'label' => (string) ($field['label'] ?? ''),
                    'fields' => [],
                ];

                continue;
            }

            $spec = self::describeField($field, $blueprint);

            if ($spec === null) {
                continue;
            }

            if (isset($spec['target_form_key'])) {
                $parents[] = $spec['target_form_key'];
            }

            if ($parentId !== '' && isset($byId[$parentId]) && ($byId[$parentId]['type'] ?? '') === 'subform') {
                $subforms[$parentId] ??= [
                    'id' => $parentId,
                    'code' => (string) ($byId[$parentId]['code'] ?? ''),
                    'label' => (string) ($byId[$parentId]['label'] ?? ''),
                    'fields' => [],
                ];
                $subforms[$parentId]['fields'][] = $spec;
            } else {
                $root[] = $spec;
            }
        }

        // 没有子字段的子表无法填行，不进计划
        $subforms = array_values(array_filter($subforms, fn (array $s): bool => $s['fields'] !== []));

        return [
            'key' => (string) $column['key'],
            'name' => (string) ($column['name'] ?? ''),
            'node_type' => (string) ($column['node_type'] ?? 'form'),
            'purpose' => (string) ($column['purpose'] ?? $column['description'] ?? ''),
            'fields' => $root,
            'subforms' => $subforms,
            'parents' => array_values(array_unique(array_filter($parents, fn (string $k): bool => $k !== (string) $column['key']))),
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>|null
     */
    private static function describeField(array $field, Blueprint $blueprint): ?array
    {
        $type = (string) ($field['type'] ?? '');
        $code = (string) ($field['code'] ?? '');

        if ($code === '' || in_array($type, self::SKIPPED, true)) {
            return null;
        }

        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

        $spec = [
            'id' => (string) ($field['id'] ?? ''),
            'code' => $code,
            'label' => (string) ($field['label'] ?? $code),
            'type' => $type,
            'required' => (bool) ($field['required'] ?? false),
        ];

        $description = trim((string) ($field['description'] ?? ''));

        if ($description !== '') {
            $spec['description'] = $description;
        }

        if (in_array($type, ['select', 'multi_select', 'radio', 'checkbox'], true)) {
            $spec['options'] = array_values(array_filter(array_map(
                fn ($o): string => is_array($o) ? trim((string) ($o['label'] ?? '')) : (is_string($o) ? trim($o) : ''),
                is_array($settings['options'] ?? null) ? $settings['options'] : [],
            ), fn (string $l): bool => $l !== ''));
        }

        if ($type === 'number') {
            $spec['precision'] = (int) ($settings['precision'] ?? 0);
            $spec['percent'] = ($settings['numberFormat'] ?? '') === 'percent';
        }

        if ($type === 'date_time') {
            $spec['format'] = (string) ($settings['format'] ?? 'YYYY-MM-DD');
        }

        if ($type === 'input_text') {
            $spec['max_length'] = (int) ($settings['maxLength'] ?? 50);
        }

        if ($type === 'select_data') {
            $target = (string) ($settings['__targetFormKey'] ?? '');

            if ($target === '' || ! $blueprint->isFormColumn($target)) {
                // 没有目标表单的关联字段填不了，留空
                return null;
            }

            $spec['target_form_key'] = $target;
            $spec['target_form_name'] = (string) ($blueprint->findColumn($target)['name'] ?? $target);
            $spec['display_fields'] = array_values(array_filter(array_map(
                fn ($v): string => is_string($v) ? trim($v) : '',
                is_array($settings['selectedDisplayFields'] ?? null) ? $settings['selectedDisplayFields'] : [],
            ), fn (string $v): bool => $v !== ''));
        }

        return $spec;
    }

    /**
     * Kahn 拓扑排序；剩下的环逐个打断「入度最小者」的一条引用边。
     *
     * @param  array<string, array<string, mixed>>  $forms
     * @return array{0: array<int, string>, 1: array<string, array<int, string>>, 2: array<string, array<string, mixed>>}
     */
    private static function topoSort(array $forms): array
    {
        $remaining = array_keys($forms);
        $ordered = [];
        $broken = [];
        $deps = [];

        foreach ($forms as $key => $form) {
            $deps[$key] = array_values(array_filter(
                $form['parents'],
                fn (string $p): bool => isset($forms[$p]),
            ));
        }

        while ($remaining !== []) {
            $ready = array_values(array_filter(
                $remaining,
                fn (string $key): bool => array_diff($deps[$key], $ordered) === [],
            ));

            if ($ready === []) {
                // 成环：挑一个未满足依赖最少的，砍掉它对环内表单的引用
                usort($remaining, fn (string $a, string $b): int => count(array_diff($deps[$a], $ordered)) <=> count(array_diff($deps[$b], $ordered)));
                $victim = $remaining[0];
                $unmet = array_values(array_diff($deps[$victim], $ordered));

                foreach ($forms[$victim]['fields'] as $index => $field) {
                    if (in_array($field['target_form_key'] ?? '', $unmet, true)) {
                        $broken[$victim][] = $field['code'];
                        unset($forms[$victim]['fields'][$index]['target_form_key']);
                        $forms[$victim]['fields'][$index]['deferred'] = true;
                    }
                }

                foreach ($forms[$victim]['subforms'] as $si => $subform) {
                    foreach ($subform['fields'] as $fi => $field) {
                        if (in_array($field['target_form_key'] ?? '', $unmet, true)) {
                            $broken[$victim][] = $field['code'];
                            unset($forms[$victim]['subforms'][$si]['fields'][$fi]['target_form_key']);
                            $forms[$victim]['subforms'][$si]['fields'][$fi]['deferred'] = true;
                        }
                    }
                }

                $forms[$victim]['fields'] = array_values($forms[$victim]['fields']);
                $deps[$victim] = array_values(array_diff($deps[$victim], $unmet));
                $ready = [$victim];
            }

            foreach ($ready as $key) {
                $ordered[] = $key;
            }

            $remaining = array_values(array_diff($remaining, $ready));
        }

        // 把被打断的字段也从 parents 里摘掉，网关就不会去找不存在的父行
        foreach ($broken as $key => $codes) {
            $forms[$key]['parents'] = $deps[$key];
        }

        return [$ordered, $broken, $forms];
    }

    /**
     * W2：每张表单上被统计报表 / 预警用到的字段 code（槽位对上的那些）。
     *
     * @return array<string, list<string>> formKey => codes
     */
    public static function reportFields(Blueprint $blueprint): array
    {
        $out = [];

        foreach ($blueprint->dataFlows() as $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');

            foreach (is_array($flow['slots'] ?? null) ? $flow['slots'] : [] as $slot) {
                $code = is_array($slot) ? (string) ($slot['code'] ?? '') : '';

                if ($key !== '' && $code !== '') {
                    $out[$key][$code] = true;
                }
            }
        }

        // 复测 F11（会话 77）：看板组件直接用到的项（分组、筛选、时间）也算——「整改状态 = 已完成」的指标，演示数据里得有已完成的
        foreach ($blueprint->dashboards() as $board) {
            foreach ((array) ($board['widgets'] ?? []) as $w) {
                $key = is_array($w) ? (string) ($w['column_key'] ?? '') : '';
                if ($key === '') {
                    continue;
                }
                $codes = [(string) ($w['dimension']['code'] ?? ''), (string) ($w['time_range']['code'] ?? '')];
                foreach ((array) ($w['filters'] ?? []) as $f) {
                    $codes[] = is_array($f) ? (string) ($f['code'] ?? '') : '';
                }
                foreach (array_filter($codes) as $code) {
                    $out[$key][$code] = true;
                }
            }
        }

        return array_map(static fn (array $codes): array => array_keys($codes), $out);
    }
}
