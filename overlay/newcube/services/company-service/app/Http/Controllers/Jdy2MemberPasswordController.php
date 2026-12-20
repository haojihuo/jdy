<?php

namespace App\Http\Controllers;

use App\Domain\Menus\AdminPermService;
use App\Domain\Menus\MemberMenuGrantService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2 / E01 P1-2、E02 F-14、E07 P2-14、E10 P2-12）：管理员给成员「重置密码」。
 *
 *   POST /api/v1/org/members/{iamUserId}/reset-password   （网关 /api/v1/org/* 原样透传；身份头 X-Company-Id / X-User-Id 由网关按 token 重写）
 *
 * 背景：管理员新增成员时，未注册的手机号会被代开账号，初始密码是平台配置值 DEFAULT_PROVISION_PASSWORD（管理员不知道）；
 * 找回密码 / 验证码登录又依赖短信（多数环境关着）。结果新同事、平台员工都没有任何可用的初始登录方式。
 * 这里给管理员一个不依赖短信的入口：把他的密码重置为平台约定的初始密码（123456，和新员工开户一样；用户 2026-12-19 定），
 * 对方用手机号 + 初始密码登录后被强制改密，旧的登录会话全部失效。
 *
 * 谁能重置谁（与成员管理的其它限制同一口径，见 Jdy2OrgGuard）：
 *  - 操作者：超级管理员，或有「内部组织」编辑权限的管理员（与上游新增 / 编辑成员同一判断 canManageGrants）；
 *  - 不能重置自己（自己改密走个人中心）；目标级别必须低于操作者（管理员只能重置员工；超管能重置管理员和员工，不能重置别的超管 / 创建人）；
 *  - 平台账号还加入了其他企业的、企业创建人：由 users-service 拒绝（重置会影响他在别家企业的身份，见 users 的 Jdy2MemberPasswordController）。
 */
class Jdy2MemberPasswordController extends Controller
{
    private const RANK = [
        IamUser::PERMISSION_EMPLOYEE => 1,
        IamUser::PERMISSION_ADMIN => 2,
        IamUser::PERMISSION_SUPER_ADMIN => 3,
    ];

    public function __construct(
        private readonly AdminPermService $adminPerm,
        private readonly MemberMenuGrantService $grants,
        private readonly TenantConnectionManager $tenants,
    ) {}

    public function reset(Request $request, int $iamUserId): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', '0');
        $operatorId = (int) $request->header('X-User-Id', '0');
        if ($companyId <= 0 || $operatorId <= 0) {
            return $this->fail(401, 'MISSING_AUTH_CONTEXT', '缺少登录信息');
        }
        $company = Company::query()->find($companyId);
        if ($company === null || (string) $company->provision_status !== 'ready') {
            return $this->fail(409, 'TENANT_NOT_READY', '该企业数据库尚未就绪');
        }
        $this->tenants->configureMysql($companyId);

        if (! $this->grants->canManageGrants($companyId, $operatorId)) {
            return $this->fail(403, 'ORG_PERMISSION_DENIED', '没有组织成员管理权限');
        }
        /** @var IamUser|null $target */
        $target = IamUser::query()->where('company_id', $companyId)->whereKey($iamUserId)->first();
        if ($target === null) {
            return $this->fail(404, 'MEMBER_NOT_FOUND', '成员不存在');
        }
        $targetUserId = (int) $target->user_id;
        if ($targetUserId === $operatorId) {
            return $this->fail(409, 'SELF_FORBIDDEN', '不能重置自己的密码，请到「个人中心 → 修改密码」修改');
        }
        if ($targetUserId === (int) ($company->creator_user_id ?? 0)) {
            return $this->fail(403, 'ORG_PERMISSION_DENIED', '企业创建人的密码只能由本人修改');
        }
        $operatorLevel = (string) $this->adminPerm->getPermissionLevel($companyId, $operatorId);
        $targetLevel = (string) $target->permission_level;
        if ((self::RANK[$targetLevel] ?? 3) >= (self::RANK[$operatorLevel] ?? 0)) {
            return $this->fail(403, 'ORG_PERMISSION_DENIED', $operatorLevel === IamUser::PERMISSION_SUPER_ADMIN
                ? '超级管理员的密码只能由本人修改'
                : '只能重置级别低于自己的成员的密码（管理员只能重置员工）');
        }

        $base = rtrim((string) config('services.users.base_url', ''), '/');
        if ($base === '') {
            return $this->fail(503, 'USERS_SERVICE_UNAVAILABLE', '账号服务暂时不可用，请稍后重试');
        }
        try {
            // 服务间口令由 Jdy2IdentityServiceProvider 在 HTTP 客户端层统一带上
            $resp = Http::timeout(8)->acceptJson()->post($base.'/api/v1/internal/jdy2/member-password-reset', [
                'user_id' => $targetUserId,
                'company_id' => $companyId,
                'operator_user_id' => $operatorId,
            ]);
        } catch (Throwable $e) {
            Log::warning('jdy2.member_password_reset.users_unreachable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $this->fail(503, 'USERS_SERVICE_UNAVAILABLE', '账号服务暂时不可用，请稍后重试');
        }
        $body = $resp->json();
        if (! $resp->successful() || ! is_array($body) || ! is_string($body['initial_password'] ?? null)) {
            $code = is_array($body) ? (string) ($body['code'] ?? 'RESET_FAILED') : 'RESET_FAILED';
            $message = is_array($body) ? (string) ($body['message'] ?? '重置失败') : '重置失败';
            $status = in_array($resp->status(), [403, 404, 409, 422], true) ? $resp->status() : 503;

            return $this->fail($status, $code, $message);
        }

        Log::info('jdy2.member_password_reset', [
            'company_id' => $companyId, 'operator_user_id' => $operatorId, 'target_user_id' => $targetUserId, 'iam_user_id' => (int) $target->id,
        ]);

        return response()->json([
            'initial_password' => $body['initial_password'],
            'must_change_password' => true,
            'display_name' => (string) ($target->display_name ?? ''),
            'tokens_revoked' => (int) ($body['tokens_revoked'] ?? 0),
        ])->header('Cache-Control', 'no-store');
    }

    private function fail(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
