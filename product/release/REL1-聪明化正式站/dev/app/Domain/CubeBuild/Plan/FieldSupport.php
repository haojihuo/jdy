<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\Generation\Contract\FieldDefaults;
use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 22 种字段，鼠标能搭到什么程度（契约 37 · 6.7 的动作表决定）。
 *
 * mouse    full 拖得上、常用设置都能点 / basic 拖得上，专属设置要人补 / no 不拖，用 instead 的办法代替
 * 拿不准的不猜：设计器里有、但动作表里没有的设置，一律记进清单告诉用户去哪补。
 */
final class FieldSupport
{
    /** @var array<string, array{mouse: string, verb: string, instead?: string}> */
    private const TABLE = [
        'input_text' => ['mouse' => 'full', 'verb' => '填'],
        'textarea' => ['mouse' => 'full', 'verb' => '写清'],
        'number' => ['mouse' => 'basic', 'verb' => '填'],
        'date_time' => ['mouse' => 'basic', 'verb' => '选'],
        'date_range' => ['mouse' => 'basic', 'verb' => '选'],
        'radio' => ['mouse' => 'full', 'verb' => '选'],
        'checkbox' => ['mouse' => 'full', 'verb' => '勾选'],
        'select' => ['mouse' => 'full', 'verb' => '选'],
        'multi_select' => ['mouse' => 'full', 'verb' => '多选'],
        'member_picker' => ['mouse' => 'basic', 'verb' => '选'],
        'member_multi' => ['mouse' => 'basic', 'verb' => '选'],
        'department_picker' => ['mouse' => 'basic', 'verb' => '选'],
        'department_multi' => ['mouse' => 'basic', 'verb' => '选'],
        'subform' => ['mouse' => 'full', 'verb' => '逐行登记'],
        'select_data' => ['mouse' => 'full', 'verb' => '挑'],
        'query' => ['mouse' => 'no', 'verb' => '', 'instead' => '先不放，搭完后请在设计器里拖入「查询」并选择查询表'],
        'attachment' => ['mouse' => 'basic', 'verb' => '上传'],
        'image_upload' => ['mouse' => 'basic', 'verb' => '上传'],
        'rich_text' => ['mouse' => 'basic', 'verb' => '编辑'],
        'divider' => ['mouse' => 'basic', 'verb' => '隔开'],
        'serial_number' => ['mouse' => 'basic', 'verb' => '自动生成'],
        'tabs' => ['mouse' => 'no', 'verb' => '', 'instead' => '改用分割线把内容分成几段，字段一个不少'],
    ];

    /** 子表里设计器不让放的类型 => 换成什么；null 表示不放 */
    private const IN_SUBFORM = ['rich_text' => 'textarea', 'serial_number' => 'input_text', 'divider' => null, 'tabs' => null, 'query' => null, 'subform' => null];

    /** 动作表里没有的设置 => 清单里怎么称呼 */
    private const MANUAL = [
        'precision' => '小数位数和千分符', 'keepDecimalDigits' => '小数位数和千分符', 'showThousandsSeparator' => '小数位数和千分符',
        'numberFormat' => '百分比格式',
        'format' => '日期精确到时分',
        'defaultCurrentTime' => '默认当前时间', 'defaultCurrentAccount' => '默认当前登录人', 'defaultCurrentDepartment' => '默认本部门',
        'maxLength' => '最大长度', 'rows' => '行数',
        'maxCount' => '上传数量和大小限制', 'maxSizeMB' => '上传数量和大小限制', 'allowedTypes' => '上传数量和大小限制',
        'scope' => '成员或部门的可选范围', 'customScopeMembers' => '成员或部门的可选范围', 'relatedDepartmentFieldId' => '成员或部门的可选范围',
        'rules' => '流水号的前缀和日期规则',
        'filters' => '选择数据的筛选条件',
    ];

    /** @return array{mouse: string, verb: string, instead?: string} */
    public static function of(string $type): array
    {
        return self::TABLE[$type] ?? ['mouse' => 'no', 'verb' => '', 'instead' => '平台没有这种字段，先不放'];
    }

    /** @return array<string, array{mouse: string, verb: string, instead?: string}> */
    public static function all(): array
    {
        return self::TABLE;
    }

    public static function inSubform(string $type): ?string
    {
        return array_key_exists($type, self::IN_SUBFORM) ? self::IN_SUBFORM[$type] : $type;
    }

    public static function label(string $type): string
    {
        return FieldTypeVocabulary::label($type);
    }

    public static function hasSpan(string $type): bool
    {
        return ! in_array($type, ['tabs', 'subform', 'divider', 'query'], true);
    }

    /** 属性面板上有没有这个开关 */
    public static function hasSwitch(string $type, string $name): bool
    {
        return match ($type) {
            'subform', 'tabs' => false,
            'divider', 'query' => $name === 'visible',
            default => true,
        };
    }

    public static function hasPlaceholder(string $type): bool
    {
        return in_array($type, ['input_text', 'textarea', 'number'], true);
    }

    public static function hasDescription(string $type): bool
    {
        return ! in_array($type, ['subform', 'tabs', 'divider'], true);
    }

    public static function hasFormula(string $type): bool
    {
        return in_array($type, ['input_text', 'textarea', 'number', 'radio', 'checkbox', 'select', 'date_time'], true);
    }

    /**
     * 这个字段有哪些设置鼠标点不了。
     *
     * @param  array<string, mixed>  $settings  图纸里的专属设置
     * @return list<string>
     */
    public static function manualSettings(string $type, array $settings): array
    {
        $defaults = FieldDefaults::for($type);
        $out = [];

        foreach (self::MANUAL as $key => $name) {
            if (! array_key_exists($key, $settings) || ! array_key_exists($key, $defaults)) {
                continue;
            }
            if (self::plain($settings[$key]) !== self::plain($defaults[$key])) {
                $out[$name] = true;
            }
        }

        $default = $settings['defaultValue'] ?? null;
        $single = in_array($type, ['select', 'radio'], true);

        if (! $single && $default !== null && $default !== '' && $default !== [] && ($settings['defaultMode'] ?? 'custom') === 'custom') {
            $out['默认值'] = true;
        }

        return array_keys($out);
    }

    /** 流水号规则带随机编号，比较时去掉；数字的 2 和 "2" 当一样 */
    private static function plain(mixed $value): string
    {
        if (is_array($value)) {
            array_walk_recursive($value, static function (&$v, $k): void {
                $v = $k === 'id' ? '' : $v;
            });
        }

        return (string) json_encode(is_numeric($value) ? (float) $value : $value, JSON_UNESCAPED_UNICODE);
    }
}
