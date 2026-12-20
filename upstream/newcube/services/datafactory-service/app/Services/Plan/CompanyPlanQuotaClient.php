<?php

namespace App\Services\Plan;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * datafactory-service → company-service：读取套餐模块额度上限。
 */
final class CompanyPlanQuotaClient
{
    /**
     * @param  list<string>  $keys
     * @return array{company_id: int, plan_id: int|null, limits: array<string, int>, unlimited: bool}|null
     */
    public function planQuotaLimits(int $companyId, array $keys): ?array
    {
        if ($companyId <= 0 || $keys === []) {
            return null;
        }

        $baseUrl = rtrim((string) config('datafactory.company_url', ''), '/');
        if ($baseUrl === '') {
            Log::warning('plan_quota.missing_company_url', ['company_id' => $companyId]);

            return null;
        }

        $queryKeys = implode(',', array_values(array_unique(array_map('strval', $keys))));

        try {
            $response = Http::timeout((int) config('datafactory.company_timeout', 5))
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get($baseUrl.'/api/v1/internal/plan-quota-limits', [
                    'keys' => $queryKeys,
                ]);
        } catch (\Throwable $e) {
            Log::warning('plan_quota.fetch_exception', [
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('plan_quota.fetch_failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $payload = $response->json();
        if (! is_array($payload) || (int) ($payload['company_id'] ?? 0) !== $companyId) {
            return null;
        }

        $limitsRaw = $payload['limits'] ?? null;
        $limits = [];
        if (is_array($limitsRaw)) {
            foreach ($limitsRaw as $key => $value) {
                $limits[(string) $key] = max(0, (int) $value);
            }
        }

        return [
            'company_id' => $companyId,
            'plan_id' => isset($payload['plan_id']) ? (int) $payload['plan_id'] : null,
            'limits' => $limits,
            'unlimited' => (bool) ($payload['unlimited'] ?? false),
        ];
    }
}
