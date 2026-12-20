<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Forms\FormPublishService;
use App\Domain\Menus\AdminPermService;
use App\Domain\SystemApps\SysAppAccessService;
use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * 栏目表单发布配置 HTTP 入口。
 *
 * GET/PUT /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
 * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
 * Header：X-Company-Id（必填）、X-User-Id（必填）
 */
class FormPublishController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly FormPublishService $publish,
        private readonly SysAppAccessService $access,
        private readonly SystemColumnService $systemColumns,
        private readonly AdminPermService $adminPerm
    ) {}

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
     * CUBE 运行态：按当前用户发布授权裁剪栏目树（超管返回全量树）。
     */
    public function visibleTree(Request $request, int $systemAppId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $auth = $this->authorizeAccessible($request, $companyId, $systemAppId, $platformUserId);
        if ($auth !== null) {
            return $auth;
        }

        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return response()->json($this->systemColumns->tree($systemAppId));
        }

        try {
            $visibleIds = $this->publish->listVisibleColumnIds($companyId, $systemAppId, $platformUserId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(
            $this->systemColumns->treeKeepingColumnIds($systemAppId, $visibleIds)
        );
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish/effective-access
     * 解析当前用户对该栏目的有效 data_scope（供网关实例读写强制使用）。
     */
    public function effectiveAccess(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $auth = $this->authorizeAccessible($request, $companyId, $systemAppId, $platformUserId);
        if ($auth !== null) {
            return $auth;
        }

        // 栏目已删除（软删）后不得再解析出读写权限：超管分支不经过 resolveEffectiveAccess 的栏目校验，
        // 必须在分支前统一拦截，否则查询控件、选择数据等仍能读到已删源表的数据。
        $column = $this->systemColumns->find($columnId, $systemAppId);
        if ($column === null || (int) $column->system_app_id !== $systemAppId) {
            return response()->json([
                'message' => "\u{680f}\u{76ee}\u{4e0d}\u{5b58}\u{5728}\u{6216}\u{5df2}\u{5220}\u{9664}",
            ], 404);
        }

        // is_super_admin 单独给出：data_scope=manage_all 并不等价于超管，
        // 普通成员被授予「管理全部数据」时同样是 manage_all，靠它区分不开。
        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);
        if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
            return response()->json([
                'data_scope' => 'manage_all',
                'created_by_user_ids' => null,
                'can_create' => true,
                'can_read' => true,
                'can_mutate' => true,
                'is_super_admin' => true,
            ]);
        }

        try {
            $access = $this->publish->resolveEffectiveAccess(
                $companyId,
                $systemAppId,
                $columnId,
                $platformUserId
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($access + ['is_super_admin' => false]);
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
     */
    public function show(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeDesignable($request, $companyId, $systemAppId);
        if ($auth !== null) {
            return $auth;
        }

        try {
            $data = $this->publish->get($companyId, $systemAppId, $columnId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // 未发布过：返回空配置（200），便于首次进入展示默认态，避免 Network 误报 404
        if ($data === null) {
            return response()->json($this->publish->unpublishedDraft($systemAppId, $columnId));
        }

        return response()->json($data);
    }

    /**
     * PUT /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
     */
    public function upsert(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeDesignable($request, $companyId, $systemAppId);
        if ($auth !== null) {
            return $auth;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);

        $data = $request->validate([
            'definition_id' => 'sometimes|nullable|integer|min:1',
            'form_key' => 'sometimes|nullable|string|max:64',
            'scopes' => 'required|array|min:1',
            'scopes.*.name' => 'sometimes|nullable|string|max:100',
            'scopes.*.data_scope' => [
                'required',
                'string',
                Rule::in(['add_only', 'manage_own', 'manage_dept', 'manage_all']),
            ],
            'scopes.*.member_scope' => ['required', 'string', Rule::in(['all', 'custom'])],
            'scopes.*.iam_user_ids' => 'sometimes|array',
            'scopes.*.iam_user_ids.*' => 'integer|min:1',
            'scopes.*.sort_order' => 'sometimes|integer|min:0',
        ]);

        try {
            $result = $this->publish->save(
                $companyId,
                $systemAppId,
                $columnId,
                $data,
                $platformUserId > 0 ? $platformUserId : null
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    private function authorizeDesignable(Request $request, int $companyId, int $systemAppId): ?JsonResponse
    {
        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $apps = $this->access->listDesignableSystemApps($companyId, $platformUserId);
        foreach ($apps as $app) {
            $id = is_object($app) ? (int) ($app->id ?? 0) : (int) ($app['id'] ?? 0);
            if ($id === $systemAppId) {
                return null;
            }
        }

        return response()->json(['message' => "\u{8be5}\u{5e94}\u{7528}\u{4e0d}\u{5728}\u{8868}\u{5355}\u{8bbe}\u{8ba1}\u{5668}\u{53ef}\u{7528}\u{8303}\u{56f4}\u{5185}"], 403);
    }

    /**
     * CUBE 可见树：用户须能访问该业务系统（accessible）。
     */
    private function authorizeAccessible(
        Request $request,
        int $companyId,
        int $systemAppId,
        int $platformUserId
    ): ?JsonResponse {
        $apps = $this->access->listAccessibleSystemApps($companyId, $platformUserId);
        foreach ($apps as $app) {
            $id = is_object($app) ? (int) ($app->id ?? 0) : (int) ($app['id'] ?? 0);
            if ($id === $systemAppId) {
                return null;
            }
        }

        return response()->json(['message' => "\u{65e0}\u{6743}\u{8bbf}\u{95ee}\u{8be5}\u{5e94}\u{7528}"], 403);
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

    private function prepareTenantContext(int $companyId): ?JsonResponse
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        if (($company->provision_status ?? '') !== 'ready') {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{5c1a}\u{672a}\u{5c31}\u{7eea}",
                'provision_status' => $company->provision_status,
            ], 409);
        }

        try {
            $this->tenantMysqlMigrationService->ensureSchema($companyId);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{521d}\u{59cb}\u{5316}\u{5931}\u{8d25}",
                'error' => $e->getMessage(),
            ], 500);
        }

        return null;
    }
}
