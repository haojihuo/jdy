<?php

namespace App\Support;

/**
 * 表单里的富文本字段保存前清理（安全整改 S05-03）：按字段定义找出 rich_text 字段，主表和子表的值都过一遍白名单。
 * 没有需要去掉的东西时值一个字都不变。已经存着的历史数据不动，读取时由各端在显示前清理。
 */
final class FormRichTextValues
{
    /**
     * 写入 Mongo 前调用。值的键可能是字段 code、name 或 id（和 FormNumberValueNormalizer 同一个口径）。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}  $values  [主表值, 子表值]
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    public static function clean(array $fieldSchema, array $values): array
    {
        [$root, $subforms] = $values;
        [$rootKeys, $columnKeys] = self::keys($fieldSchema);
        if ($rootKeys === [] && $columnKeys === []) {
            return $values;
        }
        if (is_array($root)) {
            $root = self::row($root, $rootKeys);
        }
        if (is_array($subforms)) {
            foreach ($subforms as $id => $rows) {
                if (is_array($rows) && $columnKeys !== []) {
                    $subforms[$id] = array_map(static fn (mixed $row): mixed => is_array($row) ? self::row($row, $columnKeys) : $row, $rows);
                }
            }
        }

        return [$root, $subforms];
    }

    /**
     * 表单定义：富文本字段的默认值也会直接进编辑器。
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function cleanDefinition(array $schema): array
    {
        foreach (is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [] as $i => $field) {
            $default = is_array($field) && ($field['type'] ?? '') === 'rich_text' ? ($field['specialSettings']['defaultValue'] ?? null) : null;
            if (is_string($default)) {
                $schema['fieldSchema'][$i]['specialSettings']['defaultValue'] = RichHtmlSanitizer::clean($default);
            }
        }

        return $schema;
    }

    /**
     * 富文本字段在主表、子表里可能用到的键。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array{0: array<string, true>, 1: array<string, true>}
     */
    private static function keys(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field) && is_scalar($field['id'] ?? null)) {
                $byId[trim((string) $field['id'])] = $field;
            }
        }
        $root = [];
        $columns = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field) || ($field['type'] ?? '') !== 'rich_text') {
                continue;
            }
            $inSubform = false;
            $parent = trim((string) ($field['parentId'] ?? ''));
            for ($i = 0; $parent !== '' && isset($byId[$parent]) && $i < 32; $i++) {
                if (($byId[$parent]['type'] ?? '') === 'subform') {
                    $inSubform = true;
                    break;
                }
                $parent = trim((string) ($byId[$parent]['parentId'] ?? ''));
            }
            foreach (['id', 'code', 'name'] as $attr) {
                $key = is_scalar($field[$attr] ?? null) ? trim((string) $field[$attr]) : '';
                if ($key !== '') {
                    $inSubform ? $columns[$key] = true : $root[$key] = true;
                }
            }
        }

        return [$root, $columns];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $keys
     * @return array<string, mixed>
     */
    private static function row(array $row, array $keys): array
    {
        foreach ($keys as $key => $_) {
            if (is_string($row[$key] ?? null)) {
                $row[$key] = RichHtmlSanitizer::clean($row[$key]);
            }
        }

        return $row;
    }
}
