<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanySubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Current company subscription (Header X-Company-Id).
 */
class CompanySubscriptionController extends Controller
{
    public function __construct(
        private readonly CompanySubscriptionService $subscriptions
    ) {}

    public function me(Request $request): JsonResponse
    {
        $raw = $request->header('X-Company-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $companyId = (int) $raw;
        if ($companyId <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}"], 422);
        }

        try {
            return response()->json($this->subscriptions->currentSnapshot($companyId));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
