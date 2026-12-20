<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyContractService;
use App\Models\CompanyContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Platform company contract APIs (consumed by backend gateway).
 */
class PlatformContractsController extends Controller
{
    public function __construct(
        private readonly CompanyContractService $contracts,
    ) {}

    /**
     * GET /api/v1/platform/contracts/summary
     */
    public function summary(Request $request): JsonResponse
    {
        try {
            return response()->json($this->contracts->summary($this->listFilters($request)));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * GET /api/v1/platform/contracts
     */
    public function index(Request $request): JsonResponse
    {
        try {
            return response()->json($this->contracts->list($this->listFilters($request)));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * GET /api/v1/platform/contracts/{id}
     */
    public function show(int $id): JsonResponse
    {
        try {
            return response()->json($this->contracts->show($id));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/contracts
     */
    public function indexByCompany(int $companyId, Request $request): JsonResponse
    {
        $filters = $this->listFilters($request);
        $filters['company_id'] = $companyId;

        try {
            return response()->json($this->contracts->list($filters));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/contracts
     */
    public function store(int $companyId, Request $request): JsonResponse
    {
        $data = $this->validateWritable($request, true);

        try {
            $result = $this->contracts->create($companyId, $data);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e);
        }

        return response()->json($result, 201);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function showByCompany(int $companyId, int $id): JsonResponse
    {
        try {
            $row = $this->contracts->show($id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        if ((int) ($row['company_id'] ?? 0) !== $companyId) {
            return response()->json(['message' => 'contract not found'], 404);
        }

        return response()->json($row);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function update(int $companyId, int $id, Request $request): JsonResponse
    {
        $data = $this->validateWritable($request, false);

        try {
            $result = $this->contracts->update($companyId, $id, $data);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e);
        }

        return response()->json($result);
    }

    /**
     * DELETE /api/v1/platform/customers/{companyId}/contracts/{id}
     */
    public function destroy(int $companyId, int $id): JsonResponse
    {
        try {
            $this->contracts->delete($companyId, $id);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * @return array{
     *     keyword?: string|null,
     *     status?: string|null,
     *     payment_status?: string|null,
     *     company_id?: int|null,
     *     page?: int,
     *     limit?: int
     * }
     */
    private function listFilters(Request $request): array
    {
        return $request->validate([
            'keyword' => 'sometimes|nullable|string|max:128',
            'status' => ['sometimes', 'nullable', 'string', Rule::in(CompanyContract::STATUSES)],
            'payment_status' => ['sometimes', 'nullable', 'string', Rule::in(CompanyContract::PAYMENT_STATUSES)],
            'company_id' => 'sometimes|nullable|integer|min:1',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateWritable(Request $request, bool $isCreate): array
    {
        $statusRule = ['nullable', 'string', Rule::in(CompanyContract::STATUSES)];
        $paymentRule = ['nullable', 'string', Rule::in(CompanyContract::PAYMENT_STATUSES)];
        $sourceRule = ['nullable', 'string', Rule::in(CompanyContract::SOURCES)];

        if ($isCreate) {
            array_unshift($statusRule, 'sometimes');
            array_unshift($paymentRule, 'sometimes');
            array_unshift($sourceRule, 'sometimes');
        } else {
            array_unshift($statusRule, 'sometimes');
            array_unshift($paymentRule, 'sometimes');
            array_unshift($sourceRule, 'sometimes');
        }

        return $request->validate([
            'plan_id' => 'sometimes|nullable|integer|min:1',
            'plan_name' => 'sometimes|nullable|string|max:100',
            'contract_no' => 'sometimes|nullable|string|max:64',
            'status' => $statusRule,
            'payment_status' => $paymentRule,
            'contract_amount' => 'sometimes|nullable|numeric|min:0|max:9999999999.99',
            'payment_amount' => 'sometimes|nullable|numeric|min:0|max:9999999999.99',
            'plan_changed_at' => 'sometimes|nullable|date',
            'started_at' => 'sometimes|nullable|date',
            'expires_at' => 'sometimes|nullable|date',
            'signed_at' => 'sometimes|nullable|date',
            'planned_payment_at' => 'sometimes|nullable|date',
            'payment_date' => 'sometimes|nullable|date',
            'payment_method' => 'sometimes|nullable|string|max:64',
            'contract_file_id' => 'sometimes|nullable|integer|min:1',
            'payment_voucher_file_id' => 'sometimes|nullable|integer|min:1',
            'source' => $sourceRule,
            'operator_user_id' => 'sometimes|nullable|integer|min:1',
            'remark' => 'sometimes|nullable|string|max:512',
        ]);
    }

    private function errorResponse(InvalidArgumentException $e): JsonResponse
    {
        $message = $e->getMessage();
        $status = 422;
        if (str_contains($message, 'not found')) {
            $status = 404;
        }

        return response()->json(['message' => $message], $status);
    }
}
