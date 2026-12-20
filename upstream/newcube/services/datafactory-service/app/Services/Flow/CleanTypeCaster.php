<?php

namespace App\Services\Flow;

/**
 * 清洗节点输出列类型转换（与前端预览语义一致）。
 */
final class CleanTypeCaster
{
    public function cast(mixed $value, string $type): mixed
    {
        $t = strtolower(trim($type));
        if ($value === null) {
            return null;
        }

        return match ($t) {
            'int', 'integer' => $this->toInt($value),
            'decimal', 'float', 'double', 'number', 'numeric' => $this->toDecimal($value),
            'bool', 'boolean' => $this->toBool($value),
            'date' => $this->toDateString($value),
            'time' => $this->toTimeString($value),
            'datetime', 'timestamp' => $this->toDateTimeString($value),
            'array' => $this->toArray($value),
            'json' => $this->toJson($value),
            default => $this->toString($value),
        };
    }

    /**
     * Cast for MySQL insert: empty and illegal values become null (never the raw invalid string).
     * Boolean is stored as 0/1.
     */
    public function castForMysql(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return null;
        }
        $t = FieldTypeToMysql::normalize($type);

        return match ($t) {
            FieldTypeToMysql::TYPE_INTEGER => $this->toInt($value),
            FieldTypeToMysql::TYPE_NUMBER => $this->toDecimal($value),
            FieldTypeToMysql::TYPE_BOOLEAN => $this->toBoolStrict($value),
            FieldTypeToMysql::TYPE_DATE => $this->toDateStringStrict($value),
            FieldTypeToMysql::TYPE_TIME => $this->toTimeString($value),
            FieldTypeToMysql::TYPE_DATETIME => $this->toDateTimeStringStrict($value),
            FieldTypeToMysql::TYPE_JSON => $this->toJsonStrict($value),
            FieldTypeToMysql::TYPE_TEXT => $this->toString($value),
            default => $this->toString($value),
        };
    }

    private function toString(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return trim((string) $value);
    }

    private function toInt(mixed $value): ?int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_numeric($value)) {
            return (int) round((float) $value);
        }
        $s = trim((string) $value);
        if ($s === '' || ! is_numeric($s)) {
            return null;
        }

        return (int) round((float) $s);
    }

    private function toDecimal(mixed $value): ?float
    {
        if (is_bool($value)) {
            return $value ? 1.0 : 0.0;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $s = trim((string) $value);
        if ($s === '' || ! is_numeric($s)) {
            return null;
        }

        return (float) $s;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return ((float) $value) != 0.0;
        }
        $s = strtolower(trim((string) $value));

        return in_array($s, ['1', 'true', 'yes', 'y', 'on'], true);
    }

    private function toDateString(mixed $value): ?string
    {
        $s = trim($this->scalarToString($value));
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);

        return $ts !== false ? date('Y-m-d', $ts) : $s;
    }

    private function toDateStringStrict(mixed $value): ?string
    {
        $s = trim($this->scalarToString($value));
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);

        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    private function toDateTimeString(mixed $value): ?string
    {
        $s = trim($this->scalarToString($value));
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);

        return $ts !== false ? date('Y-m-d H:i:s', $ts) : $s;
    }

    private function toDateTimeStringStrict(mixed $value): ?string
    {
        $s = trim($this->scalarToString($value));
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);

        return $ts !== false ? date('Y-m-d H:i:s', $ts) : null;
    }

    private function toTimeString(mixed $value): ?string
    {
        $s = trim($this->scalarToString($value));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $s) === 1) {
            $parts = explode(':', $s);
            $h = str_pad($parts[0], 2, '0', STR_PAD_LEFT);
            $m = str_pad($parts[1], 2, '0', STR_PAD_LEFT);
            $sec = isset($parts[2]) ? str_pad($parts[2], 2, '0', STR_PAD_LEFT) : '00';

            return $h.':'.$m.':'.$sec;
        }
        $ts = strtotime($s);

        return $ts !== false ? date('H:i:s', $ts) : null;
    }

    /**
     * Recognized boolean tokens only; garbage => null.
     */
    private function toBoolStrict(mixed $value): ?int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return ((float) $value) != 0.0 ? 1 : 0;
        }
        $s = strtolower(trim((string) $value));
        if (in_array($s, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return 1;
        }
        if (in_array($s, ['0', 'false', 'no', 'n', 'off'], true)) {
            return 0;
        }

        return null;
    }

    private function toJsonStrict(mixed $value): ?string
    {
        if (is_string($value)) {
            $trim = trim($value);
            if ($trim === '') {
                return null;
            }
            json_decode($trim);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $trim;
            }

            return null;
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);

        return $json === false ? null : $json;
    }

    private function scalarToString(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return '';
        }

        return (string) $value;
    }

    /**
     * @return list<mixed>|array<string, mixed>|null
     */
    private function toArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return [];
        }
        $dec = json_decode($s, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($dec)) {
            return $dec;
        }

        return array_values(array_filter(array_map('trim', explode(',', $s)), fn ($x) => $x !== ''));
    }

    private function toJson(mixed $value): ?string
    {
        if (is_string($value)) {
            json_decode($value);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $value;
            }
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
