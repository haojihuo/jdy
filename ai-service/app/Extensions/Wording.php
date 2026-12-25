<?php

namespace App\Extensions;

/** 返回给用户的固定文案：总开关开着时「工具」「小工具」都叫「扩展」，关着原字不动。只给写死的文字用，不要套在用户起的名字上 */
final class Wording
{
    public static function of(string $text): string
    {
        return ExtName::enabled()
            ? strtr($text, ['「AI 小工具」' => '「扩展中心」', 'AI 小工具' => '扩展', '小工具' => '扩展', '工具' => '扩展'])
            : $text;
    }
}
