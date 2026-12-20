<?php

namespace App\Support\Jdy2;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * jdy2 overlay 新增文件（契约 product/31）：公众号首次进入时「输手机号 + 密码」那一步的票据。
 *
 * 上游先把票据取走再验密码：输错一次，票据就没了，接着输对也只会报「凭证失效」，看起来像密码一直不对。
 * 这里让输错的人能接着试：票据放回去，最多试 5 次，总有效期不延长。
 * 猜密码的次数由按手机号、按 IP 的失败锁管（Jdy2IdentityGuard、网关 Jdy2PublicAuthFlowGuard），换票据绕不过。
 */
final class OaBindTicket
{
    private const MAX_TRIES = 5;

    /**
     * @template T
     *
     * @param  array<string, mixed>  $ticket  刚取走的内容；expires_at 由 99r 补丁在签发时写入
     * @param  Closure(): T  $checkPassword
     * @return T
     */
    public static function keepOnWrongPassword(string $cacheKey, array $ticket, Closure $checkPassword): mixed
    {
        try {
            return $checkPassword();
        } catch (ValidationException $e) {
            $tries = (int) ($ticket['tries'] ?? 0) + 1;
            $left = (int) ($ticket['expires_at'] ?? 0) - time();
            if ($tries < self::MAX_TRIES && $left > 0) {
                Cache::put($cacheKey, ['tries' => $tries] + $ticket, $left);
            }
            throw $e;
        }
    }
}
