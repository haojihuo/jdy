<?php

namespace App\Http\Controllers;

use App\Domain\Plans\CompanyPlanQuotaLimitsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Internal: plan quota limits for a company (Header X-Company-Id).
 *
 * Used by datafactory-service (and future services) to enforce module quotas.
 */
class PlanQuotaLimitsController extends Controller
{
    public function __construct(
        private readonly CompanyPlanQuotaLimitsService $limits,
    ) {}

    /**
     * GET /api/v1/internal/plan-quota-limits?keys=data_factory_cards,max_cube_systems
     */
    public function show(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $keys = $this->parseKeys($request);
        if ($keys === []) {
            return response()->json(['message' => 'keys query is required'], 422);
        }

        try {
            $payload = $this->limits->limitsForCompany($companyId, $keys);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($payload);
    }

    private function resolveCompanyId(Request $request): int|JsonResponse
    {
        $raw = $request->header('X-Company-Id', $request->query('company_id'));
        $companyId = (int) $raw;
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        return $companyId;
    }

    /**
     * @return list<string>
     */
    private function parseKeys(Request $request): array
    {
        $raw = $request->query('keys');
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $parts = preg_split('/\s*,\s*/', $raw) ?: [];
        } else {
            return [];
        }

        $keys = [];
        foreach ($parts as $part) {
            $k = trim((string) $part);
            if ($k !== '') {
                $keys[] = $k;
            }
        }

        return array_values(array_unique($keys));
    }
}
