<?php

namespace App\Domain\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 微信 sns/oauth2/access_token：公众号网页授权与开放平台网站应用扫码登录共用。
 */
final class WechatSnsOAuthClient
{
    private const OAUTH_ACCESS_TOKEN_URL = 'https://api.weixin.qq.com/sns/oauth2/access_token';

    /**
     * @return array{openid: string, unionid?: string}
     *
     * @throws WechatOpenidExchangeException
     */
    public function exchangeCode(string $appId, string $secret, string $code, int $timeoutSeconds = 10): array
    {
        if ($appId === '' || $secret === '') {
            throw WechatOpenidExchangeException::oauthNotConfigured();
        }

        // jdy2-wxbind: safe http
        $response = \App\Support\Jdy2\WeixinHttp::timeout(max(1, $timeoutSeconds))
            ->get(config('jdy2_weixin.api_base_url', 'https://api.weixin.qq.com').'/sns/oauth2/access_token', [
                'appid' => $appId,
                'secret' => $secret,
                'code' => $code,
                'grant_type' => 'authorization_code',
            ]);

        if ($response->failed()) {
            Log::warning('wechat sns oauth2 access_token request failed', [
                'status' => $response->status(),
            ]);

            throw WechatOpenidExchangeException::apiUnavailable();
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw WechatOpenidExchangeException::invalidResponse();
        }

        if (isset($payload['errcode']) && (int) $payload['errcode'] !== 0) {
            $errcode = (int) $payload['errcode'];
            $errmsg = is_string($payload['errmsg'] ?? null) ? $payload['errmsg'] : '';

            Log::info('wechat sns oauth2 access_token business error', [
                'errcode' => $errcode,
                'errmsg' => $errmsg,
            ]);

            throw WechatOpenidExchangeException::fromWechatErrcode($errcode);
        }

        $openid = $payload['openid'] ?? null;
        if (! is_string($openid) || $openid === '') {
            throw WechatOpenidExchangeException::missingOpenid();
        }

        $result = ['openid' => $openid];
        if (isset($payload['unionid']) && is_string($payload['unionid']) && $payload['unionid'] !== '') {
            $result['unionid'] = $payload['unionid'];
        }

        return $result;
    }
}
