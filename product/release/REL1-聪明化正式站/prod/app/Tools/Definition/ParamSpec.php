<?php

namespace App\Tools\Definition;

/**
 * 一个入参或出参的定义。
 *
 * key 在提示词模板里以 {{key}} 引用；type 决定入参怎么展平给模型、出参怎么收口写回字段。
 */
final class ParamSpec
{
    public const TYPES = [
        'text', 'long_text', 'number', 'date', 'datetime', 'boolean',
        'enum', 'multi_enum',
        'image', 'images', 'file', 'files',
        'table', 'record', 'member', 'department', 'json',
    ];

    public const TYPE_LABELS = [
        'text' => '短文本', 'long_text' => '长文本', 'number' => '数字', 'date' => '日期', 'datetime' => '日期时间',
        'boolean' => '是否', 'enum' => '单选', 'multi_enum' => '多选', 'image' => '图片', 'images' => '多张图片',
        'file' => '文件', 'files' => '多个文件', 'table' => '明细表', 'record' => '关联记录', 'member' => '成员',
        'department' => '部门', 'json' => '整张表单',
    ];

    /** 出参不允许的类型（模型给不出来 / 没法写回）。record=关联记录：第四批起前端按标题对源表实例写回 */
    public const OUTPUT_FORBIDDEN = ['image', 'images', 'file', 'files', 'json'];

    /**
     * 天然属于「判断」的出参类型（业务方案 §4.3 L3/L4）：选项 / 是否 本质上是在定性、定级，
     * 不论模型把握度多高，对照卡默认不勾、不允许直接写入。创建者可以把文本类出参手动标成判断类，
     * 但不能把这些类型改成非判断类。
     */
    public const JUDGEMENT_TYPES = ['enum', 'multi_enum', 'boolean'];

    /**
     * @param  list<string>  $enum
     * @param  list<ParamSpec>  $item
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type,
        public readonly bool $required = false,
        public readonly string $description = '',
        public readonly array $enum = [],
        public readonly array $item = [],
        public readonly mixed $default = null,
        public readonly bool $judgement = false,
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $errors  收集错误（不抛，让调用方一次报全）
     */
    public static function fromArray(array $raw, string $where, array &$errors, bool $isOutput = false, int $depth = 0): ?self
    {
        $key = trim((string) ($raw['key'] ?? ''));
        $label = trim((string) ($raw['label'] ?? ''));
        $type = trim((string) ($raw['type'] ?? ''));

        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
            $errors[] = "{$where}：参数标识「{$key}」须为小写字母开头、仅含小写字母 / 数字 / 下划线、不超过 32 位";
        }
        if ($label === '') {
            $errors[] = "{$where}：参数「{$key}」缺少名称";
        }
        if (! in_array($type, self::TYPES, true)) {
            $errors[] = "{$where}：参数「{$key}」类型「{$type}」不支持";
        }
        if ($isOutput && in_array($type, self::OUTPUT_FORBIDDEN, true)) {
            $errors[] = "{$where}：出参「{$label}」不能是「".(self::TYPE_LABELS[$type] ?? $type).'」类型';
        }

        $enum = [];
        if (in_array($type, ['enum', 'multi_enum'], true)) {
            foreach ((array) ($raw['enum'] ?? $raw['options'] ?? []) as $opt) {
                $value = is_array($opt) ? ($opt['label'] ?? $opt['value'] ?? '') : $opt;
                $value = trim((string) $value);
                if ($value !== '' && ! in_array($value, $enum, true)) {
                    $enum[] = $value;
                }
            }
            if ($enum === [] && $isOutput && empty($raw['dynamic_enum'])) {
                $errors[] = "{$where}：选项类出参「{$label}」至少要有一个选项";
            }
        }

        $item = [];
        if ($type === 'table') {
            if ($depth > 0) {
                $errors[] = "{$where}：明细表「{$label}」里不能再嵌明细表";
            } else {
                $seen = [];
                foreach ((array) ($raw['item'] ?? $raw['columns'] ?? []) as $i => $col) {
                    if (! is_array($col)) {
                        continue;
                    }
                    $spec = self::fromArray($col, "{$where}·明细表「{$label}」第 ".($i + 1).' 列', $errors, $isOutput, $depth + 1);
                    if ($spec !== null) {
                        if (isset($seen[$spec->key])) {
                            $errors[] = "{$where}：明细表「{$label}」列标识「{$spec->key}」重复";
                        }
                        $seen[$spec->key] = true;
                        $item[] = $spec;
                    }
                }
                if ($item === []) {
                    $errors[] = "{$where}：明细表「{$label}」至少要有一列";
                }
            }
        }

        if ($key === '' || $type === '') {
            return null;
        }

        $safeType = in_array($type, self::TYPES, true) ? $type : 'text';

        return new self(
            key: $key,
            label: $label !== '' ? $label : $key,
            type: $safeType,
            required: (bool) ($raw['required'] ?? false),
            description: trim((string) ($raw['description'] ?? '')),
            enum: $enum,
            item: $item,
            default: $raw['default'] ?? null,
            // 选项 / 是否 强制为判断类；其它类型按创建者标记
            judgement: $isOutput && (in_array($safeType, self::JUDGEMENT_TYPES, true) || (bool) ($raw['judgement'] ?? false)),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            'description' => $this->description,
        ];
        if ($this->enum !== []) {
            $out['enum'] = $this->enum;
        }
        if ($this->item !== []) {
            $out['item'] = array_map(static fn (ParamSpec $p): array => $p->toArray(), $this->item);
        }
        if ($this->default !== null) {
            $out['default'] = $this->default;
        }
        if ($this->judgement) {
            $out['judgement'] = true;
        }

        return $out;
    }

    public function isImage(): bool
    {
        return $this->type === 'image' || $this->type === 'images';
    }

    public function isFile(): bool
    {
        return $this->type === 'file' || $this->type === 'files';
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }
}
