<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Laravel\Sanctum\PersonalAccessToken;

class InternalCompanySessionController extends Controller
{
    /**
     * DELETE /api/v1/internal/company-sessions/{companyId}
     *
     * Revoke all Sanctum tokens for a given company (force logout).
     * Called by company-service when suspending an enterprise.
     */
    public function destroy(int $companyId): JsonResponse
    {
        $count = PersonalAccessToken::query()
            ->where('company_id', $companyId)
            ->delete();

        return response()->json([
            'company_id' => $companyId,
            'revoked_count' => $count,
        ]);
    }
}
