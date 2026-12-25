<?php

namespace App\Docgen\Rules;

/**
 * 一张表单的字段目录（从设计器的 fieldSchema 整理出来）。
 *
 * 平台里的约定（前端 instance.ts 的提交代码）：
 *   - 主表的值按字段的 code 存（root_values[code]）；
 *   - 子表的行按子表字段的 id 分桶（subform_values[子表 id]），行里的列按列的 code 存。
 * 规则里一律用字段 id 指字段，读写值的时候在这里换成 code。
 */
final class FieldCatalog
{
    /** 不装数据的类型：不能当来源，也不能当目标 */
    private const NON_DATA = ['divider', 'tabs', 'subform', 'query'];

    /** 值由平台自己生成的类型：不能当目标 */
    private const AUTO = ['serial_number'];

    /** 能由规则回写的类型（表单服务 overlay 的 DocgenRecordWriter::WRITABLE_TYPES 是同一份名单） */
    public const WRITEBACK_TYPES = ['input_text', 'textarea', 'number', 'select', 'radio', 'date_time'];

    /** @var array<string, array{id: string, code: string, label: string, type: string, parent: string|null, readonly: bool, required: bool, max_length: int|null, options: list<string>, format: string}> */
    private array $fields = [];

    /** @var array<string, true> 实际只读的字段：自己只读，或者它所在的容器（标签页等）只读 */
    private array $locked = [];

    /** @var array<string, true> 公式字段（值由页面按公式算） */
    private array $formula = [];

    /** @var array<string, array<string, mixed>> 「选择数据」字段的设置（指向哪个栏目、显示哪几个字段）；并单认「来源标识列」用 */
    private array $picks = [];

    /** @var array<string, array<string, string>> 选项字段：值 => 文字（只记两者不一样的） */
    private array $optionLabels = [];

    /** @param  list<array<string, mixed>>  $fieldSchema */
    public function __construct(array $fieldSchema)
    {
        $types = [];
        $raw = [];
        foreach ($fieldSchema as $f) {
            if (is_array($f) && isset($f['id'])) {
                $types[(string) $f['id']] = (string) ($f['type'] ?? '');
                $raw[(string) $f['id']] = $f;
            }
        }
        foreach ($raw as $id => $f) {
            // 和表单服务 FormReadonlyValueGuard::isEffectivelyReadonly 一个算法：沿 parentId 往上，有一层只读就是只读
            $current = $f;
            for ($guard = 0; $guard < 32; $guard++) {
                if (($current['readonly'] ?? false) === true) {
                    $this->locked[$id] = true;
                    break;
                }
                $parentId = trim((string) ($current['parentId'] ?? ''));
                if ($parentId === '' || ! isset($raw[$parentId])) {
                    break;
                }
                $current = $raw[$parentId];
            }
            $settings = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            if (trim((string) ($settings['formulaText'] ?? '')) !== '') {
                $this->formula[$id] = true;
            }
        }
        foreach ($fieldSchema as $f) {
            if (! is_array($f) || ! isset($f['id'])) {
                continue;
            }
            $id = (string) $f['id'];
            $type = (string) ($f['type'] ?? '');
            $parent = isset($f['parentId']) && $f['parentId'] !== null && $f['parentId'] !== '' ? (string) $f['parentId'] : null;
            // 只认「主表字段」和「子表里的列」两层；挂在标签页等别的容器下面的按主表字段算
            if ($parent !== null && ($types[$parent] ?? '') !== 'subform') {
                $parent = null;
            }
            $settings = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
            $options = [];
            foreach ((is_array($settings['options'] ?? null) ? $settings['options'] : []) as $opt) {
                if (is_array($opt) && isset($opt['value']) && is_scalar($opt['value'])) {
                    $options[] = (string) $opt['value'];
                    $label = is_scalar($opt['label'] ?? null) ? trim((string) $opt['label']) : '';
                    if ($label !== '' && $label !== (string) $opt['value']) {
                        $this->optionLabels[$id][(string) $opt['value']] = $label;
                    }
                }
            }
            $maxLength = null;
            if ($type === 'input_text') {
                // 和表单服务 FormSubmittedValueChecker::textMaxLength 一个算法：
                // 只看 specialSettings.maxLength，没配按 50，不是数字或不大于 0 就是不限
                $raw = $settings['maxLength'] ?? 50;
                $raw = is_string($raw) ? trim($raw) : $raw;
                $maxLength = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
            }
            if ($type === 'select_data') {
                $strings = static fn (mixed $list): array => array_values(array_map(
                    static fn ($v): string => trim((string) $v),
                    array_filter(is_array($list) ? $list : [], 'is_scalar'),
                ));
                $this->picks[$id] = [
                    'system_id' => (int) ($settings['sourceSystemId'] ?? 0),
                    'column_id' => (int) ($settings['sourceColumnId'] ?? 0),
                    'multiple' => ($settings['allowMultiple'] ?? false) === true,
                    // 挑选以后格子里显示的字段：名称和字段 id 两份清单，一一对应
                    'display' => $strings($settings['formDisplayFields'] ?? null),
                    'display_ids' => $strings($settings['formDisplayFieldIds'] ?? null),
                ];
            }
            $this->fields[$id] = [
                'id' => $id,
                'code' => trim((string) ($f['code'] ?? '')) !== '' ? (string) $f['code'] : $id,
                'label' => (string) ($f['label'] ?? $id),
                'type' => $type,
                'parent' => $parent,
                'readonly' => (bool) ($f['readonly'] ?? false),
                'required' => (bool) ($f['required'] ?? false),
                'max_length' => $maxLength,
                'options' => $options,
                'format' => is_string($settings['format'] ?? null) ? $settings['format'] : '',
            ];
        }
    }

    public function has(string $id): bool
    {
        return isset($this->fields[$id]);
    }

    /** @return array{id: string, code: string, label: string, type: string, parent: string|null, readonly: bool, required: bool, max_length: int|null, options: list<string>, format: string}|null */
    public function get(string $id): ?array
    {
        return $this->fields[$id] ?? null;
    }

    /**
     * 「选择数据」字段指向哪里、显示什么；不是这种字段返回 null。
     *
     * @return array{system_id: int, column_id: int, multiple: bool, display: list<string>, display_ids: list<string>}|null
     */
    public function pick(string $id): ?array
    {
        return $this->picks[$id] ?? null;
    }

    /** 给人看的值：下拉、单选、多选换成选项的文字；别的字段、选项里已经没有的值，原样返回 */
    public function labelled(string $id, mixed $value): mixed
    {
        if (! isset($this->optionLabels[$id])) {
            return $value;
        }
        if (is_array($value)) {
            return array_is_list($value) ? array_map(fn (mixed $v): mixed => $this->labelled($id, $v), $value)
                : (is_scalar($value['value'] ?? null) && ! is_scalar($value['label'] ?? null) ? $this->labelled($id, $value['value']) : $value);
        }

        return is_scalar($value) && ! is_bool($value) ? $this->optionLabels[$id][(string) $value] ?? $value : $value;
    }

    /** 实际只读：自己只读，或者它所在的容器只读（页面保存、接口建单时服务端都不收它的值） */
    public function isLocked(string $id): bool
    {
        return isset($this->locked[$id]);
    }

    /** 主表里装数据的字段 @return list<array<string, mixed>> */
    public function rootFields(): array
    {
        return array_values(array_filter($this->fields, static fn (array $f): bool => $f['parent'] === null && ! in_array($f['type'], self::NON_DATA, true)));
    }

    /** 子表字段 @return list<array<string, mixed>> */
    public function subforms(): array
    {
        return array_values(array_filter($this->fields, static fn (array $f): bool => $f['type'] === 'subform' && $f['parent'] === null));
    }

    /** 某个子表里的列 @return list<array<string, mixed>> */
    public function columnsOf(string $subformId): array
    {
        return array_values(array_filter($this->fields, static fn (array $f): bool => $f['parent'] === $subformId && ! in_array($f['type'], self::NON_DATA, true)));
    }

    public function isSubform(string $id): bool
    {
        return ($this->fields[$id]['type'] ?? '') === 'subform' && $this->fields[$id]['parent'] === null;
    }

    /** 是不是主表里装数据的字段（生成条件、必须有值、以谁的名义这几处只认这种） */
    public function isRootData(string $id): bool
    {
        $f = $this->fields[$id] ?? null;

        return $f !== null && $f['parent'] === null && ! in_array($f['type'], self::NON_DATA, true);
    }

    /** 能不能当目标：主表里装数据、不是平台自己生成的 */
    public function isWritableRoot(string $id): bool
    {
        $f = $this->fields[$id] ?? null;

        return $f !== null && $f['parent'] === null
            && ! in_array($f['type'], self::NON_DATA, true)
            && ! in_array($f['type'], self::AUTO, true);
    }

    /**
     * 这个字段能不能由规则回写；不能的话返回原因（接在字段名后面读的半句话），能返回 null。
     * 要四条都满足：主表字段；实际只读（页面保存时服务端不收只读字段的值，用户编辑单据不会把回写的值盖回去，
     * 也表明这一项归程序管）；不是公式字段；类型在名单里。表单服务的内部回写入口按同样的四条再查一遍。
     */
    public function writebackProblem(string $id): ?string
    {
        $f = $this->fields[$id] ?? null;
        if ($f === null || $f['parent'] !== null || in_array($f['type'], self::NON_DATA, true)) {
            return '不在表单的主表里';
        }
        if (! in_array($f['type'], self::WRITEBACK_TYPES, true)) {
            return '这种字段不能回写（只能写单行文本、多行文本、数字、下拉、单选、日期）';
        }
        if (! isset($this->locked[$id])) {
            return '不是只读字段（回写只能写只读字段：请在表单设计器里把它设成只读）';
        }
        if (isset($this->formula[$id])) {
            return '是公式字段，不能回写';
        }
        // 存储标识要拼进数据库的路径里：只收字母开头、由字母数字下划线组成的
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $f['code']) !== 1) {
            return '的存储标识不是「字母开头、只含字母数字下划线」的写法，不能回写';
        }

        return null;
    }

    /** 是不是这张子表里装数据的列 */
    public function isColumnOf(string $subformId, string $id): bool
    {
        $f = $this->fields[$id] ?? null;

        return $f !== null && $this->isSubform($subformId) && $f['parent'] === $subformId
            && ! in_array($f['type'], self::NON_DATA, true);
    }

    /** 子表里的这一列能不能由程序填：是这张子表的列、装数据、不是平台自己生成的 */
    public function isWritableColumn(string $subformId, string $id): bool
    {
        return $this->isColumnOf($subformId, $id) && ! in_array($this->fields[$id]['type'], self::AUTO, true);
    }

    /**
     * 给人认一条记录用的一句话：有流水号用流水号，没有就用第一个有内容的单行文本；都没有是空串。
     *
     * @param  array<string, mixed>  $rootValues
     */
    public function recordTitle(array $rootValues): string
    {
        $fallback = '';
        foreach ($this->rootFields() as $field) {
            $value = $rootValues[$field['code']] ?? ($rootValues[$field['id']] ?? null);
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            if ($field['type'] === 'serial_number') {
                return mb_substr((string) $value, 0, 60);
            }
            if ($fallback === '' && $field['type'] === 'input_text') {
                $fallback = mb_substr((string) $value, 0, 60);
            }
        }

        return $fallback;
    }

    /** 给前端配规则用的清单 @return array{root: list<array<string, mixed>>, subforms: list<array<string, mixed>>} */
    public function toArray(): array
    {
        $pick = static fn (array $f): array => [
            'id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'],
            'readonly' => $f['readonly'], 'required' => $f['required'],
            'writable' => ! in_array($f['type'], self::AUTO, true),
            // 下拉、单选的选项：配生成条件时让人从里面挑，不用手敲
            'options' => array_values($f['options']),
        ];
        $subforms = [];
        foreach ($this->subforms() as $sf) {
            $subforms[] = ['id' => $sf['id'], 'label' => $sf['label'], 'columns' => array_map($pick, $this->columnsOf($sf['id']))];
        }

        return ['root' => array_map($pick, $this->rootFields()), 'subforms' => $subforms];
    }
}
