<?php

namespace App\Domain\Auth;

/**
 * 微信开放平台 · 网站应用扫码登录（qrconnect + sns/oauth2/access_token）。
 */
class WechatOpenPlatformAuthService
{
    public function __construct(
        private readonly WechatSnsOAuthClient $snsOAuth,
    ) {}

    /**
     * @return array{openid: string, unionid?: string}
     *
     * @throws WechatOpenidExchangeException
     */
    public function openidByOAuthCode(string $code): array
    {
        $appId = (string) config('wechat.open_platform.app_id', '');
        $secret = (string) config('wechat.open_platform.secret', '');
        $timeout = (int) config('wechat.open_platform.timeout', 10);

        if ($appId === '' || $secret === '') {
            throw new WechatOpenidExchangeException(
                '微信开放平台未配置，请在 users-service 配置 WECHAT_OPEN_APP_ID 与 WECHAT_OPEN_APP_SECRET。',
                503,
            );
        }

        return $this->snsOAuth->exchangeCode($appId, $secret, $code, $timeout);
    }
}
