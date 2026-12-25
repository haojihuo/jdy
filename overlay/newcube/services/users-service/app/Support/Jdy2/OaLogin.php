<?php

namespace App\Support\Jdy2;

use App\Domain\Auth\AuthConstants;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（XG，S02-1）：公众号自动登录认不认、它签出来的令牌能做什么。
 *
 *  - 绑定记录在企业库里，管理员能代绑，也能把别人的绑定换成自己的微信，所以它只说明「通知发给谁」。
 *    能不能免密登录看这里的确认记录：本人在这个微信里输过自己的密码（oa-bindlogin），并且此后没改过密码、没换过微信。
 *  - 老的绑定记录没有确认记录，一律要本人再输一次密码。
 *  - 自动登录的令牌带能力标记，只在本企业有效，不能做账号级操作（TokenPolicy）。没有标记的老令牌不再认。
 */
final class OaLogin
{
    /** 公众号自动登录的令牌；另外还带 TokenPolicy::SSO_SCOPED_ABILITY（限本企业） */
    public const ABILITY = 'jdy2:wechat-oa';

    private const TABLE = 'jdy2_oa_login_confirms';

    /** 开关 OA_LOGIN_CONFIRM，缺省关：关着时自动登录和以前一样，只多记一条「本人输过密码」 */
    public static function enabled(): bool
    {
        return (bool) config('jdy2.oa_login_confirm', false);
    }

    public static function tokenName(): string
    {
        return AuthConstants::sessionTokenName(AuthConstants::AUTH_CLIENT_WECHAT_OA);
    }

    /** @return list<string> AuthService::createSessionToken 按会话名取能力 */
    public static function abilitiesFor(string $sessionName): array
    {
        return self::enabled() && $sessionName === self::tokenName() ? ['*', TokenPolicy::SSO_SCOPED_ABILITY, self::ABILITY] : ['*'];
    }

    /** 要按自动登录的规矩管的令牌；开关没开时一律 false */
    public static function isOaToken(mixed $token): bool
    {
        return self::enabled() && $token !== null && (string) ($token->name ?? '') === self::tokenName();
    }

    /** @param array{user_id: int|string}|null $bind company-service 查到的绑定 */
    public static function allows(int $companyId, ?array $bind, string $openid): bool
    {
        if (! self::enabled()) {
            return $bind !== null;
        }
        $userId = (int) ($bind['user_id'] ?? 0);
        if ($companyId <= 0 || $userId <= 0 || $openid === '') {
            return false;
        }
        try {
            $user = User::query()->find($userId);
            $row = DB::table(self::TABLE)->where('company_id', $companyId)->where('user_id', $userId)->first();
        } catch (Throwable $e) {
            // 查不了就当没确认过：让他输一次密码，不放行也不报错
            Log::warning('jdy2.oa_login.confirm_unavailable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return false;
        }

        return $user !== null && $row !== null
            && hash_equals((string) $row->openid_hash, self::openidHash($companyId, $openid))
            && hash_equals((string) $row->password_proof, self::proof($user));
    }

    /** 本人刚在这个微信里输对了密码。这家企业里他以前的自动登录（旧微信的）一起作废 */
    public static function confirm(int $companyId, User $user, string $openid): void
    {
        $now = now();
        try {
            DB::transaction(function () use ($companyId, $user, $openid, $now): void {
                DB::table(self::TABLE)->updateOrInsert(
                    ['company_id' => $companyId, 'user_id' => (int) $user->id],
                    ['openid_hash' => self::openidHash($companyId, $openid), 'password_proof' => self::proof($user), 'confirmed_at' => $now, 'updated_at' => $now, 'created_at' => $now],
                );
                // 一个微信在一家企业只能是一个人
                DB::table(self::TABLE)->where('company_id', $companyId)->where('user_id', '!=', (int) $user->id)
                    ->where('openid_hash', self::openidHash($companyId, $openid))->delete();
            });
        } catch (Throwable $e) {
            // 记不下来不影响这一次登录，只是下次还要再输一遍密码
            Log::error('jdy2.oa_login.confirm_failed', ['company_id' => $companyId, 'user_id' => (int) $user->id, 'error' => $e->getMessage()]);
        }
        if (self::enabled()) {
            self::revoke($companyId, (int) $user->id, false);
        }
    }

    /** 用自动登录进来的人完成了首次改密：他在这个微信里刚输过新旧两个密码，确认记录跟着更新，不用再输一遍 */
    public static function renew(int $companyId, User $user): void
    {
        DB::table(self::TABLE)->where('company_id', $companyId)->where('user_id', (int) $user->id)
            ->update(['password_proof' => self::proof($user->refresh()), 'updated_at' => now()]);
    }

    /**
     * 作废自动登录：$userId 为 null = 整家企业。$forget = 连确认记录一起删（解绑、换绑），下次要重新输密码。
     */
    public static function revoke(int $companyId, ?int $userId, bool $forget): int
    {
        if ($forget) {
            DB::table(self::TABLE)->where('company_id', $companyId)->when($userId !== null, fn ($q) => $q->where('user_id', $userId))->delete();
        }
        $count = (int) PersonalAccessToken::query()->where('name', self::tokenName())->where('company_id', $companyId)
            ->when($userId !== null, fn ($q) => $q->where('tokenable_id', $userId))->delete();
        if ($count > 0) {
            $userId !== null ? GatewayAuthCache::revokeUser($userId) : GatewayAuthCache::revokeCompany($companyId);
        }

        return $count;
    }

    private static function openidHash(int $companyId, string $openid): string
    {
        return hash('sha256', $companyId.'|'.$openid);
    }

    /** 密码一改就对不上。取的是加盐后的密码哈希，推不回密码；不用 APP_KEY，免得几台机器的密钥不一样时互相不认 */
    private static function proof(User $user): string
    {
        return hash('sha256', 'oa-login|'.(int) $user->id.'|'.(string) $user->getAuthPassword());
    }
}
