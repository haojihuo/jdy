<?php

namespace App\Services\Flow;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

/**
 * Standard field types to MySQL column types, plus source-type aliases.
 *
 * Standard: string | text | integer | number | date | time | datetime | boolean | json
 */
final class FieldTypeToMysql
{
    public const TYPE_STRING = 'string';

    public const TYPE_TEXT = 'text';

    public const TYPE_INTEGER = 'integer';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DATE = 'date';

    public const TYPE_TIME = 'time';

    public const TYPE_DATETIME = 'datetime';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_JSON = 'json';

    /** @var list<string> */
    private const CODE_LIKE_NEEDLES = [
        "\u{624b}\u{673a}\u{53f7}",
        "\u{8eab}\u{4efd}\u{8bc1}",
        "\u{8ba2}\u{5355}\u{7f16}\u{53f7}",
        "\u{4ea7}\u{54c1}\u{7f16}\u{7801}",
        "\u{5b66}\u{53f7}",
        "\u{5408}\u{540c}\u{7f16}\u{53f7}",
    ];

    /**
     * Map any stored / inferred / UI type to a standard field_type.
     */
    public static function normalize(string $raw): string
    {
        $t = strtolower(trim($raw));
        if ($t === '') {
            return self::TYPE_STRING;
        }

        return match ($t) {
            'text', 'longtext', 'mediumtext', 'tinytext', 'clob' => self::TYPE_TEXT,
            'int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint' => self::TYPE_INTEGER,
            'number', 'decimal', 'numeric', 'float', 'double', 'real', 'money', 'percent', 'currency' => self::TYPE_NUMBER,
            'date' => self::TYPE_DATE,
            'time' => self::TYPE_TIME,
            'datetime', 'timestamp' => self::TYPE_DATETIME,
            'bool', 'boolean', 'bit' => self::TYPE_BOOLEAN,
            'json', 'array', 'object' => self::TYPE_JSON,
            default => self::TYPE_STRING,
        };
    }

    /**
     * File import inferred_type: int/bool and empty samples.
     */
    public static function normalizeInferredFileType(?string $raw): string
    {
        $t = strtolower(trim((string) $raw));
        if ($t === '') {
            return self::TYPE_STRING;
        }

        return self::normalize($t);
    }

    public static function looksLikeCodeField(string $label, string $field = ''): bool
    {
        $hay = $label."\n".$field;
        foreach (self::CODE_LIKE_NEEDLES as $needle) {
            if ($needle !== '' && mb_strpos($hay, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identifiers (phone, id card, order no, ...) stay varchar even if upstream is numeric.
     */
    public static function applyCodeLikeOverride(string $fieldType, string $label, string $field = ''): string
    {
        $norm = self::normalize($fieldType);
        if (! self::looksLikeCodeField($label, $field)) {
            return $norm;
        }
        if (in_array($norm, [self::TYPE_INTEGER, self::TYPE_NUMBER], true)) {
            return self::TYPE_STRING;
        }

        return $norm;
    }

    public static function mysqlType(string $fieldType): string
    {
        return match (self::normalize($fieldType)) {
            self::TYPE_TEXT => 'text',
            self::TYPE_INTEGER => 'bigint',
            self::TYPE_NUMBER => 'decimal(18,4)',
            self::TYPE_DATE => 'date',
            self::TYPE_TIME => 'time',
            self::TYPE_DATETIME => 'datetime',
            self::TYPE_BOOLEAN => 'tinyint(1)',
            self::TYPE_JSON => 'json',
            default => 'varchar(255)',
        };
    }

    public static function fieldLength(string $fieldType): ?int
    {
        return match (self::normalize($fieldType)) {
            self::TYPE_STRING => 255,
            self::TYPE_NUMBER => 18,
            default => null,
        };
    }

    public static function fieldScale(string $fieldType): ?int
    {
        return self::normalize($fieldType) === self::TYPE_NUMBER ? 4 : null;
    }

    public static function comment(string $label): string
    {
        $s = str_replace('`', '', $label);
        $s = trim($s);
        if ($s === '') {
            $s = 'col';
        }

        return Str::limit($s, 255, '');
    }

    public static function addColumn(Blueprint $table, string $physicalColumn, string $fieldType, string $label): void
    {
        $comment = self::comment($label);
        $col = match (self::normalize($fieldType)) {
            self::TYPE_TEXT => $table->text($physicalColumn),
            self::TYPE_INTEGER => $table->bigInteger($physicalColumn),
            self::TYPE_NUMBER => $table->decimal($physicalColumn, 18, 4),
            self::TYPE_DATE => $table->date($physicalColumn),
            self::TYPE_TIME => $table->time($physicalColumn),
            self::TYPE_DATETIME => $table->dateTime($physicalColumn),
            self::TYPE_BOOLEAN => $table->boolean($physicalColumn),
            self::TYPE_JSON => $table->json($physicalColumn),
            default => $table->string($physicalColumn, 255),
        };
        $col->nullable()->comment($comment);
    }
}
