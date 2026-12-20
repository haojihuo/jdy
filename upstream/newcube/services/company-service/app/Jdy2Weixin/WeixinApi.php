<?php

namespace App\Jdy2Weixin;

use App\Support\Jdy2\WeixinHttp;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * jdy2 overlay 新增文件（契约 product/31）：向导用到的 4 个微信接口。
 * 和上游 WeixinOfficialAccountClient 共用同一份令牌缓存（TokenStore）；区别是这里拿得到原始错误码，能翻成人话。
 */
final class WeixinApi
{
    /**
     * 用这组 AppID + 密钥向微信要一次令牌 = 验证它们对不对。不看缓存（缓存命中说明不了密钥现在还有效）。
     * 用 stable_token 的非强制刷新：老接口 /cgi-bin/token 每取一次就让上一个作废，会把企业别的系统顶掉。
     */
    public function verify(string $appid, string $secret, string $during = WeixinErrors::CREDENTIALS): string
    {
        $json = $this->json(WeixinHttp::timeout($this->timeout())->acceptJson()->asJson()->post($this->base().'/cgi-bin/stable_token', [
            'grant_type' => 'client_credential',
            'appid' => $appid,
            'secret' => $secret,
            'force_refresh' => false,
        ]), $during);
        $token = trim((string) ($json['access_token'] ?? ''));
        if ((int) ($json['errcode'] ?? 0) !== 0 || $token === '') {
            throw WeixinErrors::make((int) ($json['errcode'] ?? -1), (string) ($json['errmsg'] ?? ''), $during);
        }
        $ttl = max(60, (int) ($json['expires_in'] ?? 7200) - (int) config('weixin.access_token_skew_seconds', 200));
        Cache::put(TokenStore::key($appid, $secret), $token, $ttl);

        return $token;
    }

    /**
     * 读公众号现在的菜单（微信后台手工配的和接口建的都读得到）。
     *
     * @param  array{appid: string, secret: string}  $cred
     * @return array<string, mixed>|null null = 现在没有菜单
     */
    public function currentMenu(array $cred, string $during = WeixinErrors::MENU): ?array
    {
        $json = $this->call($cred, '/cgi-bin/get_current_selfmenu_info', null, $during, [46003]);
        if ((int) ($json['errcode'] ?? 0) === 46003 || (int) ($json['is_menu_open'] ?? 0) !== 1) {
            return null;
        }
        $info = $json['selfmenu_info'] ?? null;

        return is_array($info) && is_array($info['button'] ?? null) && $info['button'] !== [] ? $info : null;
    }

    /**
     * @param  array{appid: string, secret: string}  $cred
     * @param  list<array<string, mixed>>  $buttons
     */
    public function createMenu(array $cred, array $buttons, string $during = WeixinErrors::MENU): void
    {
        $this->call($cred, '/cgi-bin/menu/create', ['button' => $buttons], $during);
    }

    /**
     * 网页授权的 code 换 openid。换得到就说明 AppID、密钥、授权域名、权限四样都对。只返回换没换到，openid 不往外带。
     *
     * @param  array{appid: string, secret: string}  $cred
     */
    public function proveOAuth(array $cred, string $code): void
    {
        $json = $this->json(WeixinHttp::timeout($this->timeout())->acceptJson()->get($this->base().'/sns/oauth2/access_token', [
            'appid' => $cred['appid'],
            'secret' => $cred['secret'],
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]), WeixinErrors::TEST);
        if ((int) ($json['errcode'] ?? 0) !== 0 || trim((string) ($json['openid'] ?? '')) === '') {
            throw WeixinErrors::make((int) ($json['errcode'] ?? -1), (string) ($json['errmsg'] ?? ''), WeixinErrors::TEST);
        }
    }

    /**
     * 带令牌调用；令牌失效（别的系统刷新过）就丢掉缓存重取一次。
     *
     * @param  array{appid: string, secret: string}  $cred
     * @param  array<string, mixed>|null  $body  null = GET
     * @param  list<int>  $allow  这些错误码当正常返回
     * @return array<string, mixed>
     */
    private function call(array $cred, string $path, ?array $body, string $during, array $allow = []): array
    {
        $key = TokenStore::key($cred['appid'], $cred['secret']);
        for ($try = 0; ; $try++) {
            $token = TokenStore::once($key, fn (): string => $this->verify($cred['appid'], $cred['secret'], $during));
            $url = $this->base().$path.'?access_token='.urlencode($token);
            $http = WeixinHttp::timeout($this->timeout())->acceptJson();
            $json = $this->json($body === null ? $http->get($url)
                // 微信的菜单接口不认 \uXXXX 写法的中文
                : $http->withBody((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=utf-8')->post($url), $during);
            $code = (int) ($json['errcode'] ?? 0);
            if ($code === 0 || in_array($code, $allow, true)) {
                return $json;
            }
            if ($try === 0 && in_array($code, [40001, 40014, 42001], true)) {
                Cache::forget($key);

                continue;
            }
            throw WeixinErrors::make($code, (string) ($json['errmsg'] ?? ''), $during);
        }
    }

    /** @return array<string, mixed> */
    private function json(Response $response, string $during): array
    {
        $json = $response->successful() ? $response->json() : null;

        return is_array($json) ? $json : throw WeixinErrors::unreachable($during);
    }

    private function base(): string
    {
        return rtrim((string) config('weixin.api_base_url', 'https://api.weixin.qq.com'), '/');
    }

    private function timeout(): int
    {
        return (int) config('jdy2_weixin.http_timeout', 5);
    }
}
