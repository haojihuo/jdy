<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-016，配合网关 A 包）：token 被吊销后通知网关立刻丢掉它的鉴权缓存。
 *
 * 网关把 /auth/me 的结果缓存十几秒（Z-067），所以这边删了 token、冻结了成员之后，旧 token 在网关上还能再用到缓存过期。
 * 网关提供了内部接口 POST /api/v1/internal/jdy2/auth-cache/revoke（体 {"user_id":…} 或 {"company_id":…}），
 * 在吊销 token 的同一处调一下就立即失效。
 * 通知失败只记日志、不影响主流程：最坏情况就是等缓存自己过期。网关地址没配置（GATEWAY_INTERNAL_URL 为空）时不调。
 * 服务间口令由 Jdy2IdentityServiceProvider 在 HTTP 客户端层统一带上。
 */
final class GatewayAuthCache
{
    public static function revokeUser(int $userId): void
    {
        if ($userId > 0) {
            self::post(['user_id' => $userId]);
        }
    }

    public static function revokeCompany(int $companyId): void
    {
        if ($companyId > 0) {
            self::post(['company_id' => $companyId]);
        }
    }

    /**
     * @param  array<string, int>  $body
     */
    private static function post(array $body): void
    {
        $base = rtrim((string) config('jdy2.gateway_url', ''), '/');
        if ($base === '') {
            return;
        }

        try {
            $response = Http::connectTimeout(1)->timeout(2)->acceptJson()
                ->post($base.'/api/v1/internal/jdy2/auth-cache/revoke', $body);
            if (! $response->successful()) {
                Log::warning('jdy2.gateway_auth_cache.revoke_failed', $body + ['status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.gateway_auth_cache.revoke_failed', $body + ['error' => $e->getMessage()]);
        }
    }
}
