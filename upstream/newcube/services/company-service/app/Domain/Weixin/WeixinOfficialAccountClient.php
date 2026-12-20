<?php

namespace App\Domain\Weixin;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * WeChat Official Account cgi-bin access_token (cached) + menu/create.
 */
class WeixinOfficialAccountClient
{
    private const OAUTH_AUTHORIZE_URL = 'https://open.weixin.qq.com/connect/oauth2/authorize';

    public function __construct(
        private readonly WeixinConfigService $weixinConfig,
    ) {}

    /**
     * Build OA webpage OAuth authorize URL (company AppId).
     *
     * @return array{authorize_url: string, appid: string, scope: string, state: string}
     *
     * @throws ValidationException
     */
    public function buildOAuthAuthorizeUrl(
        int $companyId,
        string $redirectUri,
        string $state = '',
        ?string $scope = null,
    ): array {
        $credentials = $this->requireCredentials($companyId);
        $scope = $this->normalizeOAuthScope($scope);

        $query = http_build_query([
            'appid' => $credentials['appid'],
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return [
            'authorize_url' => self::OAUTH_AUTHORIZE_URL.'?'.$query.'#wechat_redirect',
            'appid' => $credentials['appid'],
            'scope' => $scope,
            'state' => $state,
        ];
    }

    /**
     * Exchange webpage OAuth code for openid (+ optional sns access_token).
     *
     * @return array{openid: string, unionid?: string, access_token?: string, scope?: string}
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function exchangeOAuthCode(int $companyId, string $code): array
    {
        $credentials = $this->requireCredentials($companyId);
        $code = trim($code);
        if ($code === '') {
            throw ValidationException::withMessages([
                'code' => ['缺少微信授权 code'],
            ]);
        }

        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)->acceptJson()->get($base.'/sns/oauth2/access_token', [
            'appid' => $credentials['appid'],
            'secret' => $credentials['appsecret'],
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('WeChat OAuth HTTP '.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('WeChat OAuth returned non-JSON');
        }

        $errcode = (int) ($json['errcode'] ?? 0);
        if ($errcode !== 0) {
            $errmsg = (string) ($json['errmsg'] ?? 'oauth failed');
            throw ValidationException::withMessages([
                'wechat' => ["微信授权失败：{$errmsg} (errcode={$errcode})"],
            ]);
        }

        $openid = trim((string) ($json['openid'] ?? ''));
        if ($openid === '') {
            throw ValidationException::withMessages([
                'wechat' => ['微信授权未返回 openid'],
            ]);
        }

        $out = [
            'openid' => $openid,
            'access_token' => trim((string) ($json['access_token'] ?? '')),
            'scope' => trim((string) ($json['scope'] ?? '')),
        ];
        $unionid = trim((string) ($json['unionid'] ?? ''));
        if ($unionid !== '') {
            $out['unionid'] = $unionid;
        }

        return $out;
    }

    /**
     * GET sns/userinfo (requires snsapi_userinfo oauth token).
     *
     * @return array<string, mixed>|null
     */
    public function getSnsUserInfo(string $oauthAccessToken, string $openid): ?array
    {
        $oauthAccessToken = trim($oauthAccessToken);
        $openid = trim($openid);
        if ($oauthAccessToken === '' || $openid === '') {
            return null;
        }

        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)->acceptJson()->get($base.'/sns/userinfo', [
            'access_token' => $oauthAccessToken,
            'openid' => $openid,
            'lang' => 'zh_CN',
        ]);

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json) || ! empty($json['errcode'])) {
            return null;
        }

        return $json;
    }

    private function normalizeOAuthScope(?string $scope): string
    {
        $scope = strtolower(trim((string) $scope));
        if ($scope === 'snsapi_base') {
            return 'snsapi_base';
        }

        return 'snsapi_userinfo';
    }

    /**
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function getAccessToken(int $companyId): string
    {
        $credentials = $this->requireCredentials($companyId);
        $appid = $credentials['appid'];
        $secret = $credentials['appsecret'];
        $cacheKey = \App\Jdy2Weixin\TokenStore::key($appid, $secret); // jdy2-wxbind: token key

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        return \App\Jdy2Weixin\TokenStore::once($cacheKey, fn (): string => $this->fetchAndCacheToken($appid, $secret, $cacheKey)); // jdy2-wxbind: token lock
    }

    /**
     * Invalidate cached token (e.g. after 40001/42001).
     */
    public function forgetAccessToken(int $companyId): void
    {
        $credentials = $this->weixinConfig->credentialsForCompany($companyId);
        $appid = trim((string) ($credentials['appid'] ?? ''));
        if ($appid !== '') {
            Cache::forget(\App\Jdy2Weixin\TokenStore::key($appid, (string) ($credentials['appsecret'] ?? ''))); // jdy2-wxbind: token forget
        }
    }

    /**
     * POST cgi-bin/menu/create. Retries once on invalid token.
     *
     * @param  array{button: list<array<string, mixed>>}  $menuBody
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function createMenu(int $companyId, array $menuBody): array
    {
        return $this->postCgiBin($companyId, '/cgi-bin/menu/create', $menuBody, "\u{5fae}\u{4fe1}\u{83dc}\u{5355}\u{53d1}\u{5e03}\u{5931}\u{8d25}");
    }

    /**
     * POST cgi-bin/message/custom/send (????).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function sendCustomMessage(int $companyId, array $body): array
    {
        return $this->postCgiBin($companyId, '/cgi-bin/message/custom/send', $body, "\u{5ba2}\u{670d}\u{6d88}\u{606f}\u{63a8}\u{9001}\u{5931}\u{8d25}");
    }

    /**
     * POST cgi-bin/message/template/send (????).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function sendTemplateMessage(int $companyId, array $body): array
    {
        return $this->postCgiBin($companyId, '/cgi-bin/message/template/send', $body, "\u{6a21}\u{677f}\u{6d88}\u{606f}\u{63a8}\u{9001}\u{5931}\u{8d25}");
    }

    /**
     * POST cgi-bin/media/upload (temporary media). Returns media_id.
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function uploadTemporaryMedia(int $companyId, string $type, string $absolutePath, string $filename): string
    {
        $type = strtolower(trim($type));
        if (! in_array($type, ['image', 'thumb', 'voice', 'video'], true)) {
            throw ValidationException::withMessages([
                'media' => ["\u{4e0d}\u{652f}\u{6301}\u{7684}\u{5a92}\u{4f53}\u{7c7b}\u{578b}"],
            ]);
        }
        if (! is_file($absolutePath)) {
            throw ValidationException::withMessages([
                'media' => ["\u{5a92}\u{4f53}\u{6587}\u{4ef6}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $result = $this->postMultipart($companyId, '/cgi-bin/media/upload', $type, $absolutePath, $filename, false);
        $errcode = (int) ($result['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            $result = $this->postMultipart($companyId, '/cgi-bin/media/upload', $type, $absolutePath, $filename, true);
            $errcode = (int) ($result['errcode'] ?? 0);
        }

        if ($errcode !== 0) {
            $errmsg = (string) ($result['errmsg'] ?? 'wechat media upload failed');
            throw ValidationException::withMessages([
                'wechat' => ["\u{4e0a}\u{4f20}\u{5a92}\u{4f53}\u{5931}\u{8d25}\u{ff1a}{$errmsg} (errcode={$errcode})"],
            ]);
        }

        $mediaId = trim((string) ($result['media_id'] ?? $result['thumb_media_id'] ?? ''));
        if ($mediaId === '') {
            throw ValidationException::withMessages([
                'wechat' => ["\u{4e0a}\u{4f20}\u{5a92}\u{4f53}\u{5931}\u{8d25}\u{ff1a}\u{672a}\u{8fd4}\u{56de} media_id"],
            ]);
        }

        return $mediaId;
    }

    /**
     * POST cgi-bin/media/uploadnews — build mpnews media_id from articles.
     *
     * @param  list<array<string, mixed>>  $articles
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function uploadNews(int $companyId, array $articles): array
    {
        return $this->postCgiBin(
            $companyId,
            '/cgi-bin/media/uploadnews',
            ['articles' => $articles],
            "\u{4e0a}\u{4f20}\u{56fe}\u{6587}\u{7d20}\u{6750}\u{5931}\u{8d25}"
        );
    }

    /**
     * POST cgi-bin/message/mass/sendall — broadcast to all followers.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function massSendAll(int $companyId, array $body): array
    {
        return $this->postCgiBin(
            $companyId,
            '/cgi-bin/message/mass/sendall',
            $body,
            "\u{7fa4}\u{53d1}\u{6d88}\u{606f}\u{5931}\u{8d25}"
        );
    }

    /**
     * POST cgi-bin/draft/add — WeChat draft-box news (fallback when uploadnews is unauthorized).
     *
     * @param  list<array<string, mixed>>  $articles
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function draftAdd(int $companyId, array $articles): array
    {
        return $this->postCgiBin(
            $companyId,
            '/cgi-bin/draft/add',
            ['articles' => $articles],
            "\u{521b}\u{5efa}\u{8349}\u{7a3f}\u{7bb1}\u{56fe}\u{6587}\u{5931}\u{8d25}"
        );
    }

    /**
     * POST cgi-bin/material/add_material — permanent image for draft thumb.
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function uploadPermanentImage(int $companyId, string $absolutePath, string $filename): string
    {
        if (! is_file($absolutePath)) {
            throw ValidationException::withMessages([
                'media' => ["\u{5a92}\u{4f53}\u{6587}\u{4ef6}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $result = $this->postMultipart($companyId, '/cgi-bin/material/add_material', 'image', $absolutePath, $filename, false);
        $errcode = (int) ($result['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            $result = $this->postMultipart($companyId, '/cgi-bin/material/add_material', 'image', $absolutePath, $filename, true);
            $errcode = (int) ($result['errcode'] ?? 0);
        }

        if ($errcode !== 0) {
            $errmsg = (string) ($result['errmsg'] ?? 'material upload failed');
            throw ValidationException::withMessages([
                'wechat' => ["\u{4e0a}\u{4f20}\u{6c38}\u{4e45}\u{7d20}\u{6750}\u{5931}\u{8d25}\u{ff1a}{$errmsg} (errcode={$errcode})"],
            ]);
        }

        $mediaId = trim((string) ($result['media_id'] ?? ''));
        if ($mediaId === '') {
            throw ValidationException::withMessages([
                'wechat' => ["\u{4e0a}\u{4f20}\u{6c38}\u{4e45}\u{7d20}\u{6750}\u{5931}\u{8d25}\u{ff1a}\u{672a}\u{8fd4}\u{56de} media_id"],
            ]);
        }

        return $mediaId;
    }

    /**
     * Soft CGI call for capability probing (does not throw on WeChat business errcode).
     *
     * @param  array<string, mixed>  $body
     * @return array{errcode: int, errmsg: string, raw: array<string, mixed>}
     */
    public function probePostCgiBin(int $companyId, string $path, array $body = []): array
    {
        $result = $this->postJson($companyId, $path, $body, false);
        $errcode = (int) ($result['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            $result = $this->postJson($companyId, $path, $body, true);
            $errcode = (int) ($result['errcode'] ?? 0);
        }

        return [
            'errcode' => $errcode,
            'errmsg' => (string) ($result['errmsg'] ?? ''),
            'raw' => $result,
        ];
    }

    /**
     * Soft CGI GET for capability probing.
     *
     * @return array{errcode: int, errmsg: string, raw: array<string, mixed>}
     */
    public function probeGetCgiBin(int $companyId, string $path): array
    {
        $result = $this->getJson($companyId, $path, false);
        $errcode = (int) ($result['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            $result = $this->getJson($companyId, $path, true);
            $errcode = (int) ($result['errcode'] ?? 0);
        }

        return [
            'errcode' => $errcode,
            'errmsg' => (string) ($result['errmsg'] ?? ''),
            'raw' => $result,
        ];
    }

    /**
     * @return array{appid: string, appsecret: string}
     *
     * @throws ValidationException
     */
    public function credentialsOrFail(int $companyId): array
    {
        return $this->requireCredentials($companyId);
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(int $companyId, string $path, bool $forceRefresh): array
    {
        if ($forceRefresh) {
            $this->forgetAccessToken($companyId);
        }
        $token = $this->getAccessToken($companyId);
        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)
            ->acceptJson()
            ->get($base.$path, ['access_token' => $token]);

        if (! $response->successful()) {
            throw new RuntimeException('WeChat '.$path.' HTTP '.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('WeChat '.$path.' returned non-JSON');
        }

        return $json;
    }

    /**
     * GET cgi-bin/user/info — best effort; returns null when unavailable.
     *
     * @return array<string, mixed>|null
     */
    public function getUserInfo(int $companyId, string $openid): ?array
    {
        $openid = trim($openid);
        if ($openid === '') {
            return null;
        }

        try {
            $token = $this->getAccessToken($companyId);
        } catch (\Throwable) {
            return null;
        }

        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)->acceptJson()->get($base.'/cgi-bin/user/info', [
            'access_token' => $token,
            'openid' => $openid,
            'lang' => 'zh_CN',
        ]);

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        $errcode = (int) ($json['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            try {
                $token = $this->getAccessToken($companyId);
            } catch (\Throwable) {
                return null;
            }
            $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)->acceptJson()->get($base.'/cgi-bin/user/info', [
                'access_token' => $token,
                'openid' => $openid,
                'lang' => 'zh_CN',
            ]);
            if (! $response->successful()) {
                return null;
            }
            $json = $response->json();
            if (! is_array($json)) {
                return null;
            }
            $errcode = (int) ($json['errcode'] ?? 0);
        }

        if ($errcode !== 0) {
            return null;
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    private function postCgiBin(int $companyId, string $path, array $body, string $failLabel): array
    {
        $result = $this->postJson($companyId, $path, $body, false);
        $errcode = (int) ($result['errcode'] ?? 0);
        if (in_array($errcode, [40001, 42001], true)) {
            $this->forgetAccessToken($companyId);
            $result = $this->postJson($companyId, $path, $body, true);
            $errcode = (int) ($result['errcode'] ?? 0);
        }

        if ($errcode !== 0) {
            $errmsg = (string) ($result['errmsg'] ?? 'wechat api failed');
            throw ValidationException::withMessages([
                'wechat' => ["{$failLabel}\u{ff1a}{$errmsg} (errcode={$errcode})"],
            ]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function postMultipart(
        int $companyId,
        string $path,
        string $type,
        string $absolutePath,
        string $filename,
        bool $forceRefresh
    ): array {
        if ($forceRefresh) {
            $this->forgetAccessToken($companyId);
        }
        $token = $this->getAccessToken($companyId);
        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = max(30, (int) config('weixin.http_timeout', 10));

        $bytes = file_get_contents($absolutePath);
        if ($bytes === false) {
            throw new RuntimeException('Unable to read media file');
        }

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)
            ->attach('media', $bytes, $filename)
            ->post($base.$path.'?access_token='.urlencode($token).'&type='.urlencode($type));

        if (! $response->successful()) {
            throw new RuntimeException('WeChat '.$path.' HTTP '.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('WeChat '.$path.' returned non-JSON');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function postJson(int $companyId, string $path, array $body, bool $forceRefresh): array
    {
        if ($forceRefresh) {
            $this->forgetAccessToken($companyId);
        }
        $token = $this->getAccessToken($companyId);
        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        // WeChat menu/create rejects JSON with \uxxxx escapes (errcode 40033).
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            throw new RuntimeException('WeChat '.$path.' JSON encode failed');
        }

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)
            ->acceptJson()
            ->withBody($payload, 'application/json; charset=utf-8')
            ->post($base.$path.'?access_token='.urlencode($token));

        if (! $response->successful()) {
            throw new RuntimeException('WeChat '.$path.' HTTP '.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('WeChat '.$path.' returned non-JSON');
        }

        return $json;
    }

    /**
     * @return array{appid: string, appsecret: string}
     *
     * @throws ValidationException
     */
    private function requireCredentials(int $companyId): array
    {
        $credentials = $this->weixinConfig->credentialsForCompany($companyId);
        if ($credentials === null) {
            throw ValidationException::withMessages([
                'company_id' => ["\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $appid = trim((string) ($credentials['appid'] ?? ''));
        $secret = trim((string) ($credentials['appsecret'] ?? ''));
        if ($appid === '' || $secret === '') {
            throw ValidationException::withMessages([
                'appid' => ["\u{8bf7}\u{5148}\u{5728}\u{5fae}\u{4fe1}\u{914d}\u{7f6e}\u{4e2d}\u{586b}\u{5199} APPID / APPSECRET"],
            ]);
        }

        return ['appid' => $appid, 'appsecret' => $secret];
    }

    /**
     * @throws RuntimeException
     * @throws ValidationException
     */
    private function fetchAndCacheToken(string $appid, string $secret, string $cacheKey): string
    {
        $base = rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
        $timeout = (int) config('weixin.http_timeout', 10);

        $response = \App\Support\Jdy2\WeixinHttp::timeout($timeout)->acceptJson()->asJson()->post($base.'/cgi-bin/stable_token', [ // jdy2-wxbind: stable token
            'grant_type' => 'client_credential',
            'appid' => $appid,
            'secret' => $secret,
            'force_refresh' => false,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('WeChat token HTTP '.$response->status());
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('WeChat token returned non-JSON');
        }

        if (! empty($json['errcode'])) {
            $errmsg = (string) ($json['errmsg'] ?? 'token failed');
            throw ValidationException::withMessages([
                'wechat' => ["\u{83b7}\u{53d6} access_token \u{5931}\u{8d25}\u{ff1a}{$errmsg}"],
            ]);
        }

        $token = trim((string) ($json['access_token'] ?? ''));
        if ($token === '') {
            throw new RuntimeException('WeChat token missing access_token');
        }

        $expiresIn = (int) ($json['expires_in'] ?? 7200);
        $ttl = max(60, $expiresIn - (int) config('weixin.access_token_skew_seconds', 200));
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }
}
