<?php

namespace App\Http\Middleware;

use App\Sync\SourceRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 写入口（/api/v1/internal/log/*）的口令与来源。
 *
 * X1（契约 product/23 E4，FD3 遗留「X-Service-Name 可冒充来源」）起分两种口令：
 *  1) 来源专属口令（LOG_SOURCE_TOKENS：口令 sha256 → 来源名）：来源就是绑定的那个名字；
 *     X-Service-Name 可以不带，带了就必须等于绑定名，否则 403 LOG_SOURCE_MISMATCH。
 *  2) 共享口令（LOG_INTERNAL_TOKEN，W1 的老口令）：只在 LOG_SHARED_TOKEN_MODE=compat（默认，过渡期）有效；
 *     X-Service-Name 必填（小写字母数字、. _ -，2–48 位），但**不能**是保留名（gateway、log-*、sync.*）
 *     或任何已有专属口令的来源（403 LOG_SOURCE_RESERVED）——拿共享口令的服务之间仍能互相冒充，
 *     所以各服务应逐个换成专属口令（31-log-service.sh issue-token <来源>），全部换完后设 off。
 * 记录体里自报的 source 一律不认。
 */
class RequireInternalToken
{
    public const SERVICE_RE = '/^[a-z0-9][a-z0-9._-]{1,47}$/';

    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->headers->get('X-Log-Internal-Token', '');
        if ($given === '') {
            return self::fail('LOG_FORBIDDEN', '内部口令不对', 403);
        }
        $claimed = strtolower(trim((string) $request->headers->get('X-Service-Name', '')));

        $bound = self::boundSource($given);
        if ($bound !== null) {
            if ($claimed !== '' && $claimed !== $bound) {
                return self::fail('LOG_SOURCE_MISMATCH', 'X-Service-Name 与口令绑定的来源不一致', 403);
            }
            $request->attributes->set('log_service', $bound);
            $request->attributes->set('log_token_kind', 'source');

            return $next($request);
        }

        $shared = (string) config('logcenter.internal_token');
        if (config('logcenter.shared_token_mode', 'compat') !== 'compat' || $shared === '' || ! hash_equals($shared, $given)) {
            return self::fail('LOG_FORBIDDEN', '内部口令不对', 403);
        }
        if (! preg_match(self::SERVICE_RE, $claimed)) {
            return self::fail('LOG_SERVICE_NAME_REQUIRED', '缺少或不合法的 X-Service-Name', 422);
        }
        if (self::reserved($claimed)) {
            return self::fail('LOG_SOURCE_RESERVED', '这个来源名要用它自己的专属口令', 403);
        }
        self::noteShared($claimed);
        $request->attributes->set('log_service', $claimed);
        $request->attributes->set('log_token_kind', 'shared');

        return $next($request);
    }

    /** 口令 → 绑定的来源（逐个 hash_equals，不按口令做数组下标查找） */
    public static function boundSource(string $token): ?string
    {
        $h = hash('sha256', $token);
        foreach ((array) config('logcenter.source_tokens', []) as $hash => $name) {
            if (is_string($hash) && hash_equals($hash, $h)) {
                return (string) $name;
            }
        }

        return null;
    }

    public static function reserved(string $name): bool
    {
        if (in_array($name, (array) config('logcenter.reserved_sources', []), true)) {
            return true;
        }
        foreach ((array) config('logcenter.reserved_prefixes', []) as $p) {
            if (is_string($p) && $p !== '' && str_starts_with($name, $p)) {
                return true;
            }
        }
        if (in_array($name, array_values((array) config('logcenter.source_tokens', [])), true)) {
            return true;
        }

        return in_array($name, SourceRegistry::sourceNames(), true);
    }

    /** 过渡期留痕：每个来源每小时最多一条 notice，方便看还有谁在用共享口令 */
    private static function noteShared(string $name): void
    {
        try {
            if (Cache::add('lg-shared:'.$name, 1, 3600)) {
                Log::notice('log.shared_token_used', ['service' => $name]);
            }
        } catch (Throwable) {
            // 缓存不可用不影响写入
        }
    }

    private static function fail(string $code, string $message, int $status): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
