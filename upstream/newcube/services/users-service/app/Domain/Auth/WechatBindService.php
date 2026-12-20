<?php

namespace App\Domain\Auth;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * 已登录用户绑定微信（平台级 wechat_unionid / wechat_openid）。
 *
 * channel:
 * - oa：公众号网页授权 code
 * - open_platform：开放平台网站应用扫码登录 code
 */
class WechatBindService
{
    public const CHANNEL_OA = 'oa';

    public const CHANNEL_OPEN_PLATFORM = 'open_platform';

    public function __construct(
        private readonly WechatOfficialAccountAuthService $wechatAuth,
        private readonly WechatOpenPlatformAuthService $openPlatformAuth,
    ) {}

    /**
     * @return array{user_id: int, wechat_bound: bool, wechat_bound_at: string|null}
     *
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    public function bindForUser(
        User $user,
        string $code,
        string $channel = self::CHANNEL_OPEN_PLATFORM,
        ?int $companyId = null,
    ): array {
        if ((int) $user->status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN) {
            ApiError::field('WECHAT_ACCOUNT_FROZEN', 'code', 'auth.wechat_account_frozen');
        }

        if ($this->isWechatBound($user)) {
            ApiError::field('WECHAT_ALREADY_BOUND', 'code', 'auth.wechat_already_bound');
        }

        $oauth = $this->exchangeOAuthByChannel($code, $channel, $companyId);
        $openid = (string) $oauth['openid'];
        $unionid = isset($oauth['unionid']) ? (string) $oauth['unionid'] : null;

        $this->assertWechatIdentityAvailable($unionid, $openid, (int) $user->id);

        $payload = [
            'wechat_openid' => $openid,
            'wechat_bound_at' => now(),
        ];

        if ($unionid !== null && $unionid !== '') {
            $payload['wechat_unionid'] = $unionid;
        }

        $user->forceFill($payload)->save();
        $user->refresh();

        return [
            'user_id' => (int) $user->id,
            'wechat_bound' => true,
            'wechat_bound_at' => $user->wechat_bound_at?->toIso8601String(),
        ];
    }

    public function isWechatBound(User $user): bool
    {
        if (is_string($user->wechat_unionid) && $user->wechat_unionid !== '') {
            return true;
        }

        return is_string($user->wechat_openid) && $user->wechat_openid !== '';
    }

    /**
     * @return array{user_id: int, wechat_bound: bool, wechat_bound_at: null}
     *
     * @throws ValidationException
     */
    public function unbindForUser(User $user): array
    {
        if (! $this->isWechatBound($user)) {
            ApiError::field('WECHAT_NOT_BOUND_CURRENT', 'wechat', 'auth.wechat_not_bound_current');
        }

        $user->forceFill([
            'wechat_unionid' => null,
            'wechat_openid' => null,
            'wechat_bound_at' => null,
        ])->save();
        $user->refresh();

        return [
            'user_id' => (int) $user->id,
            'wechat_bound' => false,
            'wechat_bound_at' => null,
        ];
    }

    /**
     * @return array{openid: string, unionid?: string}
     *
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    private function exchangeOAuthByChannel(string $code, string $channel, ?int $companyId = null): array
    {
        if ($channel === self::CHANNEL_OPEN_PLATFORM) {
            return $this->openPlatformAuth->openidByOAuthCode($code);
        }

        if ($channel !== self::CHANNEL_OA) {
            ApiError::field('WECHAT_CHANNEL_INVALID', 'channel', 'auth.wechat_channel_invalid');
        }

        if ($companyId === null || $companyId < 1) {
            ApiError::field('WECHAT_COMPANY_ID_REQUIRED', 'company_id', 'auth.wechat_company_id_required');
        }

        return $this->wechatAuth->openidByOAuthCode($companyId, $code);
    }

    /**
     * @throws ValidationException
     */
    private function assertWechatIdentityAvailable(?string $unionid, string $openid, int $excludeUserId): void
    {
        if ($unionid !== null && $unionid !== '') {
            $existing = User::query()
                ->where('wechat_unionid', $unionid)
                ->where('id', '!=', $excludeUserId)
                ->first();

            if ($existing !== null) {
                ApiError::field('WECHAT_ALREADY_TAKEN', 'code', 'auth.wechat_already_taken');
            }

            return;
        }

        $existing = User::query()
            ->where('wechat_openid', $openid)
            ->where('id', '!=', $excludeUserId)
            ->first();

        if ($existing !== null) {
            ApiError::field('WECHAT_ALREADY_TAKEN', 'code', 'auth.wechat_already_taken');
        }
    }
}
