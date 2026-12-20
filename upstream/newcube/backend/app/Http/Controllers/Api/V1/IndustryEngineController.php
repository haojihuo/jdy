<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class IndustryEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function cascaderOptions(Request $request): JsonResponse
    {
        return $this->forward($request, 'get', '/api/v1/industries/cascader/options');
    }

    public function search(Request $request): JsonResponse
    {
        return $this->forward($request, 'get', '/api/v1/industries/search', $request->query());
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function forward(Request $request, string $method, string $path, array $query = []): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Industry API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').$path;

        $r = Http::timeout(20)
            ->withHeaders(array_merge(
                $this->authorizationHeaders($request),
                $this->tenantContextHeaders($request),
            ))
            ->{$method}($url, $query);

        return response()->json($r->json(), $r->status());
    }
}
