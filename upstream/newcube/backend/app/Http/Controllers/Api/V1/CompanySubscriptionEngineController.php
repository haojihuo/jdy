<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Current company subscription snapshot (proxies company-service).
 */
class CompanySubscriptionEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function me(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Company subscription API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0) {
            return response()->json(['message' => 'missing company context'], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/companies/me/subscription';

        $r = Http::timeout(10)
            ->withHeaders($this->tenantContextHeaders($request))
            ->get($url);

        return response()->json($r->json(), $r->status());
    }
}
