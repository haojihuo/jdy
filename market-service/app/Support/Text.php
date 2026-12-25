<?php

namespace App\Support;

/** 按字去结尾的标点。PHP 自带的 rtrim 按字节削，第二个参数写「。」会把「检」「上」「需」这类字切掉半个，变成乱码。 */
final class Text
{
    /** 内容本身是坏编码时原样返回 */
    public static function rtrim(string $value, string $chars): string
    {
        return $chars === '' ? $value : (preg_replace('/['.preg_quote($chars, '/').']+\z/u', '', $value) ?? $value);
    }
}
