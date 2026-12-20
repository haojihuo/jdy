<?php

namespace App\Billing\Points;

/**
 * 统一点数的开关和「老计量项怎么处理」（config/points.php）。
 */
final class PointsMode
{
    public const METER = 'points';

    public static function on(): bool
    {
        return (bool) config('points.enabled', false);
    }

    /** 这个老计量项在点数模式下折成哪个动作；null = 不折 */
    public static function translate(string $meterKey): ?string
    {
        if (! self::on()) {
            return null;
        }
        $a = config('points.translate.'.$meterKey);

        return is_string($a) && $a !== '' ? $a : null;
    }

    /** 老计量项里价目表写明「不收」的那一类（ref_type，如验证码短信 sms_verification）：照老计量项记，不折点 */
    public static function freeRef(string $meterKey, mixed $refType): bool
    {
        return is_string($refType) && in_array($refType, (array) config('points.free_ref_types.'.$meterKey, []), true);
    }

    /** 只记账、不限额的老计量项（ai_points） */
    public static function costOnly(string $meterKey): bool
    {
        return self::on() && in_array($meterKey, (array) config('points.cost_only', []), true);
    }

    /**
     * ai_points 记账里认得出的定额动作（官网 AI 起稿 / 改写、隐患识别）。
     *
     * @param  array<string, mixed>  $in  commit 的入参（ref_type、detail.model）
     */
    public static function aiPointsAction(array $in): ?string
    {
        if (! self::on()) {
            return null;
        }
        $ref = (string) ($in['ref_type'] ?? '');
        $byRef = (array) config('points.ai_points_actions.ref_type', []);
        if ($ref !== '' && isset($byRef[$ref])) {
            return (string) $byRef[$ref];
        }
        $model = is_array($in['detail'] ?? null) ? (string) ($in['detail']['model'] ?? '') : '';
        $byModel = (array) config('points.ai_points_actions.model', []);

        return $model !== '' && isset($byModel[$model]) ? (string) $byModel[$model] : null;
    }

    /** 不扣点动作的防滥用上限（-1 不限）；不是这类计量项返回 null */
    public static function freeCap(string $meterKey, ?string $edition): ?int
    {
        if (! self::on()) {
            return null;
        }
        $caps = config('points.free_caps.'.$meterKey);
        if (! is_array($caps)) {
            return null;
        }

        return (int) ($caps[$edition ?? ''] ?? $caps['default'] ?? -1);
    }

    /** @return list<string> */
    public static function legacyHidden(): array
    {
        return self::on() ? array_values((array) config('points.legacy_hidden', [])) : [];
    }
}
