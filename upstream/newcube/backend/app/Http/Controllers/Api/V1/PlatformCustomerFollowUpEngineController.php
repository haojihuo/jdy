<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Platform customer follow-up gateway (proxy to company-service).
 */
class PlatformCustomerFollowUpEngineController extends Controller
{
    /**
     * GET /api/v1/platform/customers/{companyId}/follow-up
     */
    public function show(int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/follow-up'
        );

        return $this->proxyJson($r);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/follow-up
     */
    public function update(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $data = $request->validate([
            'customer_portrait' => 'sometimes|nullable|string|max:2000',
            'followers' => 'sometimes|nullable|array|max:100',
            'followers.*.id' => 'required_with:followers|string|max:64',
            'followers.*.name' => 'required_with:followers|string|max:64',
        ]);

        $payload = array_merge($data, [
            'updated_by_user_id' => (int) $request->attributes->get('user_id', 0) ?: null,
        ]);

        $r = Http::timeout(20)->put(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/follow-up',
            $payload
        );

        return $this->proxyJson($r);
    }

    private function proxyJson(HttpResponse $response): JsonResponse
    {
        return response()->json($response->json(), $response->status());
    }
}
