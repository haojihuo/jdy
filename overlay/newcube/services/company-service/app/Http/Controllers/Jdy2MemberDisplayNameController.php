<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2 / E01 P2-2）：本人修改自己在当前企业里的姓名。
 *
 *   PATCH /api/v1/org/me/display-name  {display_name}   （网关 /api/v1/org/* 透传，X-Company-Id / X-User-Id 由网关按 token 重写）
 *
 * 上游只有管理员能在「内部组织」改成员姓名，个人中心只能换头像；企业创建人的姓名默认是「企业管理员」，自己改不了。
 * 只改本人、本企业的 iam_user.display_name；改完通知 users-service 丢掉 /auth/me 的短缓存（与 Jdy2OrgGuard 改成员姓名同一接口）。
 */
class Jdy2MemberDisplayNameController extends Controller
{
    public const MAX_LENGTH = 32;

    public function __construct(private readonly TenantConnectionManager $tenants) {}

    public function update(Request $request): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', '0');
        $userId = (int) $request->header('X-User-Id', '0');
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少登录信息'], 401);
        }
        $error = self::validateName($request->input('display_name'));
        if ($error !== null) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $error, 'errors' => ['display_name' => [$error]]], 422);
        }
        $name = trim((string) $request->input('display_name'));

        $company = Company::query()->find($companyId);
        if ($company === null || (string) $company->provision_status !== 'ready') {
            return response()->json(['code' => 'TENANT_NOT_READY', 'message' => '该企业数据库尚未就绪'], 409);
        }
        $this->tenants->configureMysql($companyId);
        /** @var IamUser|null $iam */
        $iam = IamUser::query()->where('company_id', $companyId)->where('user_id', $userId)->first();
        if ($iam === null) {
            return response()->json(['code' => 'MEMBER_NOT_FOUND', 'message' => '你不是本企业的成员'], 404);
        }
        $iam->display_name = $name;
        $iam->save();

        $base = rtrim((string) config('services.users.base_url', ''), '/');
        if ($base !== '') {
            try {
                Http::connectTimeout(1)->timeout(2)->acceptJson()->post($base.'/api/v1/internal/jdy2/me-cache/forget', ['company_id' => $companyId, 'user_id' => $userId]);
            } catch (Throwable $e) {
                Log::info('jdy2.display_name.me_cache_forget_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['display_name' => $name]);
    }

    /** 1–32 字；不能含控制字符和尖括号（姓名会出现在很多列表、通知里） */
    public static function validateName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return '请输入姓名';
        }
        $name = trim($value);
        if ($name === '') {
            return '请输入姓名';
        }
        if (mb_strlen($name) > self::MAX_LENGTH) {
            return '姓名不能超过 '.self::MAX_LENGTH.' 个字';
        }
        if (preg_match('/[\x00-\x1F\x7F<>]/u', $name) === 1) {
            return '姓名不能包含尖括号或控制字符';
        }

        return null;
    }
}
