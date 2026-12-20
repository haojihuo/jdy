<?php

namespace App\Domain\Auth;

class WechatOfficialAccountAuthService
{
    private const OAUTH_AUTHORIZE_URL = 'https://open.weixin.qq.com/connect/oauth2/authorize';

    public function __construct(
        private readonly CompanyServiceClient $companyClient,
        private readonly WechatSnsOAuthClient $snsOAuth,
    ) {}

    /**
     * 根据企业微信配置生成公众号网页授权 URL（前端跳转后回调携带 code）。
     *
     * @return array{authorize_url: string, appid: string, scope: string, state: string, company_id: int}
     *
     * @throws WechatOpenidExchangeException
     */
    public function buildOAuthAuthorizeUrl(
        int $companyId,
        string $redirectUri,
        ?string $state = null,
        ?string $scope = null,
    ): array {
        $config = $this->resolveWechatConfig($companyId);

        $scope = $this->normalizeScope($scope);
        $state = $state ?? '';

        $query = http_build_query([
            'appid' => $config->appId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'authorize_url' => self::OAUTH_AUTHORIZE_URL.'?'.$query.'#wechat_redirect',
            'appid' => $config->appId,
            'scope' => $scope,
            'state' => $state,
            'company_id' => $companyId,
        ];
    }

    /**
     * 使用企业微信配置与 OAuth code 换取 openid（不落库、不签发 Token）。
     *
     * @return array{openid: string, unionid?: string}
     *
     * @throws WechatOpenidExchangeException
     */
    public function openidByOAuthCode(int $companyId, string $code): array
    {
        $config = $this->resolveWechatConfig($companyId);
        $timeout = (int) config('wechat.official_account.timeout', 10);

        return $this->snsOAuth->exchangeCode($config->appId, $config->appSecret, $code, $timeout);
    }

    /**
     * @throws WechatOpenidExchangeException
     */
    private function resolveWechatConfig(int $companyId): CompanyWechatConfig
    {
        try {
            return $this->companyClient->wechatConfigByCompanyId($companyId);
        } catch (CompanyWechatConfigException $e) {
            throw new WechatOpenidExchangeException($e->getMessage(), $e->httpStatus);
        }
    }

    private function normalizeScope(?string $scope): string
    {
        if ($scope === 'snsapi_base' || $scope === 'snsapi_userinfo') {
            return $scope;
        }

        $default = config('wechat.official_account.oauth_scope', 'snsapi_userinfo');

        return $default === 'snsapi_base' ? 'snsapi_base' : 'snsapi_userinfo';
    }
}
