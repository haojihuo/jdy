<?php

namespace App\Services\Flow;

/**
 * ????????????
 * - ???? select_field_codes / selectFieldCodes????? null?? null??????????????????????
 * - ??????????[] ????????????????????
 * - ?????????????
 */
final class InputFieldSelection
{
    /**
     * @param  array<string, mixed>  $config
     * @return list<string>|null
     */
    public static function forStorage(array $config): ?array
    {
        if (array_key_exists('select_field_codes', $config) && is_array($config['select_field_codes'])) {
            $raw = $config['select_field_codes'];
        } elseif (array_key_exists('selectFieldCodes', $config) && is_array($config['selectFieldCodes'])) {
            $raw = $config['selectFieldCodes'];
        } else {
            return null;
        }

        $fields = [];
        foreach ($raw as $item) {
            if (is_array($item) || is_object($item)) {
                continue;
            }
            $fields[] = (string) $item;
        }

        return array_values(array_filter($fields));
    }

    /**
     * @param  list<string>|null  $stored
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function applyToClientConfig(?array $stored, array $config): array
    {
        unset($config['selectFieldCodes']);
        if (is_array($stored)) {
            $config['select_field_codes'] = array_values(array_map(static fn ($value) => (string) $value, $stored));

            return $config;
        }

        unset($config['select_field_codes']);

        return $config;
    }
}
