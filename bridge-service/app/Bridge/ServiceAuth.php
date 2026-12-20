<?php

namespace App\Bridge;

/**
 * 发往平台上游服务（users-service / company-service）的每个请求都要带的公共内部口令头（修复计划 2.1，与 docgen-service 的 ServiceAuth 同一口径）。
 *
 * users / company 以后会拒绝不带 X-Internal-Service-Token 的直连请求（强制开关 INTERNAL_TOKEN_ENFORCE），所以本服务的出站请求先统一带上。
 * 没配（INTERNAL_SERVICE_TOKEN 为空）就不带：对方的强制开关没开之前不受影响。
 * 口令走 config() 读，不直接 env()，config:cache 之后仍然有效。
 * 它和 X-Internal-Token（BRIDGE_INTERNAL_TOKEN，issue-token / provision-enterprise 专用）是两把不同的口令，互不替代。
 */
final class ServiceAuth
{
    /** @return array<string, string> */
    public static function token(): array
    {
        $token = (string) config('bridge.internal_service_token', '');

        return $token === '' ? [] : ['X-Internal-Service-Token' => $token];
    }
}
