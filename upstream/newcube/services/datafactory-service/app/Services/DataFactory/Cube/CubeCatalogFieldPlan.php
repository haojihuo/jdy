<?php

namespace App\Services\DataFactory\Cube;

/**
 * Decide which CUBE catalog fields and preview-layout columns to append.
 * This class does not read or write a database.
 */
final class CubeCatalogFieldPlan
{
    /**
     * @param  list<array<string, mixed>>  $storedFields
     * @param  list<string>|null  $catalogSeenCodes  null when the source has no catalog_seen_codes key
     * @param  list<array<string, mixed>>  $liveFields
     * @param  array<string, mixed>  $previewLayout
     * @return array{
     *     applies: bool,
     *     legacy: bool,
     *     inserts: list<array{field_code: string, field_name: string, field_type: string, sort_no: int, table_type: string}>,
     *     catalog_seen_codes: list<string>|null,
     *     preview_layout: array<string, mixed>
     * }
     */
    public static function decide(
        string $sourceType,
        array $storedFields,
        ?array $catalogSeenCodes,
        array $liveFields,
        ?string $boundSubformId,
        array $previewLayout,
    ): array {
        if ($sourceType !== 'cube_menu') {
            return [
                'applies' => false,
                'legacy' => false,
                'inserts' => [],
                'catalog_seen_codes' => $catalogSeenCodes,
                'preview_layout' => $previewLayout,
            ];
        }

        $bound = self::normalizeSubformId($boundSubformId);
        $storedCodes = [];
        $maxSort = null;
        foreach ($storedFields as $row) {
            if (! is_array($row)) {
                continue;
            }
            $code = trim((string) ($row['field_code'] ?? ''));
            if ($code === '' || isset($storedCodes[$code])) {
                continue;
            }
            $storedCodes[$code] = true;
            if (isset($row['sort_no']) && is_numeric($row['sort_no'])) {
                $sort = (int) $row['sort_no'];
                $maxSort = $maxSort === null ? $sort : max($maxSort, $sort);
            }
        }

        $legacy = $catalogSeenCodes === null;
        $seenList = [];
        if ($legacy) {
            $seenList = array_keys($storedCodes);
        } else {
            foreach ($catalogSeenCodes as $code) {
                $code = trim((string) $code);
                if ($code !== '' && ! in_array($code, $seenList, true)) {
                    $seenList[] = $code;
                }
            }
        }
        $seenLookup = array_fill_keys($seenList, true);

        $inserts = [];
        $nextSort = $maxSort === null ? 0 : $maxSort + 1;
        foreach ($liveFields as $field) {
            if (! is_array($field) || ! self::inScope($field, $bound)) {
                continue;
            }
            $code = trim((string) ($field['field_code'] ?? ''));
            if ($code === '' || isset($storedCodes[$code]) || isset($seenLookup[$code])) {
                continue;
            }
            $table = (string) ($field['table_type'] ?? 'main') === 'sub' ? 'sub' : 'main';
            $name = trim((string) ($field['field_name'] ?? ''));
            if ($name === '') {
                $name = $code;
            }
            $type = trim((string) ($field['field_type'] ?? ''));
            if ($type === '') {
                $type = 'string';
            }
            $inserts[] = [
                'field_code' => $code,
                'field_name' => $name,
                'field_type' => $type,
                'sort_no' => $nextSort,
                'table_type' => $table,
            ];
            $seenLookup[$code] = true;
            $storedCodes[$code] = true;
            $nextSort++;
        }

        if ($legacy) {
            $updatedSeen = self::registrationSeenCodes($liveFields, $bound);
        } else {
            $updatedSeen = $seenList;
            foreach ($inserts as $row) {
                if (! in_array($row['field_code'], $updatedSeen, true)) {
                    $updatedSeen[] = $row['field_code'];
                }
            }
        }

        return [
            'applies' => true,
            'legacy' => $legacy,
            'inserts' => $inserts,
            'catalog_seen_codes' => $updatedSeen,
            'preview_layout' => self::appendLayout($previewLayout, $inserts),
        ];
    }

    /**
     * Codes that existed for this source at registration, including fields the user did not check.
     * Main fields, plus the bound subform only.
     *
     * @param  list<array<string, mixed>>  $available
     * @return list<string>
     */
    public static function registrationSeenCodes(array $available, ?string $boundSubformId): array
    {
        $bound = self::normalizeSubformId($boundSubformId);
        $out = [];
        $seen = [];
        foreach ($available as $field) {
            if (! is_array($field) || ! self::inScope($field, $bound)) {
                continue;
            }
            $code = trim((string) ($field['field_code'] ?? ''));
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $out[] = $code;
            $seen[$code] = true;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function inScope(array $field, ?string $boundSubformId): bool
    {
        $code = trim((string) ($field['field_code'] ?? ''));
        if ($code === '') {
            return false;
        }
        if ((string) ($field['table_type'] ?? 'main') !== 'sub') {
            return true;
        }
        if ($boundSubformId === null) {
            return false;
        }

        return trim((string) ($field['subform_id'] ?? '')) === $boundSubformId;
    }

    private static function normalizeSubformId(?string $boundSubformId): ?string
    {
        if ($boundSubformId === null) {
            return null;
        }
        $bound = trim($boundSubformId);

        return $bound === '' ? null : $bound;
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  list<array{field_code: string, field_name: string, field_type: string, sort_no: int, table_type: string}>  $inserts
     * @return array<string, mixed>
     */
    private static function appendLayout(array $layout, array $inserts): array
    {
        $keys = [];
        foreach (is_array($layout['column_keys'] ?? null) ? $layout['column_keys'] : [] as $key) {
            $key = trim((string) $key);
            if ($key !== '' && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        $display = is_array($layout['column_display_names'] ?? null) ? $layout['column_display_names'] : [];
        $main = [];
        foreach (is_array($layout['main_fields'] ?? null) ? $layout['main_fields'] : [] as $key) {
            $key = trim((string) $key);
            if ($key !== '' && ! in_array($key, $main, true)) {
                $main[] = $key;
            }
        }
        $sub = [];
        foreach (is_array($layout['sub_fields'] ?? null) ? $layout['sub_fields'] : [] as $key) {
            $key = trim((string) $key);
            if ($key !== '' && ! in_array($key, $sub, true)) {
                $sub[] = $key;
            }
        }
        $types = is_array($layout['table_types'] ?? null) ? $layout['table_types'] : [];
        $headers = [];
        if (isset($layout['header_rows'][0]) && is_array($layout['header_rows'][0])) {
            $headers = array_values($layout['header_rows'][0]);
        } elseif ($keys !== []) {
            foreach ($keys as $existing) {
                $headers[] = (string) ($display[$existing] ?? $existing);
            }
        }

        foreach ($inserts as $row) {
            $code = $row['field_code'];
            if (in_array($code, $keys, true)) {
                continue;
            }
            $keys[] = $code;
            if (! isset($display[$code]) || trim((string) $display[$code]) === '') {
                $display[$code] = $row['field_name'];
            }
            $isSub = $row['table_type'] === 'sub';
            if ($isSub) {
                if (! in_array($code, $sub, true)) {
                    $sub[] = $code;
                }
            } elseif (! in_array($code, $main, true)) {
                $main[] = $code;
            }
            if (! isset($types[$code])) {
                $types[$code] = $isSub ? 'sub' : 'main';
            }
            $headers[] = $row['field_name'];
        }

        $layout['column_keys'] = $keys;
        $layout['column_display_names'] = $display;
        $layout['main_fields'] = $main;
        $layout['sub_fields'] = $sub;
        $layout['table_types'] = $types;
        if (! isset($layout['header_rows']) || ! is_array($layout['header_rows'])) {
            $layout['header_rows'] = [$headers];
        } else {
            $layout['header_rows'][0] = $headers;
        }

        return $layout;
    }
}
