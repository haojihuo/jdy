<?php

namespace Tests\Fixtures\Golden;

/**
 * 高风险单元格：0 / null / '' / '0'。Golden-02 去重按当前产品（DF-002）：
 * null ≡ ''，0 ≡ '0'，0 ≢ ''。
 */
final class HighRiskCells
{
    public const ZERO_INT = 0;

    public const ZERO_STR = '0';

    public const EMPTY = '';

    public const NIL = null;

    /**
     * @return list<array{label: string, value: mixed}>
     */
    public static function cases(): array
    {
        return [
            ['label' => 'null', 'value' => self::NIL],
            ['label' => 'empty', 'value' => self::EMPTY],
            ['label' => 'zero_int', 'value' => self::ZERO_INT],
            ['label' => 'zero_str', 'value' => self::ZERO_STR],
        ];
    }
}
