<?php

namespace App\Domain\Generation\Plan;

use App\Models\AiGenPlan;

/**
 * 点「就这样做」之前的闸（契约 43 · 5.1）。任何一条不过 → 不落版本，回复说「这次一处都没有改」。
 *
 * 顺序：过期 → 有会失效项 → 系统变过 / 原型对不上。方案里没答的问题沿用现有做法（按推荐答案执行，不拦）。
 * 这里只做判断，不写库；重算由 PlanService::rebase 先做完再调这里。
 */
final class PlanGuard
{
    /**
     * @param  bool  $rebasedChanged  刚才重算后原型变了
     * @return array{code: string, message: string, focus_form?: string, preview_hash?: string, changes?: int}|null
     */
    public static function check(AiGenPlan $plan, ?string $previewHash, bool $rebasedChanged, int $changedCount = 0): ?array
    {
        if ($plan->status !== AiGenPlan::STATUS_DRAFT) {
            return [
                'code' => 'plan.expired',
                'message' => match (true) {
                    $plan->status === AiGenPlan::STATUS_EXPIRED && $plan->expired_reason === AiGenPlan::EXPIRED_SUPERSEDED => '这版方案已经有新的一版了，系统没有改。请看最新那版，在那版上点「就这样做」。',
                    $plan->status === AiGenPlan::STATUS_EXPIRED => '这版方案已经过期了，系统没有改。让我按现在的系统重新出一版？',
                    default => '这版方案已经处理过了，系统没有再改。',
                },
            ];
        }

        $invalid = is_array($plan->preview_json['invalid'] ?? null) ? $plan->preview_json['invalid'] : [];
        if ($invalid !== []) {
            $first = $invalid[0];
            $who = ($first['item'] ?? null) !== null
                ? ($plan->preview_json['forms'][$first['form']]['name'] ?? '').'的「'.$first['label'].'」'
                : (string) $first['label'];

            return [
                'code' => 'plan.invalid_pending',
                'message' => $who.'会失效，先选一个处理办法，我再改。系统还没改。',
                'focus_form' => (string) $first['form'],
            ];
        }

        if ($rebasedChanged || ($previewHash !== null && $previewHash !== '' && ! hash_equals($plan->preview_hash, $previewHash))) {
            return [
                'code' => 'plan.stale',
                'message' => $changedCount > 0
                    ? '系统在你看方案之后改过，有 '.$changedCount.' 处和原型不一样了，我标出来了，请再看一眼。'
                    : '系统在你看方案之后改过，这版方案要改的地方没变，原型已按现在的系统重画，请再看一眼。系统还没改。',
                'preview_hash' => $plan->preview_hash,
            ];
        }

        return null;
    }
}
