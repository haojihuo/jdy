<?php

namespace App\Extensions;

/** 「扩展中心 / AI 小工具」的叫法：跟着总开关走，文字只从这里取 */
final class ExtName
{
    public static function enabled(): bool
    {
        return (bool) config('extensions.enabled', false);
    }

    /** 地方的名字 */
    public static function center(): string
    {
        return self::enabled() ? '扩展中心' : 'AI 小工具';
    }

    /** 单个的叫法 */
    public static function item(): string
    {
        return self::enabled() ? '扩展' : '小工具';
    }

    /** @return array{enabled: bool, chat: bool, mobile: bool, name: string, item: string} 接口 meta.ext */
    public static function meta(): array
    {
        $on = self::enabled();

        return [
            'enabled' => $on,
            'chat' => $on && (bool) config('extensions.chat', false),
            'mobile' => $on && (bool) config('extensions.mobile', false),
            'name' => self::center(),
            'item' => self::item(),
        ];
    }
}
