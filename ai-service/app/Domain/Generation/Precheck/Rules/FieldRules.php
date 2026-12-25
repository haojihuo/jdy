<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 字段规则。
 *
 * 重点查两样东西：一是平台会拒收的（类型不存在、code 重复、子表嵌子表），
 * 二是能导进去但没法用的（选项字段没有选项、整张表单没有必填、order 不连续）。
 */
class FieldRules implements PrecheckRule
{
    private const MIN_FIELDS = 3;

    private const SOFT_MAX_FIELDS = 50;

    /** 平台字段 code 上限 */
    private const MAX_CODE_LENGTH = 48;

    private const MAX_LABEL_LENGTH = 30;

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_FIELD;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $totalFields = 0;

        foreach ($blueprint->formColumns() as $column) {
            $columnKey = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $columnKey);
            $fields = $blueprint->fields($columnKey);
            $totalFields += count($fields);

            if ($fields === []) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'field.form_empty',
                    "表单「{$formName}」没有任何字段，导入后是个打不开的空表单。",
                    '回到字段阶段重新生成这张表单，或手工补充字段。',
                    PrecheckIssue::locator('fields', ['column_key' => $columnKey]),
                ));

                continue;
            }

            $this->checkForm($columnKey, $formName, $fields, $report);
        }

        $report->stat('fields', $totalFields);
    }

    /** @param array<int, array> $fields */
    private function checkForm(string $columnKey, string $formName, array $fields, PrecheckReport $report): void
    {
        $byId = array_column($fields, null, 'id');
        $codes = [];
        $labels = [];
        $orders = [];
        $dataBearing = 0;
        $required = 0;

        foreach ($fields as $index => $field) {
            $code = (string) ($field['code'] ?? '');
            $label = (string) ($field['label'] ?? '');
            $type = (string) ($field['type'] ?? '');
            $locator = PrecheckIssue::locator('fields', [
                'column_key' => $columnKey,
                'field_id' => (string) ($field['id'] ?? ''),
                'field_code' => $code,
            ]);

            if (! FieldTypeVocabulary::isValid($type)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'field.type_invalid',
                    "表单「{$formName}」的字段「{$label}」用了不存在的类型 {$type}。",
                    '改成平台支持的字段类型。',
                    $locator,
                ));

                continue;
            }

            if (FieldTypeVocabulary::isDataBearing($type)) {
                $dataBearing++;
            }

            if (($field['required'] ?? false) === true) {
                $required++;
            }

            $this->checkCode($code, $label, $formName, $codes, $locator, $report);
            $this->checkLabel($label, $code, $formName, $labels, $locator, $report);
            $this->checkOptions($field, $type, $label, $formName, $locator, $report);
            $this->checkNesting($field, $byId, $type, $label, $formName, $locator, $report);

            $codes[$code] = true;

            if ($label !== '') {
                $labels[$label] = ($labels[$label] ?? 0) + 1;
            }

            $orders[] = (int) ($field['order'] ?? $index + 1);
        }

        // 两张同名的明细表：实测里「一页太长」被改成了再加一张「问题明细」，和原来那张重复、选项还是占位。
        // 导得进去，但用户填的时候分不清该填哪张，算错误
        $subforms = [];

        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'subform' && ($field['parentId'] ?? null) === null) {
                $subforms[(string) ($field['label'] ?? '')][] = $field;
            }
        }

        foreach ($subforms as $label => $same) {
            if (count($same) > 1) {
                // 平台照样能建、数据也不会串，只是不好认：提醒，不拦发布
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'field.subform_duplicate',
                    "表单「{$formName}」里有 ".count($same)." 张都叫「{$label}」的明细表，填的人分不清该填哪张。",
                    '把重复的那张删掉，要加的列放进原来那张明细里。',
                    PrecheckIssue::locator('fields', ['column_key' => $columnKey, 'field_id' => (string) ($same[1]['id'] ?? '')]),
                ));
            }
        }

        foreach ($fields as $field) {
            if (FieldTypeVocabulary::supportsOptions((string) ($field['type'] ?? '')) && \App\Domain\Generation\Contract\FieldMutator::hasPlaceholderOptions($field)
                && \App\Domain\Generation\Contract\FieldMutator::optionLabels($field) !== []) {
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'field.options_placeholder',
                    "表单「{$formName}」的「".($field['label'] ?? '')."」选项还是「选项1 / 选项2」这种占位。",
                    '换成真实的选项。',
                    PrecheckIssue::locator('fields', ['column_key' => $columnKey, 'field_id' => (string) ($field['id'] ?? '')]),
                ));
            }
        }

        // order 是设计器组树的依据：它先按 order 全局排序再按 parentId 挂子节点，
        // 重号会让子表字段和主表字段交错
        if (count(array_unique($orders)) !== count($orders)) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.order_duplicate',
                "表单「{$formName}」里有字段的排序号重复，打开设计器时字段顺序会错乱。",
                '回到字段阶段重新生成这张表单。',
                PrecheckIssue::locator('fields', ['column_key' => $columnKey]),
            ));
        }

        if ($dataBearing < self::MIN_FIELDS) {
            // 小系统的单子可以就两三项，提醒就够，不拦发布
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'field.too_few',
                "表单「{$formName}」只有 {$dataBearing} 个可录入字段，不足以支撑业务。",
                '补充字段，或在目录树阶段删掉这张表单。',
                PrecheckIssue::locator('fields', ['column_key' => $columnKey]),
            ));
        }

        if (count($fields) > self::SOFT_MAX_FIELDS) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'field.too_many',
                "表单「{$formName}」有 ".count($fields).' 个字段，录入负担偏重。',
                '删掉可有可无的字段，或拆成主表 + 子表。',
                PrecheckIssue::locator('fields', ['column_key' => $columnKey]),
            ));
        }

        if ($required === 0) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'field.no_required',
                "表单「{$formName}」没有任何必填字段，会收到大量空记录。",
                '至少把名称、编号这类关键字段设成必填。',
                PrecheckIssue::locator('fields', ['column_key' => $columnKey]),
            ));
        }
    }

    private function checkCode(
        string $code,
        string $label,
        string $formName,
        array $codes,
        array $locator,
        PrecheckReport $report,
    ): void {
        if ($code === '') {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.code_empty',
                "表单「{$formName}」的字段「{$label}」没有存储标识。",
                '回到字段阶段重新生成这张表单。',
                $locator,
            ));

            return;
        }

        if (isset($codes[$code])) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.code_duplicate',
                "表单「{$formName}」里有两个字段都叫 {$code}，后一个会覆盖前一个的数据。",
                '给其中一个字段改一个不同的存储标识。',
                $locator,
            ));
        }

        if (mb_strlen($code) > self::MAX_CODE_LENGTH) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.code_too_long',
                "字段「{$label}」的存储标识超过 ".self::MAX_CODE_LENGTH.' 个字符。',
                '缩短这个字段的存储标识。',
                $locator,
            ));
        }

        // 下划线开头会和平台自己的内部字段撞车
        if (preg_match('/^[a-z][a-z0-9_]*$/', $code) !== 1) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.code_invalid',
                "字段「{$label}」的存储标识 {$code} 不合法，只能用小写字母、数字和下划线，且以字母开头。",
                '改成小写字母开头的标识，例如 customer_name。',
                $locator,
            ));
        }
    }

    private function checkLabel(
        string $label,
        string $code,
        string $formName,
        array $labels,
        array $locator,
        PrecheckReport $report,
    ): void {
        if ($label === '') {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.label_empty',
                "表单「{$formName}」的字段 {$code} 没有标题。",
                '给这个字段起个中文标题。',
                $locator,
            ));

            return;
        }

        if (mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'field.label_too_long',
                "字段标题「{$label}」过长，表单里会被截断显示。",
                '精简到 '.self::MAX_LABEL_LENGTH.' 字以内。',
                $locator,
            ));
        }

        if (($labels[$label] ?? 0) >= 1) {
            // 重名字段本身能导进去，但打印模板按标签占位、审批条件按标签显示，人会看错
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'field.label_duplicate',
                "表单「{$formName}」里有两个字段都叫「{$label}」。",
                '给其中一个改名，否则打印和审批条件里分不清是哪个。',
                $locator,
            ));
        }
    }

    private function checkOptions(
        array $field,
        string $type,
        string $label,
        string $formName,
        array $locator,
        PrecheckReport $report,
    ): void {
        if (! FieldTypeVocabulary::supportsOptions($type)) {
            return;
        }

        // 选项存在 specialSettings.options 里，和设计器保持一致，不在字段顶层
        $options = $field['specialSettings']['options'] ?? [];

        if (! is_array($options) || count($options) < 2) {
            // 一个选项还能填（只是没得选）；一个都没有，必填时单子就交不上来
            $level = is_array($options) && count($options) === 1 ? 'warning' : 'error';
            $report->add(PrecheckIssue::{$level}(
                $this->category(),
                'field.options_missing',
                "表单「{$formName}」的选项字段「{$label}」只有 ".(is_array($options) ? count($options) : 0).' 个选项。',
                '至少给两个选项，否则这个字段没有选择的意义。',
                $locator,
            ));

            return;
        }

        $seen = [];

        foreach ($options as $option) {
            $optionLabel = is_array($option) ? (string) ($option['label'] ?? '') : (string) $option;

            if ($optionLabel === '') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'field.option_empty',
                    "字段「{$label}」有一个空选项。",
                    '删掉空选项或给它填上文字。',
                    $locator,
                ));

                continue;
            }

            if (isset($seen[$optionLabel])) {
                $report->add(PrecheckIssue::warning(
                    $this->category(),
                    'field.option_duplicate',
                    "字段「{$label}」有重复选项「{$optionLabel}」。",
                    '删掉重复的选项。',
                    $locator,
                ));
            }

            $seen[$optionLabel] = true;
        }
    }

    private function checkNesting(
        array $field,
        array $byId,
        string $type,
        string $label,
        string $formName,
        array $locator,
        PrecheckReport $report,
    ): void {
        $parentId = $field['parentId'] ?? null;

        if ($parentId === null) {
            return;
        }

        if (! isset($byId[$parentId])) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.parent_missing',
                "表单「{$formName}」的字段「{$label}」挂在一个不存在的父字段上。",
                '回到字段阶段重新生成这张表单。',
                $locator,
            ));

            return;
        }

        $parentType = (string) ($byId[$parentId]['type'] ?? '');

        if (! FieldTypeVocabulary::isContainer($parentType)) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.parent_not_container',
                "字段「{$label}」的父字段「".($byId[$parentId]['label'] ?? '').'」不是子表单或标签页，不能包含子字段。',
                '把这个字段提到顶层，或把父字段改成子表单。',
                $locator,
            ));

            return;
        }

        // 平台不支持子表单再套子表单
        if ($parentType === 'subform' && $type === 'subform') {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.subform_nested',
                "子表单「{$label}」嵌在另一个子表单里，平台不支持。",
                '把它提到主表层级。',
                $locator,
            ));
        }

        if ($parentType === 'subform' && ! FieldTypeVocabulary::canBeSubformChild($type)) {
            $report->add(PrecheckIssue::error(
                $this->category(),
                'field.not_subform_child',
                "字段「{$label}」的类型 {$type} 不能放在子表单里。",
                '把它移到主表层级，或换一个类型。',
                $locator,
            ));
        }
    }
}
