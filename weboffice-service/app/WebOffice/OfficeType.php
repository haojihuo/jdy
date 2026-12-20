<?php

namespace App\WebOffice;

/**
 * 扩展名 → WebOffice 组件（w 文字 / s 表格 / p 演示 / f pdf）。与 SDK 的 OfficeType 枚举一致。
 */
final class OfficeType
{
    private const MAP = [
        'doc' => 'w', 'docx' => 'w', 'dot' => 'w', 'dotx' => 'w', 'wps' => 'w', 'wpt' => 'w', 'rtf' => 'w', 'txt' => 'w', 'odt' => 'w',
        'xls' => 's', 'xlsx' => 's', 'xlsm' => 's', 'xlt' => 's', 'xltx' => 's', 'et' => 's', 'ett' => 's', 'csv' => 's', 'ods' => 's',
        'ppt' => 'p', 'pptx' => 'p', 'pot' => 'p', 'potx' => 'p', 'pps' => 'p', 'ppsx' => 'p', 'dps' => 'p', 'dpt' => 'p', 'odp' => 'p',
        'pdf' => 'f',
    ];

    public static function fromName(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return self::MAP[$ext] ?? null;
    }

    /** @return list<string> */
    public static function extensions(): array
    {
        return array_keys(self::MAP);
    }

    public static function mime(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pdf' => 'application/pdf',
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            default => 'application/octet-stream',
        };
    }
}
