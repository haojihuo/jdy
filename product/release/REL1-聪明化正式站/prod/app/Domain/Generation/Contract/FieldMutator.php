<?php

namespace App\Domain\Generation\Contract;

use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 改一个已有字段的控件、选项、格式、默认值、关联。
 *
 * BlueprintPatcher（模型给的操作）和 Requirements（程序直接改对）共用这一处实现：
 * 「改成单选以后选项还在不在」这种规则写两遍，必然有一遍是错的。
 */
final class FieldMutator
{
    /** 动态默认值 */
    public const NOW = '@now';

    public const ME = '@me';

    public const DEPT = '@dept';

    private const DEFAULT_ALIASES = [
        'now' => self::NOW, 'today' => self::NOW, 'current_time' => self::NOW, 'current_date' => self::NOW, '今天' => self::NOW, '当前时间' => self::NOW, '当前日期' => self::NOW,
        'me' => self::ME, 'current_user' => self::ME, 'current_account' => self::ME, '当前用户' => self::ME, '当前登录人' => self::ME, '本人' => self::ME,
        'dept' => self::DEPT, 'current_department' => self::DEPT, '本部门' => self::DEPT, '当前部门' => self::DEPT,
    ];

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $set  type / options / semantic / precision / format / relation / default
     * @param  array<int, string>  $changes
     * @return array<string, mixed>
     *
     * @throws PatchRejectedException
     */
    public static function apply(array $field, array $set, array &$changes): array
    {
        $field = self::type($field, $set, $changes);
        $field = self::options($field, $set, $changes);
        $field = self::settings($field, $set, $changes);

        if (array_key_exists('default', $set)) {
            $next = self::withDefault($field, $set['default']);

            if ($next === null) {
                throw PatchRejectedException::of(
                    '字段「'.($field['label'] ?? '').'」用不了默认值「'.(is_scalar($set['default']) ? (string) $set['default'] : '…').'」。',
                    '选择型字段的 default 必须是它的某个选项；日期用 "@now"（当天），成员用 "@me"（当前登录人），部门用 "@dept"（本部门）。',
                );
            }

            $field = $next;
            $changes[] = '默认值已设置';
        }

        return $field;
    }

    /** 选项还是设计器自带的「选项1 / 选项2 / 选项3」 */
    public static function hasPlaceholderOptions(array $field): bool
    {
        $labels = self::optionLabels($field);

        return $labels === [] || $labels === array_column(FieldDefaults::for('select')['options'], 'label')
            || array_filter($labels, static fn (string $l): bool => preg_match('/^选项\s*[\dA-Z一二三四五六]$/u', $l) !== 1) === [];
    }

    /** @return list<string> */
    public static function optionLabels(array $field): array
    {
        $options = $field['specialSettings']['options'] ?? null;

        return is_array($options) ? array_values(array_map(static fn ($o): string => (string) (is_array($o) ? ($o['label'] ?? '') : $o), $options)) : [];
    }

    /**
     * 带上默认值；这个字段用不了这个默认值时返回 null。
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>|null
     */
    public static function withDefault(array $field, mixed $value): ?array
    {
        $type = (string) ($field['type'] ?? '');
        $values = array_values(array_filter(array_map(
            static fn ($v): string => is_scalar($v) ? trim((string) $v) : '',
            is_array($value) ? $value : [$value],
        ), static fn (string $v): bool => $v !== ''));
        $first = $values[0] ?? '';
        $first = self::DEFAULT_ALIASES[strtolower($first)] ?? $first;
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $custom = static fn (mixed $v): array => array_replace($settings, ['defaultMode' => 'custom', 'defaultValue' => $v]);

        $next = match (true) {
            $type === 'date_time' && $first === self::NOW => array_replace($settings, ['defaultCurrentTime' => true]),
            $type === 'member_picker' && $first === self::ME => array_replace($settings, ['defaultCurrentAccount' => true]),
            $type === 'department_picker' && $first === self::DEPT => array_replace($settings, ['defaultCurrentDepartment' => true]),
            str_starts_with($first, '@') => null,
            in_array($type, ['select', 'radio'], true) => $first === '' ? $custom('')
                : (in_array($first, self::optionLabels($field), true) ? $custom($first) : null),
            in_array($type, ['multi_select', 'checkbox'], true) => array_diff($values, self::optionLabels($field)) === [] ? $custom($values) : null,
            $type === 'number' => $first === '' ? $custom('') : (is_numeric($first) ? $custom($first + 0) : null),
            in_array($type, ['input_text', 'textarea'], true) => $custom(mb_substr($first, 0, 500)),
            $type === 'date_time' => $first === '' || preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $first) === 1
                ? array_replace($custom($first), ['defaultCurrentTime' => false]) : null,
            default => null,
        };

        return $next === null ? null : array_replace($field, ['specialSettings' => $next]);
    }

    // ---------- 内部 ----------

    private static function type(array $field, array $set, array &$changes): array
    {
        if (! isset($set['type']) || ! is_string($set['type'])) {
            return $field;
        }

        $type = FieldTypeVocabulary::normalize($set['type']);

        if ($type === null) {
            throw PatchRejectedException::of(
                "字段类型 {$set['type']} 不在平台支持范围内。",
                'type 必须取自平台字段类型清单。',
            );
        }

        $old = (string) ($field['type'] ?? '');

        if ($type === $old) {
            return $field;
        }

        if ($type === 'subform' || $old === 'subform') {
            // 子表和普通字段的数据形态完全不同（行数组 vs 单值），
            // 互转只会把已录入的数据变成读不出来的垃圾
            throw PatchRejectedException::of(
                '子表单字段不能改成普通字段，普通字段也不能改成子表单。',
                '请先删掉这个字段，再用 add_field / add_subform 建一个新的。',
            );
        }

        if (($field['parentId'] ?? null) !== null && ! FieldTypeVocabulary::canBeSubformChild($type)) {
            throw PatchRejectedException::of(
                '明细子表里的字段「'.($field['label'] ?? '').'」不能用 '.FieldTypeVocabulary::label($type).'。',
            );
        }

        $before = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $changes[] = '类型改为 '.$type;
        $field['type'] = $type;
        $field['typeLabel'] = FieldTypeVocabulary::label($type);
        // 换类型就换一套默认配置：旧类型的 precision、format 在新类型里是噪音
        $field['specialSettings'] = FieldDefaults::for($type);

        // 下拉、单选、多选之间互换，选项还是那些选项。以前这里会丢掉，字段变成「选项1 / 选项2 / 选项3」
        if (FieldTypeVocabulary::supportsOptions($type) && FieldTypeVocabulary::supportsOptions($old) && ! self::hasPlaceholderOptions(['specialSettings' => $before])) {
            $field['specialSettings']['options'] = $before['options'];

            if (isset($before['__optionsFrom'])) {
                $field['specialSettings']['__optionsFrom'] = $before['__optionsFrom'];
            }

            $default = $before['defaultValue'] ?? '';
            $field = self::withDefault($field, $default) ?? $field;
        } elseif (is_string($before['placeholder'] ?? null) && in_array($type, ['input_text', 'textarea'], true) && in_array($old, ['input_text', 'textarea'], true)) {
            $field['specialSettings']['placeholder'] = $before['placeholder'];
        }

        // 自动编号、公式这类只读字段改成别的控件后要能填
        if ($old === 'serial_number') {
            $field['readonly'] = false;
        }

        return $field;
    }

    private static function options(array $field, array $set, array &$changes): array
    {
        if (! isset($set['options']) || ! is_array($set['options'])) {
            return $field;
        }

        $type = (string) ($field['type'] ?? '');

        if (! FieldTypeVocabulary::supportsOptions($type)) {
            throw PatchRejectedException::of(
                '字段「'.($field['label'] ?? '').'」的类型 '.$type.' 没有选项。',
                '只有单选、多选、下拉这类字段能配 options；要改成下拉就同时给 type: "select"。',
            );
        }

        $old = [];

        foreach ((array) ($field['specialSettings']['options'] ?? []) as $option) {
            if (is_array($option)) {
                $old[(string) ($option['label'] ?? '')] = $option['color'] ?? null;
            }
        }

        $options = [];
        $seen = [];

        foreach ($set['options'] as $option) {
            $label = is_array($option)
                ? trim((string) ($option['label'] ?? $option['value'] ?? ''))
                : trim((string) $option);
            $label = mb_substr($label, 0, 60);

            if ($label === '' || isset($seen['#'.$label])) {
                continue;
            }

            $seen['#'.$label] = true;
            $options[] = [
                'label' => $label,
                'color' => is_array($option) && is_string($option['color'] ?? null) && $option['color'] !== ''
                    ? $option['color']
                    : ($old[$label] ?? FieldDefaults::OPTION_PALETTE[count($options) % count(FieldDefaults::OPTION_PALETTE)]),
            ];
        }

        if ($options === []) {
            throw PatchRejectedException::of('options 里没有一个可用的选项。');
        }

        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $settings['options'] = $options;
        // 来源只认程序取值时带的内部标记：模型自己写的选项不能冒充「来自附件」
        unset($settings['__optionsFrom']);

        if (is_array($set['__optionsFrom'] ?? null)) {
            $settings['__optionsFrom'] = $set['__optionsFrom'];
        }

        $field['specialSettings'] = $settings;

        // 原来的默认值已经不在选项里了，留着会让新建记录带出一个选不到的值
        $labels = array_column($options, 'label');
        $default = $settings['defaultValue'] ?? '';

        if (is_array($default) ? array_diff($default, $labels) !== [] : ($default !== '' && ! in_array((string) $default, $labels, true))) {
            $field['specialSettings']['defaultValue'] = is_array($default) ? array_values(array_intersect($default, $labels)) : '';
        }

        $shown = array_slice($labels, 0, 8);
        $changes[] = '选项改为 '.implode('/', $shown).(count($labels) > 8 ? ' 等 '.count($labels).' 个' : '');

        return $field;
    }

    private static function settings(array $field, array $set, array &$changes): array
    {
        $type = (string) ($field['type'] ?? '');
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $before = $settings;

        if ($type === 'number') {
            $semantic = strtolower((string) (is_string($set['semantic'] ?? null) ? $set['semantic'] : ''));
            // 模型常把 money / percent 直接写在 type 里
            $semantic = $semantic !== '' ? $semantic : strtolower(is_string($set['type'] ?? null) ? $set['type'] : '');
            $settings = self::numberSettings($settings, $semantic, $set['precision'] ?? null);
        }

        if ($type === 'date_time' && is_string($set['format'] ?? null) && trim($set['format']) !== '') {
            $settings['format'] = self::dateFormat(trim($set['format']));
        }

        if ($type === 'select_data') {
            $relation = is_array($set['relation'] ?? null) ? $set['relation'] : [];
            $target = is_string($relation['targetFormKey'] ?? null) ? trim($relation['targetFormKey']) : '';

            if ($target !== '') {
                $settings['__targetFormKey'] = $target;
                $display = array_values(array_filter((array) ($relation['displayFields'] ?? []), static fn ($v): bool => is_string($v) && trim($v) !== ''));

                if ($display !== []) {
                    $settings['selectedDisplayFields'] = $display;
                    $settings['displayFieldsText'] = implode("\n", $display);
                }
            }
        }

        if ($settings !== $before) {
            $field['specialSettings'] = $settings;
            $changes[] = match ($type) {
                'number' => '数字格式已调整',
                'date_time' => '日期格式改为 '.$settings['format'],
                default => '关联表已设置',
            };
        }

        return $field;
    }

    public static function numberSettings(array $settings, string $semantic, mixed $precision): array
    {
        if (is_numeric($precision)) {
            $settings['precision'] = max(0, min(6, (int) $precision));
        }

        // 金额语义落成千分位 + 2 位小数
        if (in_array($semantic, ['money', 'currency', 'amount'], true)) {
            $settings['precision'] = ($settings['precision'] ?? 0) > 0 ? $settings['precision'] : 2;
            $settings['showThousandsSeparator'] = true;
            $settings['keepDecimalDigits'] = true;
        }

        if ($semantic === 'percent' || $semantic === 'percentage') {
            $settings['numberFormat'] = 'percent';
        }

        return $settings;
    }

    /** 只接受设计器认识的格式，其它一律按有没有小时位回落 */
    public static function dateFormat(string $format): string
    {
        return in_array($format, ['YYYY-MM-DD HH:mm', 'YYYY-MM-DD HH:mm:ss', 'YYYY-MM-DD'], true)
            ? $format
            : (str_contains(strtolower($format), 'h') ? 'YYYY-MM-DD HH:mm' : 'YYYY-MM-DD');
    }
}
