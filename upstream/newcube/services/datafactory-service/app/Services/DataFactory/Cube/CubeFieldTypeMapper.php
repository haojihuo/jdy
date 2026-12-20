<?php

namespace App\Services\DataFactory\Cube;

/**
 * Flatten CUBE fieldSchema to data-factory columns and cell values.
 * Subform containers are skipped; their child fields become table_type=sub columns.
 */
final class CubeFieldTypeMapper
{
    public const SUBFORM_CODE_SEP = '__';

    /** Layout / container types: not data columns */
    private const SKIP_TYPES = [
        'divider',
        'tabs',
        'subform',
        'child_table',
        'query',
        'group',
        'collapse',
        'html',
        'button',
        'static_text',
        'description',
    ];

    /**
     * @param  list<array<string, mixed>>  $fieldSchema
     * @return list<array{
     *   field_code: string,
     *   field_name: string,
     *   field_type: string,
     *   original_name: string,
     *   cube_type: string,
     *   table_type: 'main'|'sub',
     *   subform_id: string|null,
     *   subform_code: string|null,
     *   subform_name: string|null,
     *   cube_field_id: string|null
     * }>
     */
    public function flattenFields(array $fieldSchema): array
    {
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $id = trim((string) ($field['id'] ?? ''));
            if ($id !== '') {
                $byId[$id] = $field;
            }
        }

        $sorted = array_values(array_filter($fieldSchema, 'is_array'));
        usort($sorted, static function (array $a, array $b): int {
            return ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0));
        });

        $out = [];
        $seenCodes = [];
        foreach ($sorted as $field) {
            $type = strtolower(trim((string) ($field['type'] ?? '')));
            if ($type === '' || in_array($type, self::SKIP_TYPES, true)) {
                continue;
            }
            $parentId = isset($field['parentId']) && $field['parentId'] !== null && $field['parentId'] !== ''
                ? (string) $field['parentId']
                : null;
            $subform = $this->findSubformAncestor($parentId, $byId);

            $storage = $this->resolveStorageCode($field);
            $fieldId = trim((string) ($field['id'] ?? ''));
            if ($storage === '') {
                $storage = $fieldId;
            }
            if ($storage === '') {
                continue;
            }

            $code = $storage;
            $subformId = null;
            $subformCode = null;
            $subformName = null;
            if ($subform !== null) {
                $subformId = trim((string) ($subform['id'] ?? ''));
                $subformCode = $this->resolveStorageCode($subform);
                if ($subformCode === '') {
                    $subformCode = $subformId;
                }
                $subLabel = trim((string) ($subform['label'] ?? ''));
                $subformName = $subLabel !== '' ? $subLabel : $subformCode;
                $code = $this->prefixedSubformCode($subformCode, $storage);
            }

            if ($code === '' || isset($seenCodes[$code])) {
                continue;
            }
            $seenCodes[$code] = true;

            $label = trim((string) ($field['label'] ?? ''));
            $format = $this->readFormat($field);
            $out[] = [
                'field_code' => $code,
                'field_name' => $label !== '' ? $label : $storage,
                'field_type' => $this->mapFieldType($type, $format),
                'original_name' => $storage,
                'cube_type' => $type,
                'table_type' => $subform !== null ? 'sub' : 'main',
                'subform_id' => $subformId !== '' ? $subformId : null,
                'subform_code' => $subformCode !== '' ? $subformCode : null,
                'subform_name' => $subformName,
                'cube_field_id' => $fieldId !== '' ? $fieldId : null,
            ];
        }

        return $out;
    }

    public function prefixedSubformCode(string $subformCode, string $childCode): string
    {
        $joined = $subformCode.self::SUBFORM_CODE_SEP.$childCode;
        if (strlen($joined) <= 64) {
            return $joined;
        }

        return substr($joined, 0, 64);
    }

    public function mapFieldType(string $cubeType, ?string $format = null): string
    {
        $t = strtolower(trim($cubeType));

        return match ($t) {
            'number', 'money', 'percent', 'currency', 'integer', 'decimal' => 'number',
            'textarea', 'rich_text' => 'text',
            'date' => 'date',
            'time' => 'time',
            'date_time' => $this->dateTimeHasClock($format) ? 'datetime' : 'date',
            'datetime' => 'datetime',
            'date_range', 'checkbox', 'multi_select', 'attachment', 'image_upload', 'subform',
            'member_multi', 'department_multi' => 'json',
            'member_picker', 'department_picker',
            'input_text', 'radio', 'select', 'select_data', 'serial_number' => 'string',
            default => 'string',
        };
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function readFormat(array $field): ?string
    {
        $ss = $field['specialSettings'] ?? $field['special_settings'] ?? null;
        if (! is_array($ss)) {
            return null;
        }
        if (! isset($ss['format'])) {
            return null;
        }
        $fmt = trim((string) $ss['format']);

        return $fmt !== '' ? $fmt : null;
    }

    /**
     * Default CUBE date_time format is YYYY-MM-DD (date). Clock tokens => datetime.
     */
    private function dateTimeHasClock(?string $format): bool
    {
        if ($format === null || trim($format) === '') {
            return false;
        }
        $f = $format;

        return (bool) preg_match("/HH|hh|mm|ss|A|a|H:m|\u{65f6}|\u{5206}|\u{79d2}/", $f);
    }

    /**
     * Flatten a CUBE root_values cell: member/dept use name; arrays/attachments become strings.
     */
    public function flattenCell(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_string($value)) {
            return $value;
        }
        if (! is_array($value)) {
            return (string) $value;
        }
        if ($value === []) {
            return '';
        }
        if (! array_is_list($value)) {
            return $this->flattenAssocObject($value);
        }

        $parts = [];
        foreach ($value as $item) {
            $flat = $this->flattenCell($item);
            if ($flat === null || $flat === '') {
                continue;
            }
            $parts[] = is_scalar($flat) ? (string) $flat : json_encode($flat, JSON_UNESCAPED_UNICODE);
        }

        return implode("\u{3001}", $parts);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function resolveStorageCode(array $field): string
    {
        $code = trim((string) ($field['code'] ?? ''));
        if ($code !== '') {
            return $code;
        }

        return trim((string) ($field['name'] ?? ''));
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     * @return array<string, mixed>|null
     */
    private function findSubformAncestor(?string $parentId, array $byId): ?array
    {
        $pid = $parentId;
        $guard = 0;
        while ($pid !== null && isset($byId[$pid]) && $guard < 32) {
            $guard++;
            $type = strtolower(trim((string) ($byId[$pid]['type'] ?? '')));
            if ($type === 'subform' || $type === 'child_table') {
                return $byId[$pid];
            }
            $next = $byId[$pid]['parentId'] ?? null;
            $pid = $next !== null && $next !== '' ? (string) $next : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    private function flattenAssocObject(array $obj): string
    {
        foreach (['name', 'label', 'title', 'filename', 'origin_filename', 'file_name'] as $key) {
            if (! array_key_exists($key, $obj)) {
                continue;
            }
            $v = $obj[$key];
            if (is_string($v) || is_numeric($v)) {
                $s = trim((string) $v);
                if ($s !== '') {
                    return $s;
                }
            }
        }

        $snapshot = $obj['displaySnapshot'] ?? null;
        if (is_array($snapshot) && $snapshot !== []) {
            $vals = [];
            foreach ($snapshot as $v) {
                if (is_scalar($v) && trim((string) $v) !== '') {
                    $vals[] = (string) $v;
                }
            }
            if ($vals !== []) {
                return implode("\u{3001}", $vals);
            }
        }

        if (isset($obj['url']) && is_string($obj['url']) && $obj['url'] !== '') {
            return $obj['url'];
        }

        $json = json_encode($obj, JSON_UNESCAPED_UNICODE);

        return is_string($json) ? $json : '';
    }
}
