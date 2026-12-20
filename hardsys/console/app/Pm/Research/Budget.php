<?php

namespace App\Pm\Research;

use App\Models\HsPmSession;

/**
 * 保险丝（方案 §3.1b 第 6 条）：不是目标值，只防失控。单次研究 ≤ 2000 次检索 / ≤ 60 分钟 / token 上限。
 */
final class Budget
{
    public const DEFAULT = ['max_searches' => 2000, 'max_minutes' => 60, 'max_tokens' => 4_000_000, 'max_loops' => 400];

    public static function of(HsPmSession $s): array
    {
        return array_merge(self::DEFAULT, (array) ($s->budget ?? []));
    }

    /** 返回超限原因，没超返回 null。 */
    public static function exceeded(HsPmSession $s): ?string
    {
        $b = self::of($s);
        $st = $s->statsArray();
        $fresh = $s->fresh();
        if ($fresh !== null && $fresh->status === 'stopped') {
            return '用户已停止';
        }
        if (($st['searches'] ?? 0) >= $b['max_searches']) {
            return "检索次数达到保险丝上限（{$b['max_searches']}）";
        }
        // 时长按「本次后台步骤连续跑了多久」算（RunPmJob 开跑时写 stats.step_started_at），
        // 不按会话创建时间：用户隔夜回答问题再续跑不该一进来就超时。
        $from = isset($st['step_started_at']) && $st['step_started_at'] > 0 ? (int) $st['step_started_at'] : $s->started_at?->getTimestamp();
        if ($from !== null && (now()->getTimestamp() - $from) >= $b['max_minutes'] * 60) {
            return "研究时长达到保险丝上限（{$b['max_minutes']} 分钟）";
        }
        if ((($st['prompt_tokens'] ?? 0) + ($st['completion_tokens'] ?? 0)) >= $b['max_tokens']) {
            return "token 用量达到保险丝上限（{$b['max_tokens']}）";
        }
        if ($s->loop_count >= $b['max_loops']) {
            return "agent 循环次数达到保险丝上限（{$b['max_loops']}）";
        }

        return null;
    }
}
