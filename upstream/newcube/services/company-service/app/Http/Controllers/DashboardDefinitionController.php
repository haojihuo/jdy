<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Dashboards\DashboardDefinitionService;
use App\Domain\Forms\FormPublishService;
use App\Domain\Menus\AdminPermService;
use App\Domain\SystemApps\SysAppAccessService;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * 仪表盘定义（编辑器 / 系统设置预览 / 运行态已发布版）。
 *
 * GET/POST /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition
 * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/published
 * Header：X-Company-Id（必填）、X-User-Id（必填）
 *
 * 草稿读写鉴权走设计器搭建范围；已发布版走系统访问成员 + form_publish 可见性。
 */
class DashboardDefinitionController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly DashboardDefinitionService $definitions,
        private readonly FormPublishService $publish,
        private readonly SysAppAccessService $access,
        private readonly AdminPermService $adminPerm
    ) {}

    /**
     * GET：该栏目最新一版。从未保存返回 200，schema=null。
     */
    public function show(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $prepared = $this->prepare($request, $systemAppId);
        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        try {
            $row = $this->definitions->getLatest($systemAppId, $columnId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->definitions->toPayload($row, $systemAppId, $columnId));
    }

    /**
     * GET：已发布版（form_publish.definition_id 钉住的 definition）。
     * 未发布或指针无效返回 200，schema=null。
     */
    public function published(Request $request, int $systemAppId, int $columnId): JsonResponse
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
        if ($level !== IamUser::PERMISSION_SUPER_ADMIN) {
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

            if (! ($access['can_read'] ?? false)) {
                return response()->json(['message' => '无权查看该仪表盘'], 403);
            }
        }

        try {
            $row = $this->definitions->getPublished($companyId, $systemAppId, $columnId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->definitions->toPayload($row, $systemAppId, $columnId));
    }

    /**
     * POST：insert 新版本，不覆盖旧行。
     */
    public function store(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $prepared = $this->prepare($request, $systemAppId);
        if ($prepared instanceof JsonResponse) {
            return $prepared;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);

        $data = $request->validate([
            'schema' => 'required|array',
        ]);

        try {
            $row = $this->definitions->save(
                $systemAppId,
                $columnId,
                $data['schema'],
                $platformUserId
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->definitions->toPayload($row, $systemAppId, $columnId), 201);
    }

    private function prepare(Request $request, int $systemAppId): ?JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        return $this->authorizeDesignable($request, $companyId, $systemAppId);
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
        } catch (\Throwable $e) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{521d}\u{59cb}\u{5316}\u{5931}\u{8d25}",
                'error' => $e->getMessage(),
            ], 500);
        }

        return null;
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

        return response()->json(['message' => '该应用不在当前用户可访问范围内'], 403);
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
}
