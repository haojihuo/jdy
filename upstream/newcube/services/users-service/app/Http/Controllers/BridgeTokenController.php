<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthConstants;
use App\Domain\Auth\CompanyServiceClient;
use App\Models\User;
use App\Models\UserCompany;
use App\Support\Jdy2\TokenPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * 身份桥（jdy2/bridge-service，127.0.0.1:9216）给 users-service 的 overlay 新增文件（路由由 BridgeTokenServiceProvider 注册）：
 * 服务间内部接口 POST /api/v1/internal/bridge/issue-token，为「已验过普惠智巡 assertion 的用户」签一枚
 * 与密码登录完全同构的 Sanctum Token（createToken + company_id + 同一套 prune 规则）。不改上游任何类。
 *
 *  鉴权：请求头 X-Internal-Token 必须等于 .env 的 BRIDGE_INTERNAL_TOKEN（12-bridge-service.sh 写入；为空时接口关闭）。
 *  本服务只监听 127.0.0.1，网关不会把 /internal/* 透传出去。
 *
 *  请求：{user_id, company_id, name?}
 *  响应：200 {token, expires_at, user_id, company_id}
 *        403 口令不对 / 未配置；404 用户不存在；409 不是该企业成员或已冻结、账号被平台冻结 / 待激活、企业已暂停或不存在
 *
 * 审计修复 Z-078：
 *  - 口令改用 config('jdy2.bridge_internal_token') 读（原来直接 env()，一旦有人执行 config:cache 就全部 403）。
 *  - 签发前补上和密码登录同样的两项检查：账号没被平台冻结 / 不是待激活；企业存在且没被暂停。
 *    原来只看成员关系，被平台冻结的账号、已暂停的企业仍能经身份桥拿到 token。
 */
class BridgeTokenController extends Controller
{
    public function issueToken(Request $request): JsonResponse
    {
        $expected = (string) config('jdy2.bridge_internal_token', '');
        $given = (string) $request->header('X-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'internal token mismatch'], 403);
        }

        // 服务间调用不一定带 Accept: application/json，手动校验，失败一律 422 JSON（不走 302 重定向）
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
            'name' => 'sometimes|string|max:64',
            // SSO 用户免「首次修改初始密码」：账号仍是初始密码状态时，把密码换成随机值并清掉 must_change_password
            //（默认初始密码不再可用，要密码登录走「找回密码」短信重置）
            'reset_initial_password' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '参数错误', 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $userId = (int) $data['user_id'];
        $companyId = (int) $data['company_id'];

        /** @var User|null $user */
        $user = User::query()->find($userId);
        if ($user === null) {
            return response()->json(['code' => 'USER_NOT_FOUND', 'message' => '用户不存在'], 404);
        }
        /** @var UserCompany|null $membership */
        $membership = UserCompany::query()->where('user_id', $userId)->where('company_id', $companyId)->first();
        if ($membership === null) {
            return response()->json(['code' => 'NOT_MEMBER', 'message' => '用户不是该企业成员'], 409);
        }
        if ((string) $membership->member_status !== 'active') {
            return response()->json(['code' => 'MEMBER_NOT_ACTIVE', 'message' => '成员状态不是 active'], 409);
        }
        // 与 AuthService::assertUserAccountLoginable 同口径：平台冻结、待激活的账号不能登录
        $accountStatus = (int) ($user->status ?? AuthConstants::USER_ACCOUNT_NORMAL);
        if ($accountStatus === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN) {
            return response()->json(['code' => 'ACCOUNT_FROZEN', 'message' => '账号已被平台冻结'], 409);
        }
        if ($accountStatus === AuthConstants::USER_ACCOUNT_PENDING_ACTIVATION) {
            return response()->json(['code' => 'ACCOUNT_PENDING', 'message' => '账号尚未激活'], 409);
        }
        // 与 AuthService::resolveLoginMembership 同口径：企业不存在或已暂停不签发；
        // company-service 一时答不上来（state=unknown）时和密码登录一样不拦，避免它抖动时 SSO 全部失败
        $lookup = app(CompanyServiceClient::class)->lookupCompany($companyId);
        if (($lookup['state'] ?? '') === 'missing') {
            return response()->json(['code' => 'COMPANY_NOT_FOUND', 'message' => '企业不存在'], 409);
        }
        $companyInfo = $lookup['company'] ?? null;
        if (is_array($companyInfo) && ($companyInfo['status'] ?? 'active') !== 'active') {
            return response()->json(['code' => 'COMPANY_SUSPENDED', 'message' => '企业已暂停'], 409);
        }

        $passwordReset = false;
        if (! empty($data['reset_initial_password']) && (bool) $user->must_change_password) {
            // User 模型 password 为 hashed cast，赋明文即自动哈希；随机 32 字节 → 任何人都猜不到，等于关闭了默认初始密码
            $user->forceFill([
                'password' => bin2hex(random_bytes(32)),
                'must_change_password' => false,
            ])->save();
            $passwordReset = true;
        }

        // —— 与 AuthService::createSessionToken 同构 ——
        $ttlMinutes = (int) config('sanctum.expiration', 0);
        $expiresAt = $ttlMinutes > 0 ? now()->addMinutes($ttlMinutes) : null;
        // 收尾（R2-04 遗留）：经身份桥签出的令牌带一个标记，TokenPolicy 据此把它限定在申请的这一家企业里。
        // 对端系统只该替用户进「这家企业」；不加限制的话，这枚令牌还能做账号级的事：给账号绑微信（之后扫码能进他名下所有企业）、
        // 以他的名义新建企业、踢掉他在别处的登录、列出他在别的企业的成员关系。'*' 保留，企业内的业务权限不受影响。
        $newToken = $user->createToken((string) ($data['name'] ?? 'bridge'), ['*', TokenPolicy::SSO_SCOPED_ABILITY], $expiresAt);
        $accessToken = $newToken->accessToken;
        $accessToken->company_id = $companyId;
        $accessToken->save();
        $this->pruneUserTokens($user);

        $membership->forceFill(['last_entered_at' => now()])->save();

        Log::info('bridge.issue_token', ['user_id' => $userId, 'company_id' => $companyId, 'token_id' => $accessToken->id, 'password_reset' => $passwordReset]);

        return response()->json([
            'token' => $newToken->plainTextToken,
            'expires_at' => $expiresAt?->toIso8601String(),
            'user_id' => $userId,
            'company_id' => $companyId,
            'must_change_password' => (bool) $user->must_change_password,
            'password_reset' => $passwordReset,
        ]);
    }

    /** 复刻 AuthService::pruneUserTokens（private，无法复用）：删过期的，再按每人上限只留最新 N 枚 */
    private function pruneUserTokens(User $user): void
    {
        $now = now();
        $expirationMinutes = (int) config('sanctum.expiration', 0);

        $user->tokens()
            ->where(function ($query) use ($now, $expirationMinutes): void {
                $query->where(function ($expiredAt) use ($now): void {
                    $expiredAt->whereNotNull('expires_at')->where('expires_at', '<=', $now);
                });
                if ($expirationMinutes > 0) {
                    $query->orWhere('created_at', '<=', $now->copy()->subMinutes($expirationMinutes));
                }
            })
            ->delete();

        $limit = (int) config('sanctum.token_limit_per_user', 20);
        if ($limit < 1) {
            return;
        }
        $keepIds = $user->tokens()->orderByDesc('id')->limit($limit)->pluck('id');
        if ($keepIds->isEmpty()) {
            return;
        }
        $user->tokens()->whereNotIn('id', $keepIds)->delete();
    }
}
