<?php

namespace App\Jdy2Io;

/**
 * jdy2 overlay（第四波 Z1）：一张表单定义里，哪些主表字段能导入、能当查重字段，导入模板的表头叫什么。
 *
 * 能导入（映射）的：主表上的文本、数字、日期、选项、成员、部门、选择数据。
 * 不能导入的（契约 Z1 第 2 条）：只读（字段自己或所在容器只读）、公式（formulaText 非空）、流水号、子表及其列、
 * 附件 / 图片（文件不在表格里）、富文本、分割线、查询、标签页容器、多选的「选择数据」。
 * 只读 / 公式的判定照上游 FormReadonlyValueGuard 的私有方法写（同 DocgenRecordWriter 的做法）。
 */
final class FieldCatalog
{
    public const IMPORT_TYPES = [
        'input_text', 'textarea', 'number', 'date_time', 'date_range',
        'radio', 'checkbox', 'select', 'multi_select',
        'member_picker', 'member_multi', 'department_picker', 'department_multi',
        'select_data',
    ];

    /** 能当查重字段的类型（值是一个可比较的标量或一个成员 / 部门） */
    public const DEDUPE_TYPES = ['input_text', 'number', 'date_time', 'radio', 'select', 'member_picker', 'department_picker'];

    private const NOT_IMPORTABLE_REASON = [
        'serial_number' => '流水号由系统生成',
        'subform' => '子表一期不支持导入',
        'attachment' => '附件不能从表格导入',
        'image_upload' => '图片不能从表格导入',
        'rich_text' => '富文本不能从表格导入',
        'query' => '查询字段只展示，不保存',
        'divider' => '分割线不保存数据',
        'tabs' => '标签页是容器',
    ];

    /** 由自动加减规则计算的字段 id：不从表格收 @var list<string> */
    public array $computed = []; // jdy2-counter

    /** @var array<string, array<string, mixed>> id => field */
    private array $byId = [];

    /** @var array<string, array<string, mixed>> code => field（只有主表字段） */
    private array $rootByCode = [];

    /** @param array<int, mixed> $fieldSchema */
    /** @param bool $withHidden 隐藏字段（visible = false）算不算数：员工那一侧不算，管理员照旧（S05-01） */
    public function __construct(private readonly array $fieldSchema, private readonly bool $withHidden = true)
    {
        foreach ($fieldSchema as $field) {
            if (is_array($field) && trim((string) ($field['id'] ?? '')) !== '') {
                $this->byId[trim((string) $field['id'])] = $field;
            }
        }
        foreach ($this->byId as $field) {
            $code = self::code($field);
            if ($code === '' || $this->insideSubform($field)) {
                continue;
            }
            if (in_array((string) ($field['type'] ?? ''), ['tabs', 'divider'], true)) {
                continue;
            }
            $this->rootByCode[$code] ??= $field;
        }
    }

    /** @return array<int, mixed> */
    public function fieldSchema(): array
    {
        return $this->fieldSchema;
    }

    public static function code(array $field): string
    {
        $code = trim((string) ($field['code'] ?? ''));

        return $code !== '' ? $code : trim((string) ($field['name'] ?? ''));
    }

    public static function label(array $field): string
    {
        $label = trim((string) ($field['label'] ?? ''));

        return $label !== '' ? $label : self::code($field);
    }

    /** @return array<string, mixed>|null */
    public function rootField(string $code): ?array
    {
        return $this->rootByCode[$code] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function rootFields(): array
    {
        return $this->rootByCode;
    }

    /** @return array<string, mixed>|null */
    public function byId(string $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    public function labelOf(string $code): string
    {
        $f = $this->rootByCode[$code] ?? null;

        return $f === null ? $code : self::label($f);
    }

    /** 不能导入的原因；能导入返回 null */
    public function notImportableReason(array $field): ?string
    {
        $type = (string) ($field['type'] ?? '');
        if (! $this->withHidden && $this->effectivelyHidden($field)) {
            return '隐藏字段';
        }
        if ($this->insideSubform($field)) {
            return '子表列一期不支持导入';
        }
        if (isset(self::NOT_IMPORTABLE_REASON[$type])) {
            return self::NOT_IMPORTABLE_REASON[$type];
        }
        if (! in_array($type, self::IMPORT_TYPES, true)) {
            return '这种字段不支持导入';
        }
        if (in_array((string) ($field['id'] ?? ''), $this->computed, true)) { // jdy2-counter
            return '由系统计算，不从表格导入';
        }
        if ($this->effectivelyReadonly($field)) {
            return '只读字段';
        }
        if (self::isFormula($field)) {
            return '公式字段由页面计算';
        }
        if ($type === 'select_data' && (($field['specialSettings']['allowMultiple'] ?? false) === true)) {
            return '多选的选择数据暂不支持导入';
        }

        return null;
    }

    /** @return array<string, mixed>|null 能导入的主表字段 */
    public function importable(string $code): ?array
    {
        $f = $this->rootByCode[$code] ?? null;

        return $f !== null && $this->notImportableReason($f) === null ? $f : null;
    }

    public function dedupeAllowed(string $code): bool
    {
        $f = $this->importable($code);

        return $f !== null && in_array((string) ($f['type'] ?? ''), self::DEDUPE_TYPES, true);
    }

    /**
     * 给前端的字段清单（导入映射、模板、查重下拉）。header = 模板表头：标题重名时后面带上 code，保证一列对一个字段。
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        $labelCount = [];
        foreach ($this->rootByCode as $f) {
            $labelCount[self::label($f)] = ($labelCount[self::label($f)] ?? 0) + 1;
        }
        $sorted = array_values(array_filter($this->rootByCode, fn (array $f): bool => $this->withHidden || ! $this->effectivelyHidden($f)));
        usort($sorted, static fn (array $a, array $b): int => ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0)));

        $out = [];
        foreach ($sorted as $f) {
            // 子表 / 查询等照样列出来（标明不能导入的原因），前端模板只生成能导入的列
            $type = (string) ($f['type'] ?? '');
            $label = self::label($f);
            $code = self::code($f);
            $reason = $this->notImportableReason($f);
            $settings = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            $out[] = [
                'code' => $code,
                'id' => (string) ($f['id'] ?? ''),
                'label' => $label,
                'header' => ($labelCount[$label] ?? 0) > 1 ? $label.'（'.$code.'）' : $label,
                'type' => $type,
                'required' => ($f['required'] ?? false) === true,
                'importable' => $reason === null,
                'reason' => $reason,
                'dedupe' => $reason === null && in_array($type, self::DEDUPE_TYPES, true),
                'options' => self::optionLabels($f),
                'format' => in_array($type, ['date_time', 'date_range'], true) ? self::dateFormat($f) : null,
                'percent' => $type === 'number' && (string) ($settings['numberFormat'] ?? '') === 'percent',
                'max_length' => $type === 'input_text' ? self::textMaxLength($f) : null,
            ];
        }

        return $out;
    }

    /**
     * 「关联属性」把这个字段藏起来了吗（藏起来的字段不必填，和页面一致）。
     *
     * @param  array<string, mixed>  $values  code => 值
     */
    public function hiddenByRelation(array $field, array $values): bool
    {
        $rel = is_array($field['relationConfig'] ?? null) ? $field['relationConfig'] : null;
        if ($rel === null || ($rel['enabled'] ?? false) !== true) {
            return false;
        }
        $source = $this->byId[trim((string) ($rel['sourceFieldId'] ?? $rel['sourceFieldKey'] ?? ''))] ?? null;
        if ($source === null) {
            return false;
        }
        $current = $values[self::code($source)] ?? null;
        $expected = $rel['value'] ?? null;
        if (is_array($current)) {
            return ! in_array((string) $expected, array_map('strval', array_filter($current, 'is_scalar')), true);
        }

        return trim((string) ($current ?? '')) !== trim((string) ($expected ?? ''));
    }

    /** @return list<string> 选项显示文字 */
    public static function optionLabels(array $field): array
    {
        if (! in_array((string) ($field['type'] ?? ''), ['radio', 'checkbox', 'select', 'multi_select'], true)) {
            return [];
        }
        $out = [];
        foreach (self::options($field) as $opt) {
            $out[] = $opt['label'];
        }

        return $out;
    }

    /** @return list<array{label: string, value: string}> 去掉已停用的选项 */
    public static function options(array $field): array
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $retired = array_map('strval', array_filter(is_array($settings['retiredOptionValues'] ?? null) ? $settings['retiredOptionValues'] : [], 'is_scalar'));
        $out = [];
        foreach (is_array($settings['options'] ?? null) ? $settings['options'] : [] as $opt) {
            if (! is_array($opt)) {
                continue;
            }
            $label = trim((string) ($opt['label'] ?? ''));
            $value = array_key_exists('value', $opt) && is_scalar($opt['value']) && trim((string) $opt['value']) !== ''
                ? (string) $opt['value'] : $label;
            if ($label === '' && $value === '') {
                continue;
            }
            if (in_array($value, $retired, true)) {
                continue;
            }
            $out[] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
        }

        return $out;
    }

    public static function dateFormat(array $field): string
    {
        $fmt = trim((string) ($field['specialSettings']['format'] ?? ''));

        return in_array($fmt, ['YYYY-MM', 'YYYY-MM-DD', 'YYYY-MM-DD HH:mm', 'YYYY-MM-DD HH:mm:ss'], true) ? $fmt : 'YYYY-MM-DD';
    }

    /** 与上游 FormSubmittedValueChecker::textMaxLength 一致（缺省 50） */
    public static function textMaxLength(array $field): ?int
    {
        $raw = is_array($field['specialSettings'] ?? null) ? ($field['specialSettings']['maxLength'] ?? 50) : 50;
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (! is_numeric($raw)) {
            return null;
        }

        return (int) $raw > 0 ? (int) $raw : null;
    }

    public static function isFormula(array $field): bool
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

        return trim((string) ($settings['formulaText'] ?? '')) !== '';
    }

    /** 自己或上溯任一容器只读（同上游 FormReadonlyValueGuard::isEffectivelyReadonly） */
    public function effectivelyReadonly(array $field): bool
    {
        $guard = 0;
        $current = $field;
        while ($guard < 32) {
            if (($current['readonly'] ?? false) === true) {
                return true;
            }
            $parentId = trim((string) ($current['parentId'] ?? ''));
            if ($parentId === '' || ! isset($this->byId[$parentId])) {
                return false;
            }
            $current = $this->byId[$parentId];
            $guard++;
        }

        return false;
    }

    /** 自己或上溯任一容器在设计器里设成了隐藏 */
    public function effectivelyHidden(array $field): bool
    {
        for ($i = 0; $i < 32; $i++) {
            if (($field['visible'] ?? true) === false) {
                return true;
            }
            $parentId = trim((string) ($field['parentId'] ?? ''));
            if ($parentId === '' || ! isset($this->byId[$parentId])) {
                return false;
            }
            $field = $this->byId[$parentId];
        }

        return false;
    }

    public function insideSubform(array $field): bool
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($this->byId[$parentId]) && $guard < 32) {
            if ((string) ($this->byId[$parentId]['type'] ?? '') === 'subform') {
                return true;
            }
            $parentId = trim((string) ($this->byId[$parentId]['parentId'] ?? ''));
            $guard++;
        }

        return false;
    }
}
