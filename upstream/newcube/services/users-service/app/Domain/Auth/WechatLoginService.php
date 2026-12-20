<?php

namespace App\Domain\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * WeChat QR login: exchange OAuth code for a short-lived ticket, then pick company.
 *
 * Login only supports open_platform (website app). OA H5 uses authorize-url / openid.
 */
class WechatLoginService
{
    private const TICKET_CACHE_PREFIX = 'wechat_login_ticket:';

    private const TICKET_TTL_SECONDS = 300;

    public function __construct(
        private readonly AuthService $auth,
        private readonly WechatOpenPlatformAuthService $openPlatformAuth,
    ) {}

    /**
     * @return array{
     *   user_id: int,
     *   companies: list<array{company_id: int, company_name: string|null}>,
     *   wechat_login_ticket: string,
     *   expires_in: int
     * }
     *
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    public function companiesForCode(string $code, string $channel = WechatBindService::CHANNEL_OPEN_PLATFORM): array
    {
        $oauth = $this->exchangeOAuthByChannel($code, $channel);
        $openid = (string) $oauth['openid'];
        $unionid = isset($oauth['unionid']) ? (string) $oauth['unionid'] : null;

        $user = $this->findUserByWechatIdentity($unionid, $openid);
        if ($user === null) {
            ApiError::field('WECHAT_NOT_BOUND', 'code', 'auth.wechat_not_bound');
        }

        $companiesPayload = $this->auth->companiesForUser($user);

        $ticket = Str::uuid()->toString();
        Cache::put(
            self::TICKET_CACHE_PREFIX.$ticket,
            (int) $user->id,
            now()->addSeconds(self::TICKET_TTL_SECONDS),
        );

        return [
            'user_id' => $companiesPayload['user_id'],
            'companies' => $companiesPayload['companies'],
            'wechat_login_ticket' => $ticket,
            'expires_in' => self::TICKET_TTL_SECONDS,
        ];
    }

    /**
     * @return array{user_id: int, company_id: int, token: string, token_type: string}
     *
     * @throws ValidationException
     */
    public function loginWithTicket(
        string $ticket,
        int $companyId,
        string $client = AuthConstants::AUTH_CLIENT_PC,
    ): array
    {
        $ticket = trim($ticket);
        if ($ticket === '') {
            ApiError::field('WECHAT_TICKET_REQUIRED', 'wechat_login_ticket', 'auth.wechat_ticket_required');
        }

        $cacheKey = self::TICKET_CACHE_PREFIX.$ticket;
        $userId = Cache::pull($cacheKey);

        if (! is_int($userId) && ! is_numeric($userId)) {
            ApiError::field('WECHAT_TICKET_INVALID', 'wechat_login_ticket', 'auth.wechat_ticket_invalid');
        }

        $user = User::query()->find((int) $userId);
        if ($user === null) {
            ApiError::field('WECHAT_TICKET_INVALID', 'wechat_login_ticket', 'auth.wechat_ticket_invalid');
        }

        return $this->auth->issueCompanySessionToken($user, $companyId, null, $client);
    }

    /**
     * @return array{openid: string, unionid?: string}
     *
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    private function exchangeOAuthByChannel(string $code, string $channel): array
    {
        if ($channel === WechatBindService::CHANNEL_OPEN_PLATFORM) {
            return $this->openPlatformAuth->openidByOAuthCode($code);
        }

        // OA login path removed (was broken: missing company_id). Use authorize-url/openid for H5.
        ApiError::field('WECHAT_CHANNEL_UNSUPPORTED', 'channel', 'auth.wechat_channel_unsupported');
    }

    private function findUserByWechatIdentity(?string $unionid, string $openid): ?User
    {
        if ($unionid !== null && $unionid !== '') {
            $byUnionid = User::query()->where('wechat_unionid', $unionid)->first();
            if ($byUnionid !== null) {
                return $byUnionid;
            }
        }

        return User::query()->where('wechat_openid', $openid)->first();
    }
}
