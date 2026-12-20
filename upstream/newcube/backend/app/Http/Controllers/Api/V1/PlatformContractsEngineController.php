<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Platform contracts gateway: proxy to company-service.
 */
class PlatformContractsEngineController extends Controller
{
    /**
     * GET /api/v1/platform/contracts/summary
     */
    public function summary(Request $request): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        $r = Http::timeout(20)->get(
            $this->companyBase().'/api/v1/platform/contracts/summary',
            $this->listQuery($request)
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/contracts
     */
    public function index(Request $request): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        $r = Http::timeout(20)->get(
            $this->companyBase().'/api/v1/platform/contracts',
            $this->listQuery($request)
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/contracts/{id}
     */
    public function show(int $id): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($id <= 0) {
            return response()->json(['message' => 'id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            $this->companyBase().'/api/v1/platform/contracts/'.$id
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/contracts
     */
    public function indexByCompany(Request $request, int $companyId): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            $this->companyBase().'/api/v1/platform/customers/'.$companyId.'/contracts',
            $this->listQuery($request, false)
        );

        return $this->proxyJson($r);
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/contracts
     */
    public function store(Request $request, int $companyId): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $payload = $request->all();
        if (! array_key_exists('operator_user_id', $payload) || $payload['operator_user_id'] === null || $payload['operator_user_id'] === '') {
            $payload['operator_user_id'] = (int) $request->attributes->get('user_id', 0) ?: null;
        }

        $r = Http::timeout(20)->post(
            $this->companyBase().'/api/v1/platform/customers/'.$companyId.'/contracts',
            $payload
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function showByCompany(int $companyId, int $id): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($companyId <= 0 || $id <= 0) {
            return response()->json(['message' => 'company_id and id are required'], 422);
        }

        $r = Http::timeout(20)->get(
            $this->companyBase().'/api/v1/platform/customers/'.$companyId.'/contracts/'.$id
        );

        return $this->proxyJson($r);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function update(Request $request, int $companyId, int $id): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($companyId <= 0 || $id <= 0) {
            return response()->json(['message' => 'company_id and id are required'], 422);
        }

        $payload = $request->all();
        if (! array_key_exists('operator_user_id', $payload) || $payload['operator_user_id'] === null || $payload['operator_user_id'] === '') {
            $payload['operator_user_id'] = (int) $request->attributes->get('user_id', 0) ?: null;
        }

        $r = Http::timeout(20)->put(
            $this->companyBase().'/api/v1/platform/customers/'.$companyId.'/contracts/'.$id,
            $payload
        );

        return $this->proxyJson($r);
    }

    /**
     * DELETE /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function destroy(int $companyId, int $id): JsonResponse
    {
        if ($deny = $this->requireRemote()) {
            return $deny;
        }

        if ($companyId <= 0 || $id <= 0) {
            return response()->json(['message' => 'company_id and id are required'], 422);
        }

        $r = Http::timeout(20)->delete(
            $this->companyBase().'/api/v1/platform/customers/'.$companyId.'/contracts/'.$id
        );

        return $this->proxyJson($r);
    }

    private function companyBase(): string
    {
        return rtrim((string) config('atomic.company_url'), '/');
    }

    private function requireRemote(): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform contracts API requires atomic.mode=remote.',
            ], 501);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function listQuery(Request $request, bool $includeCompanyId = true): array
    {
        $query = [
            'keyword' => $request->query('keyword'),
            'status' => $request->query('status'),
            'payment_status' => $request->query('payment_status'),
            'page' => $request->query('page'),
            'limit' => $request->query('limit'),
        ];
        if ($includeCompanyId) {
            $query['company_id'] = $request->query('company_id');
        }

        return array_filter($query, static fn ($v) => $v !== null && $v !== '');
    }

    private function proxyJson(HttpResponse $response): JsonResponse
    {
        return response()->json($response->json(), $response->status());
    }
}
