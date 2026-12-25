<?php

namespace App\Survey;

use App\Models\Survey;

/**
 * 问卷草稿的版本号：内容的 sha1，现算不存。编辑页保存时带回来，对不上说明别处改过。
 * 不能用 updated_at：每收一份答卷它都会变。
 * MySQL 的 JSON 列会重排键、把 60.0 存成 60，所以先规范化再算，保证「刚保存」和「重新读出来」一样。
 */
final class SurveyRev
{
    public static function of(Survey $s): string
    {
        return self::hash(['schema' => $s->schema, 'settings' => $s->settings]);
    }

    /** @param  array<string, mixed>|null  $schema */
    public static function ofSchema(?array $schema): string
    {
        return self::hash($schema ?? []);
    }

    /** @param  array<mixed>  $data */
    public static function hash(array $data): string
    {
        $plain = json_decode((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), true);

        return sha1((string) json_encode(self::sort($plain), JSON_UNESCAPED_UNICODE));
    }

    private static function sort(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(self::sort(...), $v);
    }
}
