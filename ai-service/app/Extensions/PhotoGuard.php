<?php

namespace App\Extensions;

use App\Tools\Definition\ToolDefinition;

/**
 * 照片地址里有没有带账号、令牌：只在这里判断，搭建、正式填表、批量都调它。
 * 以后新加收照片地址的入口，也调这里，并把入口接进 tests/Feature/ExtPhotoTest 的 doors()。
 */
final class PhotoGuard
{
    public const SAY = '照片地址里带了账号或令牌';

    /** 一个地址。平台自己的照片可以带限时签名，别处的不行；不是地址的一律不管 */
    public static function badUrl(string $v): bool
    {
        if (preg_match('#^\s*(?:(?:https?:)?//|/)#i', $v) !== 1) {
            return false;
        }

        return SecretScanner::hitUrl($v) || SecretScanner::afterHost($v, true);
    }

    /** 一堆内容里有没有不行的地址（搭建时用：试跑的内容、样例图） */
    public static function anyIn(mixed $v): bool
    {
        if (is_array($v)) {
            foreach ($v as $x) {
                if (self::anyIn($x)) {
                    return true;
                }
            }

            return false;
        }

        return is_string($v) && self::badUrl($v);
    }

    /**
     * 正式填表和批量：只看照片这几项，别的文字是用户的业务内容，不管。总开关关着时不查。
     *
     * @param  array<string, mixed>  $inputs
     */
    public static function bad(ToolDefinition $def, array $inputs): bool
    {
        if (! ExtName::enabled()) {
            return false;
        }
        foreach ($def->inputs as $p) {
            if (in_array($p->type, ['image', 'images', 'file', 'files'], true) && self::anyIn($inputs[$p->key] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
