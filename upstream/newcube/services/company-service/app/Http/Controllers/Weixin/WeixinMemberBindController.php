<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Weixin\WeixinMemberBindService;
use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Company OA member bind (enterprise service-number openid <-> employee).
 */
class WeixinMemberBindController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly WeixinMemberBindService $binds,
    ) {}

    /**
     * GET /api/v1/weixin/member-bind/me
     */
    public function me(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $target = (int) $request->query('user_id', 0);
        if ($target > 0 && $target !== $userId && ! $this->binds->isAdmin($companyId, $userId)) {
            return response()->json([
                'message' => "\u{4ec5}\u{7ba1}\u{7406}\u{5458}\u{53ef}\u{67e5}\u{770b}\u{5176}\u{4ed6}\u{6210}\u{5458}\u{7684}\u{670d}\u{52a1}\u{53f7}\u{7ed1}\u{5b9a}\u{72b6}\u{6001}",
            ], 403);
        }

        $statusUserId = $target > 0 ? $target : $userId;

        return response()->json($this->binds->statusForUser($statusUserId));
    }

    /**
     * POST /api/v1/weixin/member-bind/ticket
     */
    public function ticket(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'redirect_uri' => 'required|string|max:512',
            'target_user_id' => 'sometimes|nullable|integer|min:1',
            'scope' => 'sometimes|nullable|string|in:snsapi_base,snsapi_userinfo',
        ]);

        try {
            return response()->json($this->binds->createTicket(
                $companyId,
                $userId,
                (string) $data['redirect_uri'],
                isset($data['target_user_id']) ? (int) $data['target_user_id'] : null,
                isset($data['scope']) ? (string) $data['scope'] : null,
            ));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * POST /api/v1/weixin/member-bind/confirm
     * Auth is the short-lived OAuth state ticket (WeChat callback may lack Bearer).
     */
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => 'required|string|max:128',
            'state' => 'required|string|max:128',
        ]);

        $state = (string) $data['state'];
        $ticket = Cache::get('weixin:member_bind:ticket:'.$state);
        if (! is_array($ticket)) {
            return response()->json([
                'message' => "\u{7ed1}\u{5b9a}\u{7968}\u{636e}\u{5df2}\u{5931}\u{6548}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{53d1}\u{8d77}\u{7ed1}\u{5b9a}",
            ], 422);
        }

        $companyId = (int) ($ticket['company_id'] ?? 0);
        if ($companyId <= 0) {
            return response()->json([
                'message' => "\u{7ed1}\u{5b9a}\u{7968}\u{636e}\u{65e0}\u{6548}",
            ], 422);
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        try {
            return response()->json($this->binds->confirmByState($state, (string) $data['code']));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage() ?: 'bind failed'], 502);
        }
    }

    /**
     * DELETE /api/v1/weixin/member-bind/me
     */
    public function destroy(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $target = (int) $request->query('user_id', $request->input('user_id', 0));

        try {
            $this->binds->unbindUser($companyId, $userId, $target > 0 ? $target : null);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        return response()->json(['ok' => true]);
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

    private function resolveUserId(Request $request): int|JsonResponse
    {
        $userId = (int) $request->header('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        return $userId;
    }

    private function prepareTenantContext(int $companyId): ?JsonResponse
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        if (($company->provision_status ?? '') !== 'ready') {
            return response()->json([
                'message' => "\u{8be5}\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{5c1a}\u{672a}\u{5c31}\u{7eea}",
                'provision_status' => $company->provision_status,
            ], 409);
        }

        try {
            $this->tenantMysqlMigrationService->ensureSchema($companyId);
        } catch (Throwable $e) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{521d}\u{59cb}\u{5316}\u{5931}\u{8d25}",
                'error' => $e->getMessage(),
            ], 500);
        }

        return null;
    }

    private function validationError(ValidationException $e): JsonResponse
    {
        return response()->json([
            'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
            'errors' => $e->errors(),
        ], 422);
    }
}
