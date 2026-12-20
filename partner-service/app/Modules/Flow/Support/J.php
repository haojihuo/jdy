<?php

namespace App\Modules\Flow\Support;

/** JSON 列读写的小工具（库里一律存 UTF-8 不转义的 JSON 文本） */
final class J
{
    public static function enc(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<mixed> */
    public static function dec(?string $s, array $default = []): array
    {
        if ($s === null || $s === '') {
            return $default;
        }
        $v = json_decode($s, true);

        return is_array($v) ? $v : $default;
    }
}
