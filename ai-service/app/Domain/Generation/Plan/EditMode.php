<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\SessionPhase;
use App\Models\AiGenSession;

/**
 * 「直接改 / 先看方案」（契约 43 · 2.1）。生效模式只在这里算，前后端都不许自己算。
 *
 *  applicable = 相位 ∈ {ready, needs_fix, published} 且没有工作蓝图（流水线没在跑）
 *  不适用 → direct；客户选过 → 按选的；没选过 → 已发布 plan、没发布 direct
 */
final class EditMode
{
    public const DIRECT = 'direct';

    public const PLAN = 'plan';

    public const VALUES = [self::DIRECT, self::PLAN];

    /** 计划模式总开关 ai_models.plan.enabled（关掉 = 一律直接改，开关置灰） */
    public static function enabled(): bool
    {
        return (bool) config('ai_models.plan.enabled', true);
    }

    public static function applicable(AiGenSession $session): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $phase = $session->phaseOrDerived();
        $working = $session->working_json;

        return in_array($phase, [SessionPhase::Ready, SessionPhase::NeedsFix, SessionPhase::Published], true)
            && ! (is_array($working) && $working !== []);
    }

    public static function published(AiGenSession $session): bool
    {
        return (int) $session->target_system_app_id > 0 && (int) $session->published_blueprint_id > 0;
    }

    /** 客户没选过时的默认 */
    public static function default(AiGenSession $session): string
    {
        return self::published($session) ? self::PLAN : self::DIRECT;
    }

    public static function chosen(AiGenSession $session): ?string
    {
        $value = $session->edit_mode;

        return in_array($value, self::VALUES, true) ? $value : null;
    }

    public static function effective(AiGenSession $session): string
    {
        if (! self::applicable($session)) {
            return self::DIRECT;
        }

        return self::chosen($session) ?? self::default($session);
    }

    /** 给消息打标用：不适用的阶段（首次搭建、流水线进行中）不打标，气泡上不显示 */
    public static function tag(AiGenSession $session): ?string
    {
        return self::applicable($session) ? self::effective($session) : null;
    }

    /**
     * 对外结构：{value, chosen, default, applicable, reason}。
     * value 是此刻生效的模式；chosen 表示客户是否选过。
     *
     * @return array{value: string, chosen: bool, default: string, applicable: bool, reason: ?string}
     */
    public static function describe(AiGenSession $session): array
    {
        $applicable = self::applicable($session);

        return [
            'value' => self::effective($session),
            'chosen' => self::chosen($session) !== null,
            'default' => self::default($session),
            'applicable' => $applicable,
            'reason' => $applicable ? null : (self::enabled() ? '系统搭好以后才能切换' : '「先看方案」暂未开放'),
        ];
    }

    /** 已校验过的值写进会话（点开关、发消息顺带纠正） */
    public static function remember(AiGenSession $session, string $mode): void
    {
        if (! in_array($mode, self::VALUES, true)) {
            throw new \InvalidArgumentException('edit_mode 只收 direct 或 plan');
        }

        if ($session->edit_mode !== $mode) {
            AiGenSession::query()->whereKey($session->id)->update(['edit_mode' => $mode]);
            $session->edit_mode = $mode;
            $session->syncOriginalAttribute('edit_mode');
        }
    }
}
