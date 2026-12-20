<?php

namespace App\Domain\Generation\Precheck\Rules;

use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\PrecheckRule;

/**
 * 打印模板规则。
 *
 * 打印模板的问题几乎都是「静默」的：绑定了一个不存在的 fieldCode，模板照样能存、
 * 照样能打开，只是那一格永远空白。所以这里逐格核对绑定。
 */
class PrintRules implements PrecheckRule
{
    /** 平台 print_templates.name 上限 */
    private const MAX_NAME = 128;

    public function category(): string
    {
        return PrecheckIssue::CATEGORY_PRINT;
    }

    public function check(Blueprint $blueprint, PrecheckReport $report): void
    {
        $templates = $blueprint->printTemplates();
        $report->stat('print_templates', count($templates));

        $namesByColumn = [];
        $defaultsByColumn = [];

        foreach ($templates as $index => $template) {
            $columnKey = (string) ($template['__columnKey'] ?? '');
            $column = $blueprint->findColumn($columnKey);
            $locator = PrecheckIssue::locator('artifacts', [
                'column_key' => $columnKey,
                'artifact_kind' => 'print_template',
                'artifact_index' => $index,
            ]);

            if (! $blueprint->isFormColumn($columnKey)) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'print.column_missing',
                    "有一份打印模板挂在不是表单的栏目 {$columnKey} 上。",
                    '删掉这份打印模板。',
                    $locator,
                ));

                continue;
            }

            $formName = (string) ($column['name'] ?? $columnKey);
            $name = (string) ($template['name'] ?? '');

            if ($name === '') {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'print.name_empty',
                    "表单「{$formName}」有一份打印模板没有名称。",
                    '给这份模板起个名字。',
                    $locator,
                ));
            } elseif (mb_strlen($name) > self::MAX_NAME) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'print.name_too_long',
                    "打印模板名「{$name}」超过 ".self::MAX_NAME.' 个字符。',
                    '缩短模板名称。',
                    $locator,
                ));
            } elseif (isset($namesByColumn[$columnKey][$name])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'print.name_duplicate',
                    "表单「{$formName}」有两份打印模板都叫「{$name}」。",
                    '给其中一份改名。',
                    $locator,
                ));
            }

            $namesByColumn[$columnKey][$name] = true;

            if ($template['is_default'] ?? false) {
                $defaultsByColumn[$columnKey] = ($defaultsByColumn[$columnKey] ?? 0) + 1;
            }

            $data = is_array($template['data'] ?? null) ? $template['data'] : [];

            // 网格自身的合法性交给构建器的校验器
            foreach (PrintTemplateBuilder::validate($data, $formName)->errors() as $issue) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    $issue->code,
                    $issue->message,
                    '回到打印模板阶段换一种版式重新生成。',
                    $locator,
                ));
            }

            $this->checkBindings($data, $formName, $blueprint->fields($columnKey), $locator, $report);
        }

        foreach ($defaultsByColumn as $columnKey => $count) {
            if ($count <= 1) {
                continue;
            }

            $column = $blueprint->findColumn((string) $columnKey);

            $report->add(PrecheckIssue::error(
                $this->category(),
                'print.multiple_defaults',
                '表单「'.($column['name'] ?? $columnKey)."」有 {$count} 份模板都被设为默认。",
                '只保留一份默认模板。',
                PrecheckIssue::locator('artifacts', ['column_key' => (string) $columnKey, 'artifact_kind' => 'print_template']),
            ));
        }
    }

    /** @param array<int, array> $fields */
    private function checkBindings(
        array $data,
        string $formName,
        array $fields,
        array $locator,
        PrecheckReport $report,
    ): void {
        $rootCodes = [];
        $rootLabels = [];
        $subformCodes = [];
        $subformIds = [];

        foreach ($fields as $field) {
            $code = (string) ($field['code'] ?? '');
            $parentId = $field['parentId'] ?? null;

            if ((string) ($field['type'] ?? '') === 'subform') {
                $subformIds[(string) $field['id']] = $code;
            }

            if ($parentId === null) {
                $rootCodes[$code] = true;
                $rootLabels[(string) ($field['label'] ?? '')] = true;
            } else {
                $subformCodes[(string) $parentId][$code] = true;
            }
        }

        $bound = 0;

        foreach ($data['cells'] ?? [] as $row) {
            foreach ($row as $cell) {
                $binding = $cell['binding'] ?? null;

                if (! is_array($binding) || ($binding['type'] ?? '') !== 'field') {
                    // 「安全措施：{{安全措施}}」这种文字里嵌的占位，打印时同样按标签取值，
                    // 告知书整页都是这种写法，不能因为没有 binding 就判它一个字段都没绑
                    $bound += $this->inlinePlaceholders((string) ($cell['value'] ?? ''), $rootLabels);

                    continue;
                }

                $bound++;
                $code = (string) ($binding['fieldCode'] ?? '');

                // 主网格里出现子表列的绑定是典型错误：打印出来永远是空的
                if (! isset($rootCodes[$code])) {
                    $report->add(PrecheckIssue::error(
                        $this->category(),
                        'print.binding_missing',
                        "表单「{$formName}」的打印模板绑定了不存在的主表字段 {$code}，那一格会永远空白。",
                        '删掉这一格的绑定，或改成表单里真实存在的字段。',
                        $locator,
                    ));
                }
            }
        }

        foreach ($data['subformRegions'] ?? [] as $region) {
            $subformId = (string) ($region['tables'][0]['subformFieldId'] ?? '');

            if (! isset($subformIds[$subformId])) {
                $report->add(PrecheckIssue::error(
                    $this->category(),
                    'print.subform_missing',
                    "表单「{$formName}」的打印模板里有一块明细表格，指向的子表单字段已经不存在了。",
                    '删掉这块明细表格，或重新生成这份模板。',
                    $locator,
                ));

                continue;
            }

            foreach ($region['cells'] ?? [] as $regionRow) {
                foreach ($regionRow as $cell) {
                    $binding = $cell['binding'] ?? null;

                    if (! is_array($binding) || ($binding['type'] ?? '') !== 'field') {
                        continue;
                    }

                    $bound++;
                    $code = (string) ($binding['fieldCode'] ?? '');

                    if (! isset($subformCodes[$subformId][$code])) {
                        $report->add(PrecheckIssue::error(
                            $this->category(),
                            'print.subform_binding_missing',
                            '明细表格绑定了子表单「'.$subformIds[$subformId]."」里不存在的列 {$code}。",
                            '删掉这一列，或改成子表单里真实存在的字段。',
                            $locator,
                        ));
                    }

                    // 子表列漏了 subformFieldId 会让渲染器去主表找这个 code
                    if ((string) ($binding['subformFieldId'] ?? '') !== $subformId) {
                        $report->add(PrecheckIssue::error(
                            $this->category(),
                            'print.subform_binding_unscoped',
                            "明细表格里的列 {$code} 没有正确标注所属子表单，打印时取不到数据。",
                            '重新生成这份打印模板。',
                            $locator,
                        ));
                    }
                }
            }
        }

        if ($bound === 0) {
            $report->add(PrecheckIssue::warning(
                $this->category(),
                'print.no_bindings',
                "表单「{$formName}」的打印模板一个字段都没绑定，打出来是张空表。",
                '在模板里绑定需要打印的字段。',
                $locator,
            ));
        }
    }

    /**
     * 文字里 {{标签}} 形式、且标签确实是这张表单主表字段的占位个数。
     *
     * @param  array<string, true>  $rootLabels
     */
    private function inlinePlaceholders(string $text, array $rootLabels): int
    {
        if (! str_contains($text, '{{') || preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/u', $text, $m) === 0) {
            return 0;
        }

        return count(array_filter($m[1], static fn (string $label): bool => isset($rootLabels[$label])));
    }
}
