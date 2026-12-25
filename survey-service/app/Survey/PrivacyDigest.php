<?php

namespace App\Survey;

/**
 * 关掉「记录 IP / 设备信息」后，「限填一次」用的比对码（契约 product/68 §7）。
 * 按问卷加盐、不可还原，放在原来的 device_id / ip 列里，前缀 h: 和原值区分（设备标识不允许含冒号，伪造不出来）。
 */
final class PrivacyDigest
{
    public const PREFIX = 'h:';

    public static function make(int $surveyId, string $kind, string $value): string
    {
        return self::PREFIX.substr(hash_hmac('sha256', $surveyId.'|'.$kind.'|'.$value, (string) config('app.key')), 0, 40);
    }

    /** 能给人看的原值；比对码一律当没有 */
    public static function visible(?string $stored): ?string
    {
        return $stored === null || $stored === '' || str_starts_with($stored, self::PREFIX) ? null : $stored;
    }

    /** 判重时要比的两种写法：原值、比对码 @return list<string> */
    public static function candidates(int $surveyId, string $kind, string $value): array
    {
        return [$value, self::make($surveyId, $kind, $value)];
    }
}
