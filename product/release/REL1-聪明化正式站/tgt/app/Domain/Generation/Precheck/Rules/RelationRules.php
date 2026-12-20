<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 跨表单关联规则。
 *
 * 关联是整份蓝图里最容易在导入后才暴露问题的地方：数据源指向一张不存在的表单、
 * 回填规则的两端指向已经被删掉的字段 —— 这些在设计器里都只表现为「点开下拉框是空的」。
 */
class RelationRules implements PrecheckRule
{
    public function category(): string
    {
        return PrecheckIssue::CATEGORY_RELATION;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $formKeys = array_column($blueprint->formColumns(), 'name', 'key');
        $fieldsByForm = [];

        foreach (array_keys($formKeys) as $columnKey) {
            $fieldsByForm[$columnKey] = array_column($blueprint->fields((string) $columnKey), null, 'id');
        }

        $count = 0;
        $unmapped = $this->unmapped($blueprint);

        foreach ($blueprint->formColumns() as $column) {
            $columnKey = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $columnKey);

            foreach ($blueprint->fields($columnKey) as $field) {
                if (($field['type'] ?? '') !== 'select_data') {
                    continue;
                }

                $count++;
                $this->checkField($columnKey, $formName, $field, $formKeys, $fieldsByForm, $report);
                $this->checkUnmapped($columnKey, $formName, $field, $unmapped, $fieldsByForm, $report);
            }
        }

        $report->stat('relations', $count);
    }

    /**
     * F4（HK4 N5）：关联阶段对不上、没能配成「选了带出」的那几项（relation_notes 里的 relation.mapping_unresolved）。
     * 原来只记在关联阶段的备注里，客户看不到，发布后才发现选了设备什么都带不出。
     *
     * @return array<string, list<string>>  「表单 key|关联字段名」=> 带不出的本表字段名
     */
    private function unmapped(Blueprint $blueprint): array
    {
        $out = [];

        foreach ((array) ($blueprint->get('relation_notes') ?? []) as $note) {
            if (! is_array($note) || ($note['code'] ?? '') !== 'relation.mapping_unresolved') {
                continue;
            }
            if (preg_match('/^forms\.([^.]+)\.fieldSchema\./', (string) ($note['path'] ?? ''), $p) !== 1
                || preg_match('/^关联字段「(.+?)」选了以后带不出「(.+?)」/u', (string) ($note['message'] ?? ''), $m) !== 1) {
                continue;
            }
            $out[$p[1].'|'.$m[1]][] = $m[2];
        }

        return $out;
    }

    private function checkUnmapped(string $columnKey, string $formName, array $field, array $unmapped, array $fieldsByForm, PrecheckReport $report): void
    {
        $label = (string) ($field['label'] ?? '');
        $missing = $unmapped[$columnKey.'|'.$label] ?? [];
        if ($missing === []) {
            return;
        }

        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $mapped = array_map(static fn ($r): string => (string) ($r['targetFieldLabel'] ?? ''), is_array($settings['mappingRules'] ?? null) ? $settings['mappingRules'] : []);
        $ownLabels = array_map(static fn ($f): string => (string) ($f['label'] ?? ''), $fieldsByForm[$columnKey] ?? []);
        // 后来补上了带出规则、或那个字段已经删了的，不再提
        $still = array_values(array_unique(array_filter($missing, static fn (string $n): bool => in_array($n, $ownLabels, true) && ! in_array($n, $mapped, true))));
        if ($still === []) {
            return;
        }

        $report->add(PrecheckIssue::warning(
            $this->category(),
            'relation.mapping_unresolved',
            "表单「{$formName}」的「{$label}」选了以后带不出：".implode('、', array_map(static fn (string $n): string => '「'.$n.'」', $still)).'（对方表单里没有对应的字段）。',
            '这几项先手填；要自动带出，就在对方表单里加上对应字段，或在表单设计器里给这个关联字段补上带出规则。',
            PrecheckIssue::locator('relations', [
                'column_key' => $columnKey,
                'field_id' => (string) ($field['id'] ?? ''),
                'field_code' => (string) ($field['code'] ?? ''),
            ]),
        ));
    }

    private function checkField(
        string $columnKey,
        string $formName,
        array $field,
        array $formKeys,
        array $fieldsByForm,
        PrecheckReport $report,
    ): void {
        $label = (string) ($field['label'] ?? '');
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $locator = PrecheckIssue::locator('relations', [
            'column_key' => $columnKey,
            'field_id' => (string) ($field['id'] ?? ''),
            'field_code' => (string) ($field['code'] ?? ''),
        ]);

        $targetKey = (string) ($settings['__targetFormKey'] ?? '');

        if ($targetKey === '') {
            // 关联阶段没解析出目标，导入后是一个点开没有数据源的下拉框
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'relation.no_target',
                "表单「{$formName}」的关联字段「{$label}」没有数据源表单。",
                '导入后在表单设计器里给它选一张数据源表单，或先删掉这个字段。',
                $locator,
            ));

            return;
        }

        if (! isset($formKeys[$targetKey])) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'relation.target_missing',
                "关联字段「{$label}」指向的表单 {$targetKey} 不在本次导入范围内。",
                '改成指向一张本次会导入的表单，或删掉这个字段。',
                $locator,
            ));

            return;
        }

        if ($targetKey === $columnKey) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'relation.self_reference',
                "关联字段「{$label}」指向自己所在的表单「{$formName}」。",
                '自关联通常是模型搞错了，确认这是上下级结构才保留。',
                $locator,
            ));
        }

        $this->checkDisplayFields($settings, $label, $targetKey, $formKeys, $fieldsByForm, $locator, $report);
        $this->checkMappingRules($settings, $label, $columnKey, $targetKey, $fieldsByForm, $locator, $report);
    }

    private function checkDisplayFields(
        array $settings,
        string $label,
        string $targetKey,
        array $formKeys,
        array $fieldsByForm,
        array $locator,
        PrecheckReport $report,
    ): void {
        $display = $settings['selectedDisplayFields'] ?? [];

        if (! is_array($display) || $display === []) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'relation.no_display_fields',
                "关联字段「{$label}」没有指定显示哪些列，选择数据时看不出选的是哪条。",
                '指定 1~3 个显示列，通常是名称和编号。',
                $locator,
            ));

            return;
        }

        $targetLabels = array_column($fieldsByForm[$targetKey] ?? [], 'label');

        foreach ($display as $name) {
            if (! in_array((string) $name, $targetLabels, true)) {
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'relation.display_field_missing',
                    "关联字段「{$label}」要显示「{$name}」，但表单「".($formKeys[$targetKey] ?? $targetKey).'」里没有这个字段。',
                    '改成目标表单里真实存在的字段。',
                    $locator,
                ));
            }
        }
    }

    private function checkMappingRules(
        array $settings,
        string $label,
        string $columnKey,
        string $targetKey,
        array $fieldsByForm,
        array $locator,
        PrecheckReport $report,
    ): void {
        $rules = $settings['mappingRules'] ?? [];

        if (! is_array($rules)) {
            return;
        }

        foreach ($rules as $rule) {
            $sourceId = (string) ($rule['sourceFieldId'] ?? '');
            $targetId = (string) ($rule['targetFieldId'] ?? '');

            // 回填规则两端都是字段 id：源在目标表单，目标在本表单
            if (! isset($fieldsByForm[$targetKey][$sourceId])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'relation.mapping_source_missing',
                    "关联字段「{$label}」的回填规则引用了目标表单里不存在的字段。",
                    '删掉这条回填规则，或改成目标表单里存在的字段。',
                    $locator,
                ));
            }

            if (! isset($fieldsByForm[$columnKey][$targetId])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'relation.mapping_target_missing',
                    "关联字段「{$label}」的回填规则要写入一个本表单不存在的字段。",
                    '删掉这条回填规则，或在本表单里补上这个字段。',
                    $locator,
                ));
            }
        }
    }
}
