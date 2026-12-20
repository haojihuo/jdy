<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyStatusService;
use App\Domain\Companies\PlatformCustomerService;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Platform customer-manage APIs (consumed by backend gateway).
 */
class PlatformCustomersController extends Controller
{
    public function __construct(
        private readonly PlatformCustomerService $customers,
        private readonly CompanyStatusService $companyStatus,
    ) {}

    /**
     * GET /api/v1/platform/customers/plan-counts
     */
    public function planCounts(): JsonResponse
    {
        return response()->json($this->customers->planCounts());
    }

    /**
     * GET /api/v1/platform/customers
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'sometimes|nullable|integer|min:1',
            'keyword' => 'sometimes|nullable|string|max:128',
            'subscription_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in([
                    CompanySubscription::STATUS_ACTIVE,
                    CompanySubscription::STATUS_GRACE,
                    CompanySubscription::STATUS_EXPIRED,
                    CompanySubscription::STATUS_FROZEN,
                    CompanySubscription::STATUS_CANCELLED,
                    CompanySubscription::STATUS_SUPERSEDED,
                ]),
            ],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(['active', 'suspended'])],
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        return response()->json($this->customers->list($data));
    }

    /**
     * POST /api/v1/platform/customers/resolve-names
     * Resolve names by IDs and optionally test whether a company name matches a keyword.
     */
    public function resolveNames(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_ids' => 'sometimes|array|max:500',
            'company_ids.*' => 'required|integer|min:1|distinct',
            'keyword' => 'sometimes|nullable|string|max:128',
        ]);

        return response()->json($this->customers->resolveNames(
            $data['company_ids'] ?? [],
            $data['keyword'] ?? null,
        ));
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/change-plan
     *
     * Caller (gateway) supplies plan snapshot from rules-service.
     */
    public function changePlan(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'required|integer|min:1',
            'plan_code' => 'sometimes|nullable|string|max:64',
            'plan_name' => 'sometimes|nullable|string|max:128',
            'default_days' => 'sometimes|nullable|integer|min:0|max:36500',
            'grace_days' => 'sometimes|nullable|integer|min:0|max:3650',
            'charge_mode' => 'sometimes|nullable|string|max:32',
            'payment_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(['unpaid', 'partial', 'paid']),
            ],
            'started_at' => 'sometimes|nullable|date',
            'expires_at' => 'sometimes|nullable|date',
            'grace_ends_at' => 'sometimes|nullable|date',
            'remark' => 'sometimes|nullable|string|max:512',
            'operator_user_id' => 'sometimes|nullable|integer|min:1',
            'operator_name' => 'sometimes|nullable|string|max:64',
            'certification_scope' => 'sometimes|nullable|string|max:32',
        ]);

        try {
            $result = $this->customers->changePlan($companyId, $data);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/extend-period
     */
    public function extendPeriod(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'expires_at' => 'required|date',
            'grace_ends_at' => 'sometimes|nullable|date',
            'remark' => 'sometimes|nullable|string|max:512',
            'adjust_reason' => 'sometimes|nullable|string|max:64',
            'operator_user_id' => 'sometimes|nullable|integer|min:1',
            'operator_name' => 'sometimes|nullable|string|max:64',
        ]);

        try {
            $result = $this->customers->extendPeriod($companyId, $data);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/change-logs
     */
    public function changeLogs(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(CompanySubscriptionChangeLog::ACTIONS),
            ],
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        try {
            $result = $this->customers->changeLogs($companyId, $data);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/accounts
     */
    public function accounts(int $companyId): JsonResponse
    {
        try {
            $result = $this->customers->listAccounts($companyId);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/info
     */
    public function info(int $companyId): JsonResponse
    {
        try {
            $result = $this->customers->companyInfo($companyId);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/suspend
     */
    public function suspend(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason_type' => 'sometimes|nullable|string|in:violation,overdue,other',
            'reason' => 'sometimes|nullable|string|max:500',
            'operator_id' => 'sometimes|nullable|integer|min:1',
            'operator_name' => 'sometimes|nullable|string|max:64',
            'notify_admin' => 'sometimes|boolean',
        ]);

        try {
            $result = $this->companyStatus->suspend($companyId, $data);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/restore
     */
    public function restore(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'sometimes|nullable|string|max:500',
            'operator_id' => 'sometimes|nullable|integer|min:1',
            'operator_name' => 'sometimes|nullable|string|max:64',
        ]);

        try {
            $result = $this->companyStatus->restore($companyId, $data);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/status-logs
     */
    public function statusLogs(int $companyId): JsonResponse
    {
        try {
            $result = $this->companyStatus->statusLogs($companyId);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }
}
