<?php

namespace App\Domain\CompanyCert;

class CompanyCertTypeOptions
{
    /** @var list<string> */
    public const OPTIONS = [
        '国有企业',
        '集体企业',
        '私营企业',
        '混合所有制企业',
        '外商投资企业',
        '个人独资企业',
        '合伙企业',
        '有限责任公司',
        '股份有限公司',
        '股份制企业',
        '联营企业',
        '非公司制企业',
        '港、澳、台商投资企业',
        '无限公司',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return self::OPTIONS;
    }

    public static function isValid(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return true;
        }

        return in_array(trim($value), self::OPTIONS, true);
    }
}
