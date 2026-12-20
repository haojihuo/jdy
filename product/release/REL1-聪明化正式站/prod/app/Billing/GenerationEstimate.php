<?php

namespace App\Billing;

use App\Domain\Generation\Blueprint\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 目录确认之前的预计点数：从「确认生成」到自检完大约要花多少，本月剩的够不够。
 *
 * 只是提示，不拦人：真正的拦截在 PlanGate。额度问不到就当不知道，目录照常给。
 */
final class GenerationEstimate
{
    public function __construct(private readonly QuotaService $quota) {}

    /**
     * 没有表单、或者字段已经生成过了回 null —— 这时候再报预计点数没有意义。
     *
     * @return array{points: int, remaining: float|null, enough: bool}|null
     */
    public function for(int $companyId, Blueprint $blueprint): ?array
    {
        $forms = count($blueprint->formColumns());

        if ($forms === 0 || $blueprint->forms() !== []) {
            return null;
        }

        $points = (int) ceil($forms * max(0.0, (float) config('ai_generation.estimate.points_per_form', 6)));
        $remaining = $this->remaining($companyId);

        return ['points' => $points, 'remaining' => $remaining, 'enough' => $remaining === null || $remaining >= $points];
    }

    /** 不限额、开了余额续用、没开判额、问不到，都是 null */
    private function remaining(int $companyId): ?float
    {
        $unknown = 'ai_estimate:unknown:'.$companyId;

        // 额度服务刚刚没问到：一分钟内不再等它，别让打开目录跟着卡
        if (Cache::get($unknown) !== null) {
            return null;
        }

        try {
            $summary = $this->quota->summary($companyId);
        } catch (Throwable $e) {
            Log::warning('ai.estimate.quota_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }

        if (($summary['plan_available'] ?? true) === false) {
            Cache::put($unknown, 1, 60);
        }

        return $summary['enforced'] && $summary['remaining'] >= 0 ? (float) $summary['remaining'] : null;
    }
}
