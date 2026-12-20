<?php

namespace App\Http\Controllers;

use App\Models\PersonalAccessToken;
use App\Models\UserCompany;
use App\Support\Jdy2\DelegateBindGuard;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\MeContextCache;
use App\Support\Jdy2\OaLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2 overlay 新增文件（审计修复 Z-016 / Z-077），路由由 Jdy2IdentityServiceProvider 注册。
 *
 *  POST /api/v1/internal/jdy2/membership-removed   company-service 移除成员后来通知（服务间口令由全局中间件验）
 *  POST /api/v1/internal/jdy2/me-cache/forget      company-service 改了成员姓名 / 头像、企业改名后来通知（第二轮 R3-10）
 *  POST /api/v1/auth/logout-all                    当前用户退出所有设备（auth:sanctum）
 */
class Jdy2IdentityController extends Controller
{
    /**
     * 上游 company-service 移除成员只软删租户库里的 iam_user，不告诉 users-service：
     * user_companies 里他仍是 active，旧 token 继续有效，还能重新登录选到这家企业。
     * 这里把成员关系删掉并吊销他在这家企业的全部 token。
     * 删行而不是改成 disabled：以后再把他加回来时，上游 ensureActiveMembership 用 firstOrCreate，
     * 只会把 invited 改回 active，disabled 的行会让他永远进不来。
     */
    public function membershipRemoved(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数错误', 'errors' => $validator->errors()], 422);
        }
        $userId = (int) $validator->validated()['user_id'];
        $companyId = (int) $validator->validated()['company_id'];

        /** @var UserCompany|null $membership */
        $membership = UserCompany::query()->where('user_id', $userId)->where('company_id', $companyId)->first();
        // 创建人在 company-service 那边本来就删不掉；万一通知到了这里也不动，免得企业失去所有者
        if ($membership !== null && (bool) $membership->is_owner) {
            Log::warning('jdy2.membership_removed.owner_skipped', ['user_id' => $userId, 'company_id' => $companyId]);

            return response()->json(['code' => 'OWNER_NOT_REMOVABLE', 'message' => '企业创建人不可移除'], 409);
        }

        [$removed, $revoked] = DB::transaction(function () use ($userId, $companyId): array {
            $removed = UserCompany::query()->where('user_id', $userId)->where('company_id', $companyId)->delete();
            $revoked = PersonalAccessToken::query()->where('tokenable_id', $userId)->where('company_id', $companyId)->delete();

            return [$removed, $revoked];
        });
        MeContextCache::forgetProfile($companyId, $userId);
        GatewayAuthCache::revokeUser($userId);

        Log::info('jdy2.membership_removed', [
            'user_id' => $userId, 'company_id' => $companyId, 'membership_removed' => $removed, 'tokens_revoked' => $revoked,
        ]);

        return response()->json([
            'user_id' => $userId,
            'company_id' => $companyId,
            'membership_removed' => (int) $removed,
            'tokens_revoked' => (int) $revoked,
        ]);
    }

    /**
     * /auth/me 里的姓名、头像、企业名来自 company-service，本服务缓存 30 秒（Z-067）。
     * 这些东西是在 company-service 那边改的，本服务不知道，于是改完刷新页面还是旧的（第二轮 R3-10）。
     * company-service 的 Jdy2OrgGuard 在这几类写操作成功后调这里：带 user_id 清这个人的成员档案缓存，不带则只清企业摘要缓存。
     */
    public function forgetMeCache(Request $request): JsonResponse
    {
        $companyId = (int) $request->input('company_id', 0);
        $userId = (int) $request->input('user_id', 0);
        if ($companyId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数错误'], 422);
        }
        if ($userId > 0) {
            MeContextCache::forgetProfile($companyId, $userId);
        } else {
            MeContextCache::forgetCompany($companyId);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/v1/internal/jdy2/account-flags  {company_id, user_ids: [...]}（收尾）
     * company-service 的成员列表 / 详情用它给每个成员补两个字段（见 company 的 Jdy2OrgGuard）：
     * 管理员能不能改这个人的手机号、能不能替他代绑微信，口径都是「本企业代开且本人从未登录」，
     * 和后端真正执行拦截的 DelegateBindGuard 是同一个判断，前端据此置灰 / 隐藏入口，不用点了才知道被拒。
     */
    public function accountFlags(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'company_id' => 'required|integer|min:1',
            'user_ids' => 'required|array|min:1|max:300',
            'user_ids.*' => 'integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数错误', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $flags = [];
        foreach (DelegateBindGuard::managedMap($data['user_ids'], (int) $data['company_id']) as $userId => $managed) {
            $flags[(string) $userId] = ['managed' => $managed];
        }

        return response()->json(['flags' => $flags]);
    }

    /**
     * POST /api/v1/internal/jdy2/oa-login/revoke  {company_id, user_id?, forget?}（XG）
     * company-service 在成员换绑、解绑、企业关自动登录时调：作废公众号自动登录签出的令牌；forget = 下次要重新输密码。
     */
    public function revokeOaLogin(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), ['company_id' => 'required|integer|min:1', 'user_id' => 'nullable|integer|min:1', 'forget' => 'nullable|boolean'])->validate();
        $revoked = OaLogin::revoke((int) $data['company_id'], isset($data['user_id']) ? (int) $data['user_id'] : null, (bool) ($data['forget'] ?? false));

        return response()->json(['ok' => true, 'tokens_revoked' => $revoked]);
    }

    /** 上游的 logout 只删当前这一枚 token，用户没有办法把其它设备踢下线 */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $revoked = $user !== null ? (int) $user->tokens()->delete() : 0;
        if ($user !== null) {
            GatewayAuthCache::revokeUser((int) $user->id);
        }

        return response()->json(['message' => '已退出所有设备', 'revoked_count' => $revoked]);
    }
}
