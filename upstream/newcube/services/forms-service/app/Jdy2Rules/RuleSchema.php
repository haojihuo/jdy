<?php

namespace App\Jdy2Rules;

/**
 * jdy2 overlay（第四波 Z2）：从扁平 fieldSchema 里取「主表字段」（不在子表里、不是容器 / 装饰）。
 * 规则只引用主表字段（契约 G7）；字段按 code 引用。
 */
final class RuleSchema
{
    private const NON_VALUE_TYPES = ['subform', 'tabs', 'divider', 'query', 'relation_subtable', 'relation_data', 'group', 'grid'];

    public const TEXT_TYPES = ['input_text', 'text', 'textarea', 'input', 'phone', 'email', 'rich_text_plain'];

    public const NUMBER_TYPES = ['number', 'currency', 'percent'];

    public const DATE_TYPES = ['date_time', 'date', 'datetime', 'date_time_picker'];

    public const OPTION_TYPES = ['radio', 'select', 'checkbox', 'multi_select'];

    /** 唯一规则允许的字段类型（单值、可比较） */
    public const UNIQUE_TYPES = ['input_text', 'text', 'textarea', 'input', 'phone', 'email', 'number', 'currency', 'percent',
        'date_time', 'date', 'datetime', 'radio', 'select', 'serial_number', 'member_picker', 'department_picker'];

    /** @var array<string, array<string, mixed>> code => field */
    private array $root = [];

    public function __construct(array $fieldSchema)
    {
        $byId = [];
        foreach ($fieldSchema as $f) {
            if (is_array($f) && isset($f['id'])) {
                $byId[(string) $f['id']] = $f;
            }
        }
        foreach ($fieldSchema as $f) {
            if (! is_array($f)) {
                continue;
            }
            $code = trim((string) ($f['code'] ?? ''));
            $type = (string) ($f['type'] ?? '');
            if ($code === '' || str_starts_with($code, '_') || in_array($type, self::NON_VALUE_TYPES, true)) {
                continue;
            }
            if ($this->insideSubform($f, $byId)) {
                continue;
            }
            $this->root[$code] = $f;
        }
    }

    private function insideSubform(array $f, array $byId): bool
    {
        $seen = 0;
        $parent = (string) ($f['parentId'] ?? '');
        while ($parent !== '' && isset($byId[$parent]) && $seen++ < 32) {
            $p = $byId[$parent];
            if (in_array((string) ($p['type'] ?? ''), ['subform', 'relation_subtable'], true)) {
                return true;
            }
            $parent = (string) ($p['parentId'] ?? '');
        }

        return false;
    }

    public function has(string $code): bool
    {
        return isset($this->root[$code]);
    }

    public function type(string $code): string
    {
        return (string) ($this->root[$code]['type'] ?? '');
    }

    public function label(string $code): string
    {
        $l = trim((string) ($this->root[$code]['label'] ?? ''));

        return $l !== '' ? $l : $code;
    }

    public function field(string $code): ?array
    {
        return $this->root[$code] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function rootFields(): array
    {
        return $this->root;
    }

    public function isNumber(string $code): bool
    {
        return in_array($this->type($code), self::NUMBER_TYPES, true);
    }

    public function isDate(string $code): bool
    {
        return in_array($this->type($code), self::DATE_TYPES, true);
    }
}
