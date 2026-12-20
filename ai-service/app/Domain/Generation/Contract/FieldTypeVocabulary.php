<?php

namespace App\Domain\Generation\Contract;

/**
 * 字段类型词表 —— AI 生成表单的唯一权威契约。
 *
 * 必须与前端设计器 vueweb-master/src/views/form-designer/types/schema.ts 里的
 * FieldType 与 FIELD_CATALOG 完全一致，一共 22 个。写错一个类型，生成出来的表单
 * 在设计器里就打不开。
 *
 * 注意：没有 date 类型（日期用 date_time），也没有 money / integer / decimal
 * 这些「看起来应该有」的类型。下游 CubeFieldTypeMapper 里出现的那批名字是消费侧
 * 的宽容映射，不是设计器词表，不能照抄。
 */
class FieldTypeVocabulary
{
    public const GROUP_COMMON = 'common';

    public const GROUP_ORG = 'org';

    public const GROUP_ADVANCED = 'advanced';

    /**
     * type => [label, span, group]
     *
     * @var array<string, array{label: string, span: string, group: string}>
     */
    private const CATALOG = [
        'input_text' => ['label' => '单行文本', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'textarea' => ['label' => '多行文本', 'span' => 'full', 'group' => self::GROUP_COMMON],
        'number' => ['label' => '数字', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'date_time' => ['label' => '日期时间', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'date_range' => ['label' => '日期范围', 'span' => '1/2', 'group' => self::GROUP_COMMON],
        'radio' => ['label' => '单选按钮组', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'checkbox' => ['label' => '复选框组', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'select' => ['label' => '下拉框', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'multi_select' => ['label' => '下拉复选框', 'span' => '1/3', 'group' => self::GROUP_COMMON],
        'member_picker' => ['label' => '成员单选', 'span' => '1/3', 'group' => self::GROUP_ORG],
        'member_multi' => ['label' => '成员多选', 'span' => '1/3', 'group' => self::GROUP_ORG],
        'department_picker' => ['label' => '部门单选', 'span' => '1/3', 'group' => self::GROUP_ORG],
        'department_multi' => ['label' => '部门多选', 'span' => '1/3', 'group' => self::GROUP_ORG],
        'subform' => ['label' => '子表单', 'span' => 'full', 'group' => self::GROUP_ADVANCED],
        'select_data' => ['label' => '选择数据', 'span' => '1/3', 'group' => self::GROUP_ADVANCED],
        'query' => ['label' => '查询', 'span' => 'full', 'group' => self::GROUP_ADVANCED],
        'attachment' => ['label' => '附件', 'span' => '1/3', 'group' => self::GROUP_ADVANCED],
        'image_upload' => ['label' => '图片', 'span' => '1/3', 'group' => self::GROUP_ADVANCED],
        'rich_text' => ['label' => '富文本', 'span' => 'full', 'group' => self::GROUP_ADVANCED],
        'divider' => ['label' => '分割线', 'span' => 'full', 'group' => self::GROUP_ADVANCED],
        'serial_number' => ['label' => '流水号', 'span' => '1/3', 'group' => self::GROUP_ADVANCED],
        'tabs' => ['label' => '多标签页', 'span' => 'full', 'group' => self::GROUP_ADVANCED],
    ];

    /**
     * 模型极易吐出的「近似类型」→ 合法类型。
     * 命中别名就静默纠正，不浪费一轮回灌修正。
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        // 日期：设计器只有 date_time / date_range
        'date' => 'date_time',
        'datetime' => 'date_time',
        'date-time' => 'date_time',
        'time' => 'date_time',
        'timestamp' => 'date_time',
        'daterange' => 'date_range',
        'date_picker' => 'date_time',

        // 各种数值语义统一落到 number，精度靠 specialSettings.precision 表达
        'money' => 'number',
        'currency' => 'number',
        'amount' => 'number',
        'decimal' => 'number',
        'integer' => 'number',
        'int' => 'number',
        'float' => 'number',
        'double' => 'number',
        'percent' => 'number',
        'percentage' => 'number',

        // 文本
        'text' => 'input_text',
        'string' => 'input_text',
        'input' => 'input_text',
        'single_text' => 'input_text',
        'multi_text' => 'textarea',
        'multiline_text' => 'textarea',
        'long_text' => 'textarea',
        'richtext' => 'rich_text',
        'rich_editor' => 'rich_text',
        'html' => 'rich_text',

        // 选择类
        'radio_group' => 'radio',
        'radiogroup' => 'radio',
        'checkbox_group' => 'checkbox',
        'checkboxgroup' => 'checkbox',
        'multiselect' => 'multi_select',
        'multi-select' => 'multi_select',
        'select_multiple' => 'multi_select',
        'dropdown' => 'select',
        'switch' => 'radio',
        'boolean' => 'radio',
        'bool' => 'radio',

        // 组织架构
        'member' => 'member_picker',
        'user' => 'member_picker',
        'user_picker' => 'member_picker',
        'member_select' => 'member_picker',
        'members' => 'member_multi',
        'department' => 'department_picker',
        'dept' => 'department_picker',
        'dept_picker' => 'department_picker',
        'departments' => 'department_multi',

        // 附件与图片
        'file' => 'attachment',
        'upload' => 'attachment',
        'file_upload' => 'attachment',
        'image' => 'image_upload',
        'images' => 'image_upload',
        'photo' => 'image_upload',

        // 容器与关联
        'child_table' => 'subform',
        'sub_table' => 'subform',
        'subtable' => 'subform',
        'detail_table' => 'subform',
        'relation_subtable' => 'subform',
        'table' => 'subform',
        'relation_data' => 'query',
        'relation' => 'select_data',
        'reference' => 'select_data',
        'lookup' => 'select_data',
        'link' => 'select_data',
        'serial' => 'serial_number',
        'auto_number' => 'serial_number',
        'sequence' => 'serial_number',
    ];

    /**
     * 模型可能生成但设计器没有对应控件、且不承载业务数据的类型 —— 直接丢弃。
     * 保留它们只会让表单里多出打不开的节点。
     *
     * @var array<int, string>
     */
    private const DROPPED = [
        'group', 'collapse', 'button', 'static_text', 'description',
        'label', 'text_display', 'placeholder', 'spacer', 'card', 'panel', 'row', 'col',
    ];

    /** 不承载业务数据的类型：不需要参与打印绑定与审批条件 */
    private const NON_DATA = ['divider', 'tabs', 'subform', 'query'];

    /** 支持 options 选项列表的类型 */
    private const WITH_OPTIONS = ['radio', 'checkbox', 'select', 'multi_select'];

    /** 不允许作为子表单子字段的类型（容器不能嵌容器） */
    private const NOT_SUBFORM_CHILD = ['subform', 'tabs', 'query'];

    /** @return array<int, string> */
    public static function allTypes(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function isValid(string $type): bool
    {
        return isset(self::CATALOG[$type]);
    }

    /**
     * 给前端的类型清单（字段编辑下拉框直接用），保持词表声明顺序。
     *
     * @return array<int, array{type: string, label: string, span: string, group: string, supports_options: bool, data_bearing: bool}>
     */
    public static function catalog(): array
    {
        $list = [];

        foreach (self::CATALOG as $type => $meta) {
            $list[] = [
                'type' => $type,
                'label' => $meta['label'],
                'span' => $meta['span'],
                'group' => $meta['group'],
                'supports_options' => self::supportsOptions($type),
                'data_bearing' => self::isDataBearing($type),
            ];
        }

        return $list;
    }

    /**
     * 规范化模型给出的类型。
     *
     * @return string|null 合法类型；null 表示该字段应当被丢弃
     */
    public static function normalize(?string $type): ?string
    {
        $candidate = self::canonicalize($type);

        if ($candidate === '') {
            return null;
        }

        if (self::isValid($candidate)) {
            return $candidate;
        }

        return self::ALIASES[$candidate] ?? null;
    }

    /** 该类型名是否是「已知但需丢弃」，用于区分「模型跑偏」和「布局噪音」 */
    public static function isKnownDropped(?string $type): bool
    {
        return in_array(self::canonicalize($type), self::DROPPED, true);
    }

    /** inputText / input-text / Input Text 一律归一成 input_text */
    private static function canonicalize(?string $type): string
    {
        $raw = trim((string) $type);

        if ($raw === '') {
            return '';
        }

        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $raw);
        $snake = (string) preg_replace('/[\s\-]+/', '_', $snake);

        return strtolower($snake);
    }

    public static function label(string $type): string
    {
        return self::CATALOG[$type]['label'] ?? $type;
    }

    public static function defaultSpan(string $type): string
    {
        return self::CATALOG[$type]['span'] ?? '1/3';
    }

    public static function group(string $type): string
    {
        return self::CATALOG[$type]['group'] ?? self::GROUP_ADVANCED;
    }

    public static function isDataBearing(string $type): bool
    {
        return ! in_array($type, self::NON_DATA, true);
    }

    public static function supportsOptions(string $type): bool
    {
        return in_array($type, self::WITH_OPTIONS, true);
    }

    public static function canBeSubformChild(string $type): bool
    {
        return ! in_array($type, self::NOT_SUBFORM_CHILD, true);
    }

    public static function isContainer(string $type): bool
    {
        return $type === 'subform' || $type === 'tabs';
    }

    /**
     * 写进提示词的类型清单。给模型看的就是这一份，减少它凭印象编类型。
     */
    public static function promptReference(): string
    {
        $lines = [];

        foreach ([self::GROUP_COMMON => '常用字段', self::GROUP_ORG => '组织架构', self::GROUP_ADVANCED => '高级字段'] as $group => $title) {
            $items = [];

            foreach (self::CATALOG as $type => $meta) {
                if ($meta['group'] === $group) {
                    $items[] = "{$type}（{$meta['label']}）";
                }
            }

            $lines[] = $title.'：'.implode('、', $items);
        }

        return implode("\n", $lines);
    }
}
