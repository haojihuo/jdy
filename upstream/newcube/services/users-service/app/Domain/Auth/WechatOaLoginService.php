<?php

namespace App\Domain\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * OA H5 login: exchange OA OAuth code for a company-scoped token (silent login),
 * or issue a bind_ticket when the openid is not yet bound to any user.
 *
 * User lookup/bind goes through the tenant-scoped weixin_member_bind table
 * (company-service internal API), NOT users.wechat_openid/wechat_unionid.
 */
class WechatOaLoginService
{
    private const BIND_TICKET_CACHE_PREFIX = 'wechat_oa_bind_ticket:';

    private const BIND_TICKET_TTL_SECONDS = 300;

    public function __construct(
        private readonly AuthService $auth,
        private readonly WechatOfficialAccountAuthService $oaAuth,
        private readonly CompanyServiceClient $companyClient,
    ) {}

    /**
     * OA H5 silent login: exchange company OA OAuth code for a token or a bind ticket.
     *
     * Lookup path: company-service internal/weixin-member-bind/find-by-openid
     * (tenant DB: weixin_member_bind WHERE openid = ?)
     *
     * @return array{token?: string, user_id?: int, company_id?: int, token_type?: string, bound: bool, bind_ticket?: string, expires_in?: int}
     *
     * @throws WechatOpenidExchangeException
     * @throws ValidationException
     */
    public function loginByOaCode(int $companyId, string $code): array
    {
        $oauth = $this->oaAuth->openidByOAuthCode($companyId, $code);
        $openid = (string) $oauth['openid'];
        $unionid = isset($oauth['unionid']) ? (string) $oauth['unionid'] : null;

        $bind = $this->companyClient->findMemberBindByOpenid($companyId, $openid);

        if (\App\Support\Jdy2\OaLogin::allows($companyId, $bind, $openid)) { // jdy2-xg: confirmed bind only
            $userId = (int) $bind['user_id'];
            $user = User::query()->find($userId);

            if ($user === null) {
                Log::warning('wechat_oa.bound_user_missing', [
                    'company_id' => $companyId,
                    'openid' => $openid,
                    'user_id' => $userId,
                ]);
            } else {
                $this->auth->assertUserAccountLoginable($user);

                $tokenPayload = $this->auth->issueCompanySessionToken(
                    $user,
                    $companyId,
                    null,
                    AuthConstants::AUTH_CLIENT_WECHAT_OA,
                );

                return array_merge($tokenPayload, ['bound' => true]);
            }
        }

        $ticket = Str::uuid()->toString();
        Cache::put(
            self::BIND_TICKET_CACHE_PREFIX.$ticket,
            [
                'openid' => $openid,
                'unionid' => $unionid,
                'company_id' => $companyId,
                'expires_at' => time() + self::BIND_TICKET_TTL_SECONDS, // jdy2-wxbind: ticket expiry
            ],
            now()->addSeconds(self::BIND_TICKET_TTL_SECONDS),
        );

        return [
            'bound' => false,
            'bind_ticket' => $ticket,
            'expires_in' => self::BIND_TICKET_TTL_SECONDS,
        ];
    }

    /**
     * Bind OA openid to an existing user (via mobile + password) and issue a token.
     *
     * Bind path: company-service internal/weixin-member-bind/bind
     * (tenant DB: weixin_member_bind INSERT/UPDATE)
     *
     * @return array{user_id: int, company_id: int, token: string, token_type: string, bound: bool}
     *
     * @throws ValidationException
     */
    public function bindAndLogin(int $companyId, string $bindTicket, string $mobile, string $password): array
    {
        $bindTicket = trim($bindTicket);
        if ($bindTicket === '') {
            ApiError::field('WECHAT_BIND_TICKET_REQUIRED', 'bind_ticket', 'auth.wechat_bind_ticket_required');
        }

        $cacheKey = self::BIND_TICKET_CACHE_PREFIX.$bindTicket;
        $cached = \App\Support\Jdy2\OaBindTicket::take($cacheKey); // jdy2-xg: ticket once

        if (! is_array($cached) || empty($cached['openid'])) {
            ApiError::field('WECHAT_BIND_TICKET_INVALID', 'bind_ticket', 'auth.wechat_bind_ticket_invalid');
        }

        $openid = (string) $cached['openid'];
        $unionid = isset($cached['unionid']) ? (string) $cached['unionid'] : null;
        $ticketCompanyId = (int) ($cached['company_id'] ?? 0);

        if ($ticketCompanyId > 0 && $ticketCompanyId !== $companyId) {
            ApiError::field('WECHAT_COMPANY_MISMATCH', 'company_id', 'auth.wechat_company_mismatch');
        }

        $user = \App\Support\Jdy2\OaBindTicket::keepOnWrongPassword($cacheKey, $cached, fn (): User => $this->authenticateByMobilePassword($mobile, $password)); // jdy2-wxbind: keep ticket

        $bindResult = $this->companyClient->createMemberBind(
            $companyId,
            (int) $user->id,
            $openid,
            $unionid,
        );

        if ($bindResult === null) {
            ApiError::field('WECHAT_BIND_FAILED', 'openid', 'auth.wechat_bind_failed'); // jdy2-xg: confirm after bind
        }
        \App\Support\Jdy2\OaLogin::confirm($companyId, $user, $openid);

        $tokenPayload = $this->auth->issueCompanySessionToken(
            $user,
            $companyId,
            null,
            AuthConstants::AUTH_CLIENT_WECHAT_OA,
        );

        return array_merge($tokenPayload, ['bound' => true]);
    }

    /**
     * @throws ValidationException
     */
    private function authenticateByMobilePassword(string $mobile, string $password): User
    {
        $mobile = trim($mobile);
        if ($mobile === '') {
            ApiError::field('WECHAT_MOBILE_REQUIRED', 'mobile', 'auth.wechat_mobile_required');
        }

        $user = User::query()->where('mobile', $mobile)->first();
        if ($user === null || ! \Illuminate\Support\Facades\Hash::check($password, $user->password)) {
            ApiError::field('WECHAT_MOBILE_OR_PASSWORD_WRONG', 'mobile', 'auth.wechat_mobile_or_password_wrong');
        }

        $this->auth->assertUserAccountLoginable($user); // jdy2-xg: stale initial password
        \App\Support\Jdy2\StaleInitialPassword::check($user, $password, 'mobile');

        return $user;
    }
}
