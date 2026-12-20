<?php

namespace App\Support;

/**
 * 平台公司识别：由 company-service .env PLATFORM_COMPANY_ID 配置。
 */
final class PlatformCompany
{
    public static function configuredId(): int
    {
        return max(0, (int) config('service.platform_company_id', 0));
    }

    public static function matches(int $companyId): bool
    {
        $platformId = self::configuredId();

        return $platformId > 0 && $companyId === $platformId;
    }
}
