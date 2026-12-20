<?php

namespace App\Support;

/**
 * 调平台原子服务（company / forms / workflow / print / datafactory）时带的服务间口令。
 *
 * 这些服务以前「缺头即放行」，只要到得了端口就能冒充任何人（审计 Z-044 / Z-036）。修复后它们会校验
 * X-Internal-Service-Token（与 users / company 共用的 INTERNAL_SERVICE_TOKEN），并要求带齐身份头。
 * 本服务是调用方：所有出站请求统一从这里取口令头，身份头（X-Company-Id / X-User-Id）由各调用点自己带。
 * 没配口令时不带这个头 —— 对端的强制开关没开之前照常工作。
 */
final class ServiceAuth
{
    public const HEADER = 'X-Internal-Service-Token';

    /** @return array<string, string> */
    public static function token(): array
    {
        $token = (string) config('atomic.internal_service_token', '');

        return $token === '' ? [] : [self::HEADER => $token];
    }
}
