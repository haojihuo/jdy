<?php

namespace App\Modules\Flow\Support;

use Illuminate\Http\Request;

/**
 * 当前请求的身份上下文。头由网关写（契约 §2，浏览器同名头会被网关覆盖）；
 * A 的 partner.context 中间件若已解析，优先读 request attributes 里的值。
 */
final class Ctx
{
    public static function companyId(Request $r): int
    {
        $v = $r->attributes->get('company_id') ?? $r->header('X-Company-Id');

        return max(0, (int) $v);
    }

    public static function userId(Request $r): int
    {
        $v = $r->attributes->get('user_id') ?? $r->header('X-User-Id');

        return max(0, (int) $v);
    }

    public static function companyRole(Request $r): string
    {
        return strtolower((string) ($r->attributes->get('role') ?? $r->attributes->get('company_role') ?? $r->header('X-Company-Role', 'member')));
    }

    public static function isPlatformAdmin(Request $r): bool
    {
        return (string) $r->header('X-Platform-Admin', '0') === '1';
    }

    public static function ip(Request $r): ?string
    {
        $xff = (string) $r->header('X-Forwarded-For', '');
        if ($xff !== '') {
            return substr(trim(explode(',', $xff)[0]), 0, 64);
        }

        return $r->ip();
    }

    public static function idemKey(Request $r): ?string
    {
        $k = trim((string) $r->header('Idempotency-Key', ''));

        return $k === '' ? null : substr($k, 0, 100);
    }
}
