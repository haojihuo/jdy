<?php

namespace App\Domain\Plans;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads plan templates from rules-service (plan catalog owner).
 *
 * Used to resolve the default trial snapshot when a company registers, so the
 * subscription follows the rules-service template instead of hard-coded values.
 * Gracefully returns null when rules-service is not configured or unreachable;
 * callers then fall back to their own defaults.
 */
final class RulesPlanClient
{
    /**
     * Fetch a plan by id and map it to a subscription snapshot.
     *
     * @return array{
     *     plan_id: int,
     *     plan_code: string|null,
     *     plan_name: string|null,
     *     default_days: int,
     *     grace_days: int,
     *     charge_mode: string|null
     * }|null
     */
    public function planSnapshot(int $planId): ?array
    {
        $plan = $this->fetchPlan($planId);
        if ($plan === null) {
            return null;
        }

        $code = $plan['code'] ?? null;
        $name = $plan['name'] ?? null;
        $chargeMode = $plan['charge_mode'] ?? null;

        return [
            'plan_id' => $planId,
            'plan_code' => is_string($code) && $code !== '' ? $code : null,
            'plan_name' => is_string($name) && $name !== '' ? $name : null,
            'default_days' => max(0, (int) ($plan['default_days'] ?? 0)),
            'grace_days' => max(0, (int) ($plan['grace_days'] ?? 0)),
            'charge_mode' => is_string($chargeMode) && $chargeMode !== '' ? $chargeMode : null,
        ];
    }

    /**
     * Fetch selected numeric quotas from a plan detail response.
     *
     * Missing keys default to 0. Returns null when the plan catalog cannot be loaded.
     *
     * @param  list<string>  $keys
     * @return array<string, int>|null
     */
    public function planQuotas(int $planId, array $keys): ?array
    {
        if ($keys === []) {
            return [];
        }

        $plan = $this->fetchPlan($planId);
        if ($plan === null) {
            return null;
        }

        $map = [];
        foreach ($keys as $key) {
            $map[(string) $key] = 0;
        }

        $quotas = $plan['quotas'] ?? null;
        if (is_array($quotas)) {
            foreach ($quotas as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = (string) ($row['quota_key'] ?? '');
                if (! array_key_exists($key, $map)) {
                    continue;
                }
                $map[$key] = max(0, (int) ($row['quota_value'] ?? 0));
            }
        }

        return $map;
    }

    /**
     * Fetch personnel seat quotas from a plan detail response.
     *
     * @return array{max_super_admins: int, max_admins: int, max_employees: int}|null
     */
    public function planRoleQuotas(int $planId): ?array
    {
        /** @var array{max_super_admins: int, max_admins: int, max_employees: int}|null */
        $quotas = $this->planQuotas($planId, [
            'max_super_admins',
            'max_admins',
            'max_employees',
        ]);

        return $quotas;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPlan(int $planId): ?array
    {
        if ($planId <= 0) {
            return null;
        }
        $jdy2CachedPlan = \App\Support\Jdy2\PlanCache::get($planId); // jdy2-audit: Z-118 plan cache (read)
        if ($jdy2CachedPlan !== null) {
            return $jdy2CachedPlan;
        }

        $baseUrl = rtrim((string) config('services.rules.url', ''), '/');
        if ($baseUrl === '') {
            Log::warning('rules_plan.missing_rules_url_use_fallback', ['plan_id' => $planId]);

            return null;
        }

        try {
            $response = Http::timeout((int) config('services.rules.timeout', 5))
                ->acceptJson()
                ->get($baseUrl.'/api/v1/plans/'.$planId);
        } catch (\Throwable $e) {
            Log::warning('rules_plan.fetch_exception_use_fallback', [
                'plan_id' => $planId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('rules_plan.fetch_failed_use_fallback', [
                'plan_id' => $planId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $plan = $response->json();
        if (! is_array($plan) || (int) ($plan['id'] ?? 0) !== $planId) {
            return null;
        }
        \App\Support\Jdy2\PlanCache::put($planId, $plan); // jdy2-audit: Z-118 plan cache (write)

        return $plan;
    }
}
