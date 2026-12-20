<?php

namespace App\Jdy2Weixin;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 7 节必修漏洞 1）：微信 access_token 的缓存键和防击穿。
 *
 * 上游的缓存键只有 AppID：甲企业取过令牌后，乙企业填上同一个 AppID、随便写个密钥，就能用缓存里甲的令牌发菜单、群发消息。
 * 键里加上密钥的指纹之后，密钥不对就命不中缓存，只能自己去微信换 —— 换不到。
 */
final class TokenStore
{
    /** AppID + 密钥的单向指纹。公众号密钥是 32 位随机串，反推不出来。 */
    public static function fingerprint(string $appid, string $secret): string
    {
        return hash('sha256', "jdy2-weixin\0".trim($appid)."\0".trim($secret));
    }

    public static function key(string $appid, string $secret): string
    {
        return 'weixin:access_token:'.self::fingerprint($appid, $secret);
    }

    /**
     * 缓存没有时只放一个请求去微信取，其余的等它取完直接用。等不到（取的那个卡住了）就自己取，不让业务停下来。
     *
     * @param  Closure(): string  $fetch  取到后自己写缓存
     */
    public static function once(string $key, Closure $fetch): string
    {
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $lock = Cache::lock($key.':lock', 20);
        try {
            $lock->block(6);
        } catch (LockTimeoutException) {
            return self::hit($key) ?? $fetch();
        }
        try {
            return self::hit($key) ?? $fetch();
        } finally {
            $lock->release();
        }
    }

    private static function hit(string $key): ?string
    {
        $v = Cache::get($key);

        return is_string($v) && $v !== '' ? $v : null;
    }
}
