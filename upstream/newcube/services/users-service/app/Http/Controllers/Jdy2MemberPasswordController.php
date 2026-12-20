<?php

namespace App\Http\Controllers;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Models\UserCompany;
use App\Support\Jdy2\GatewayAuthCache;
use App\Support\Jdy2\ProvisionPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2）：管理员重置成员密码的执行端（服务间接口，路由由 Jdy2IdentityServiceProvider 注册）。
 *
 *   POST /api/v1/internal/jdy2/member-password-reset  {user_id, company_id, operator_user_id}
 *        → {initial_password, must_change_password: true, tokens_revoked}
 *
 * 只由 company-service 的 Jdy2MemberPasswordController 调（它已核对：操作者是本企业有成员管理权的超管 / 管理员、目标级别更低、不是本人 / 创建人）。
 * 这里再守住「平台账号是全局的」这一条：
 *  - 目标必须是这家企业的成员，且不是任何企业的创建人；
 *  - 目标的平台账号不能还属于别的企业（含停用 / 冻结的成员关系）——否则 A 企业管理员重置后就能以他的身份登录 B 企业。
 *    这种账号只能本人改密（或走找回密码），返回 409 MEMBER_HAS_OTHER_COMPANIES。
 * 重置成什么（用户 2026-12-19 定的规矩，G3）：重置为平台约定的初始密码（DEFAULT_PROVISION_PASSWORD，就是新员工开户用的 123456），
 * 同时 must_change_password=1（下次登录必须先改密）、吊销他的全部 token（旧会话立即失效）、清掉账号维度的登录失败锁定。
 * 初始密码没配置（不到 6 位）时 ProvisionPassword::require 抛 422，不重置。密码本身不写日志。
 */
class Jdy2MemberPasswordController extends Controller
{
    public function reset(Request $request): JsonResponse
    {
        // 这条接口会返回别人的密码：不管全局「服务间口令」开关是否强制，这里一律要口令且必须对（没配置口令 = 关闭此功能）
        $expected = (string) config('services.internal.token', '');
        $given = (string) $request->header('X-Internal-Service-Token', '');
        if ($expected === '') {
            return $this->fail(503, 'RESET_UNAVAILABLE', '重置密码暂不可用（服务间口令未配置），请联系平台运维');
        }
        if ($given === '' || ! hash_equals($expected, $given)) {
            return $this->fail(403, 'INTERNAL_TOKEN_INVALID', 'internal service token required');
        }
        $v = Validator::make($request->all(), [
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
            'operator_user_id' => 'required|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数错误', 'errors' => $v->errors()], 422);
        }
        $userId = (int) $v->validated()['user_id'];
        $companyId = (int) $v->validated()['company_id'];
        $operatorId = (int) $v->validated()['operator_user_id'];
        if ($userId === $operatorId) {
            return $this->fail(409, 'SELF_FORBIDDEN', '不能重置自己的密码，请到「个人中心 → 修改密码」修改');
        }

        /** @var User|null $user */
        $user = User::query()->find($userId);
        $memberships = UserCompany::query()->where('user_id', $userId)->get(['company_id', 'is_owner', 'member_status']);
        $here = $memberships->firstWhere('company_id', $companyId);
        if ($user === null || $here === null) {
            return $this->fail(404, 'MEMBER_NOT_FOUND', '该成员不是本企业的成员');
        }
        if ($memberships->contains(fn ($m) => (bool) $m->is_owner)) {
            return $this->fail(403, 'OWNER_PASSWORD_SELF_ONLY', '企业创建人的密码只能由本人修改');
        }
        if ($memberships->contains(fn ($m) => (int) $m->company_id !== $companyId)) {
            return $this->fail(409, 'MEMBER_HAS_OTHER_COMPANIES',
                '该成员的平台账号还加入了其他企业，为保护他在其他企业的身份，管理员不能重置他的密码；请他本人用原密码登录后修改，或联系平台客服。');
        }

        try {
            $temp = ProvisionPassword::require();
        } catch (\Illuminate\Validation\ValidationException) {
            return $this->fail(503, 'RESET_UNAVAILABLE', '平台还没配置初始密码，暂时不能重置，请联系平台运维');
        }
        $revoked = DB::transaction(function () use ($user, $temp): int {
            $user->forceFill(['password' => $temp, 'must_change_password' => true])->save();

            return (int) PersonalAccessToken::query()->where('tokenable_id', $user->id)->delete();
        });
        GatewayAuthCache::revokeUser($userId);
        if (is_string($user->mobile) && $user->mobile !== '') {
            RateLimiter::clear('jdy2:login-fail:'.$user->mobile); // Jdy2IdentityGuard 的账号维度锁定
        }

        Log::info('jdy2.member_password_reset', [
            'user_id' => $userId, 'company_id' => $companyId, 'operator_user_id' => $operatorId, 'tokens_revoked' => $revoked,
        ]);

        return response()->json([
            'initial_password' => $temp,
            'must_change_password' => true,
            'tokens_revoked' => $revoked,
        ])->header('Cache-Control', 'no-store');
    }

    private function fail(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
