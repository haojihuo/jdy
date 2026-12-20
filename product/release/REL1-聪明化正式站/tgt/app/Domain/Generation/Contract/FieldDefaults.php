<?php

namespace App\Domain\Generation\Contract;

/**
 * 各字段类型的 specialSettings 默认值。
 *
 * 逐键对齐前端设计器 vueweb-master/src/views/form-designer/utils/schema-state.ts
 * 的 STATIC_DEFAULTS 与 getDefaultSpecialSettings()。
 *
 * 键名必须一字不差 —— 写成 maxSizeMb 而不是 maxSizeMB 不会报错，只是附件大小
 * 限制静默失效，等用户上传了 200MB 的文件才会发现。
 */
class FieldDefaults
{
    /** 设计器给选项预置的三色调色板，AI 没给颜色时按顺序取 */
    public const OPTION_PALETTE = ['#ef4444', '#f59e0b', '#22c55e', '#2080f0', '#8b5cf6', '#ec4899', '#14b8a6'];

    public static function for(string $type): array
    {
        return match ($type) {
            'input_text' => [
                'placeholder' => '请输入',
                'maxLength' => 50,
                'formulaText' => '',
                'formulaMode' => 'auto',
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'textarea' => [
                'placeholder' => '请输入',
                'rows' => 4,
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'number' => [
                'placeholder' => '请输入数字',
                'precision' => 0,
                'numberFormat' => 'number',
                'keepDecimalDigits' => false,
                'showThousandsSeparator' => false,
                'formulaText' => '',
                'formulaMode' => 'auto',
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'date_time' => [
                'format' => 'YYYY-MM-DD',
                'placeholder' => '请选择日期',
                'allowWeekdaysOnly' => false,
                'enableMinTime' => false,
                'enableMaxTime' => false,
                'defaultCurrentTime' => false,
                'formulaText' => '',
                'formulaMode' => 'auto',
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'date_range' => [
                'format' => 'YYYY-MM-DD',
                'startPlaceholder' => '开始日期',
                'endPlaceholder' => '结束日期',
            ],

            'select' => [
                'placeholder' => '请选择',
                'sourceMode' => 'custom',
                'enableOptionColor' => true,
                'options' => self::placeholderOptions(),
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'multi_select' => [
                'placeholder' => '请选择',
                'sourceMode' => 'custom',
                'enableOptionColor' => true,
                'options' => self::placeholderOptions(),
                'defaultMode' => 'custom',
                'defaultValue' => [],
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'radio' => [
                'direction' => 'vertical',
                'enableOptionColor' => false,
                'options' => self::placeholderOptions(),
                'defaultMode' => 'custom',
                'defaultValue' => '',
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'checkbox' => [
                'direction' => 'vertical',
                'enableOptionColor' => false,
                'options' => self::placeholderOptions(),
                'defaultMode' => 'custom',
                'defaultValue' => [],
                'defaultLinkage' => null,
                'defaultFormulaText' => '',
            ],

            'attachment' => [
                'placeholder' => '上传附件',
                'maxCount' => 9,
                'maxSizeMB' => 20,
                'allowedTypes' => '.pdf,.doc,.docx,.xls,.xlsx,.zip',
                'buttonText' => '上传附件',
            ],

            'image_upload' => [
                'placeholder' => '上传图片',
                'maxCount' => 9,
                'maxSizeMB' => 10,
                'allowedTypes' => '.jpg,.jpeg,.png,.gif,.webp',
                'buttonText' => '上传图片',
                'displayMode' => 'card',
                'enableImageRecognition' => false,
            ],

            'rich_text' => [
                'minHeight' => 240,
            ],

            'divider' => [
                'styleType' => 'jd-line-01',
                'lineColor' => '#2080f0',
                'titleColor' => '#5b7cf2',
                'align' => 'left',
                'marginTop' => 8,
                'marginBottom' => 8,
            ],

            'subform' => [
                'addable' => true,
                'deletable' => true,
                'addButtonText' => '新增一行',
                'emptyText' => '拖拽左侧控件到这里，新增子表字段',
            ],

            // sourceSystemId / sourceColumnId / sourceDefinitionId 要等导入建出栏目才知道，
            // 所以默认值里根本没有这几个键，由导入器回填
            'select_data' => [
                'sourceFormName' => '请选择数据源表单',
                'buttonText' => '选择数据',
                'placeholder' => '请选择关联数据',
                'displayFieldsText' => "名称\n编码",
                'selectedDisplayFields' => ['名称', '编码'],
                'formDisplayFields' => [],
                'formDisplayFieldIds' => [],
                'formDisplayConfigured' => false,
                'filterMatchMode' => 'all',
                'filters' => [],
                'mappingRules' => [],
                'sortField' => '',
                'sortOrder' => 'asc',
                'processConfigured' => false,
                'allowCreateSourceData' => false,
                'quickFilter' => false,
            ],

            'query' => [
                'showTitle' => true,
                'sourceFormName' => '请选择数据源表单',
                'placeholder' => '',
                'allowMultiple' => false,
                'displayFieldsText' => '',
                'selectedDisplayFields' => [],
                'formDisplayFields' => [],
                'formDisplayFieldIds' => [],
                'formDisplayConfigured' => false,
                'filterMatchMode' => 'all',
                'filters' => [],
                'mappingRules' => [],
                'sortField' => '',
                'processConfigured' => false,
                'allowCreateSourceData' => false,
                'quickFilter' => false,
            ],

            'tabs' => [
                'tabs' => [
                    ['id' => 'tab_1', 'label' => '标签页1'],
                    ['id' => 'tab_2', 'label' => '标签页2'],
                ],
                'activeTabId' => 'tab_1',
                'enableCustomColor' => false,
                'customColor' => '#5F6FFF',
            ],

            'member_picker' => [
                'buttonText' => '选择成员',
                'scope' => 'all_members',
                'allowSelf' => true,
                'relatedDepartmentFieldId' => '',
                'customScopeMembers' => [],
                'defaultCurrentAccount' => false,
            ],

            'member_multi' => [
                'buttonText' => '选择成员',
                'scope' => 'all_members',
                'allowSelf' => true,
                'relatedDepartmentFieldId' => '',
                'customScopeMembers' => [],
            ],

            'department_picker' => [
                'buttonText' => '选择部门',
                'scope' => 'all',
                'allowSelectParent' => true,
                'defaultCurrentDepartment' => false,
            ],

            'department_multi' => [
                'buttonText' => '选择部门',
                'scope' => 'all',
                'maxCount' => 50,
                'allowSelectParent' => true,
            ],

            'serial_number' => [
                'rules' => [
                    [
                        'id' => 'counter_'.substr(bin2hex(random_bytes(4)), 0, 8),
                        'type' => 'counter',
                        'digits' => 5,
                        'fixedDigits' => true,
                        'resetCycle' => 'none',
                        'initialValue' => 1,
                    ],
                ],
            ],

            default => [],
        };
    }

    /** @return array<int, array{label: string, color: string}> */
    private static function placeholderOptions(): array
    {
        return [
            ['label' => '选项1', 'color' => self::OPTION_PALETTE[0]],
            ['label' => '选项2', 'color' => self::OPTION_PALETTE[1]],
            ['label' => '选项3', 'color' => self::OPTION_PALETTE[2]],
        ];
    }
}
