<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关 → ops-service 取员工画像（overlay 新增文件，平台后台 Y1；Y1-权限点.md §4.1 第 4 步）。
 *   GET {ATOMIC_OPS_URL}/api/v1/internal/ops/staff/resolve?user_id=&company_id=&role=&name=   头 X-Ops-Gateway-Token
 * 按 user_id 缓存 cache_ttl 秒（缺省 30）：员工 / 角色变更最长 30 秒后在网关生效。问不到（没配置、连不上、非 200）返回 null，
 * 由调用方按模式处理（shadow 放行记日志；on 503）。同一请求内只问一次（请求属性 jdy2_ops_resolved）。
 * 首次来访的平台企业超管由 ops-service 自动登记（role=super_admin 时，F3 种子兜底）。
 */
final class OpsDirectory
{
    public static function configured(): bool
    {
        return (string) config('jdy2_ops.url', '') !== '' && (string) config('jdy2_ops.gateway_token', '') !== '';
    }

    /** @return array<string, mixed>|null */
    public static function resolve(Request $request): ?array
    {
        if ($request->attributes->has('jdy2_ops_resolved')) {
            $v = $request->attributes->get('jdy2_ops_resolved');

            return is_array($v) ? $v : null;
        }
        $v = self::fetch($request);
        $request->attributes->set('jdy2_ops_resolved', $v ?? false);

        return $v;
    }

    public static function forget(int $userId): void
    {
        try {
            Cache::forget('jdy2:ops:staff:'.$userId);
        } catch (Throwable) {
        }
    }

    /** @return array<string, mixed>|null */
    private static function fetch(Request $request): ?array
    {
        $uid = GatewayIdentity::userId($request);
        $cid = GatewayIdentity::companyId($request);
        if ($uid <= 0 || ! self::configured()) {
            return null;
        }
        $key = 'jdy2:ops:staff:'.$uid;
        $ttl = max(0, (int) config('jdy2_ops.cache_ttl', 30));
        if ($ttl > 0) {
            try {
                $hit = Cache::get($key);
                if (is_array($hit)) {
                    return $hit;
                }
            } catch (Throwable) {
            }
        }
        try {
            $resp = Http::withHeaders([
                'Accept' => 'application/json',
                'X-Ops-Gateway-Token' => (string) config('jdy2_ops.gateway_token'),
            ])->timeout((int) config('jdy2_ops.timeout', 3))->connectTimeout(2)->get(rtrim((string) config('jdy2_ops.url'), '/').'/api/v1/internal/ops/staff/resolve', [
                'user_id' => $uid,
                'company_id' => $cid,
                'role' => BillingContext::companyRole($request),
                'name' => self::name($request),
            ]);
            $data = $resp->json('data');
            if (! $resp->successful() || ! is_array($data) || ! array_key_exists('is_staff', $data)) {
                Log::warning('jdy2_ops_perm.resolve_failed', ['status' => $resp->status(), 'user_id' => $uid]);

                return null;
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_ops_perm.resolve_failed', ['error' => class_basename($e), 'user_id' => $uid]);

            return null;
        }
        $data['perms'] = array_values(array_filter((array) ($data['perms'] ?? []), 'is_string'));
        if ($ttl > 0) {
            try {
                Cache::put($key, $data, $ttl);
            } catch (Throwable) {
            }
        }

        return $data;
    }

    private static function name(Request $request): string
    {
        $me = $request->attributes->get('jdy2_me');
        $n = is_array($me) ? (string) ($me['nickname'] ?? $me['name'] ?? $me['username'] ?? '') : '';

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $n)), 0, 64);
    }
}
