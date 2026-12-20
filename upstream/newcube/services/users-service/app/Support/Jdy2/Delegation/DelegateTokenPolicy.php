<?php

namespace App\Support\Jdy2\Delegation;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Support\Jdy2\TokenPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托 token 的鉴权复查。
 *
 * 挂法：Jdy2DelegationServiceProvider 在 Jdy2IdentityServiceProvider 之后把 Sanctum 的复查回调换成本类的 check()。
 * 普通 token（能力里没有 jdy2:delegate）原样交给审计的 TokenPolicy::check —— 行为一点不变；
 * 委托 token 走自己的分支，**不查 user_companies**（伙伴员工本来就不是客户企业的成员），改查委托授权表：
 *   - 授权 (user_id, delegation_id, token 上的 company_id) 必须 active、未撤销、未到期、已到 not_before；
 *     token 上的企业和授权上的企业不一致 → 不认（防「改了 company_id 拿去用别家」）；
 *   - 账号被平台冻结 / 待激活 → 不认；
 *   - 绝对有效期 8 小时（从签发算，不看 expires_at 是否被人改长）、空闲 30 分钟；
 *   - 账号级接口一律 403（不是 401：令牌本身没失效，别把人登出），清单见 DENIED_PATHS。
 * 复查本身出错（库抖动）回 503，与 TokenPolicy 同一口径。
 */
final class DelegateTokenPolicy
{
    public const ABILITY = 'jdy2:delegate';

    public const ABILITY_PREFIX = 'jdy2:delegate:';

    /**
     * 委托 token 不许调的接口：会影响这家企业之外、或属于「账号本人」而不是「这次委托」的操作。
     * 也不许拿委托 token 再换一个委托 token（防止委托套委托、绕开「必须伙伴本人会话」这一条）。
     */
    private const DENIED_PATHS = [
        'api/v1/auth/change-password',
        'api/v1/auth/create-enterprise',
        'api/v1/auth/logout-all',
        'api/v1/auth/memberships',
        'api/v1/auth/wechat/*',
        'api/v1/auth/delegate/exchange',
        // users-service 的成员 / 角色管理接口：企业管理动作，永不委托（网关也有黑名单兜底）
        'api/v1/users',
        'api/v1/users/*',
        'api/v1/role',
        'api/v1/role/*',
    ];

    /** /users/menu 是 CUBE 运行态要的菜单，单独放行（在 users/* 里） */
    private const ALLOWED_EXCEPTIONS = [
        'api/v1/users/menu',
    ];

    /** 委托单号；不是委托 token 返回 0；带了委托标记却解析不出单号返回 -1（一律不认） */
    public static function delegationIdOf(mixed $accessToken): int
    {
        $abilities = $accessToken->abilities ?? null;
        if (! is_array($abilities)) {
            return 0;
        }
        $marked = in_array(self::ABILITY, $abilities, true);
        $id = 0;
        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::ABILITY_PREFIX)) {
                $tail = substr($ability, strlen(self::ABILITY_PREFIX));
                if (ctype_digit($tail) && (int) $tail > 0) {
                    if ($id > 0 && $id !== (int) $tail) {
                        return -1; // 一枚 token 只能属于一张委托单
                    }
                    $id = (int) $tail;
                    $marked = true;
                }
            }
        }
        if (! $marked) {
            return 0;
        }

        return $id > 0 ? $id : -1;
    }

    public static function isDelegate(mixed $accessToken): bool
    {
        return self::delegationIdOf($accessToken) !== 0;
    }

    public static function check(mixed $accessToken, bool $isValid): bool
    {
        $delegationId = self::delegationIdOf($accessToken);
        if ($delegationId === 0) {
            return TokenPolicy::check($accessToken, $isValid);
        }
        if (! $isValid || $delegationId < 0) {
            return false;
        }

        if (app()->bound('request')) {
            $request = request();
            if ($request->is(...self::DENIED_PATHS) && ! $request->is(...self::ALLOWED_EXCEPTIONS)) {
                throw new AccessDeniedHttpException('委托会话不能进行账号级操作，请回到自己的账号中处理');
            }
        }

        try {
            return self::passes($accessToken, $delegationId);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.token_check_failed', ['error' => $e->getMessage()]);

            throw new ServiceUnavailableHttpException(2, '登录状态校验暂时不可用，请稍后重试');
        }
    }

    private static function passes(mixed $accessToken, int $delegationId): bool
    {
        $user = $accessToken->tokenable ?? null;
        if (! $user instanceof User) {
            return false;
        }
        $status = (int) ($user->status ?? AuthConstants::USER_ACCOUNT_NORMAL);
        if ($status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN || $status === AuthConstants::USER_ACCOUNT_PENDING_ACTIVATION) {
            return false;
        }

        $companyId = $accessToken->company_id !== null ? (int) $accessToken->company_id : 0;
        if ($companyId <= 0) {
            return false;
        }

        $now = Carbon::now();
        $createdAt = $accessToken->created_at ?? null;
        if ($createdAt === null) {
            return false;
        }
        $maxHours = (int) config('jdy2_delegation.max_hours', 8);
        if (Carbon::parse($createdAt)->lt($now->copy()->subHours($maxHours))) {
            return false;
        }

        // 空闲：last_used_at 是降频写的（Jdy2PersonalAccessToken，默认 300 秒），把降频间隔让出来，免得提前判超时
        $idle = (int) config('jdy2_delegation.idle_minutes', 30);
        $grace = (int) config('jdy2.token_touch_seconds', 300);
        $lastSeen = $accessToken->last_used_at ?? $createdAt;
        if (Carbon::parse($lastSeen)->lt($now->copy()->subMinutes($idle)->subSeconds($grace))) {
            return false;
        }

        return DelegateGrants::activeGrant((int) $user->id, $delegationId, $companyId) !== null;
    }
}
