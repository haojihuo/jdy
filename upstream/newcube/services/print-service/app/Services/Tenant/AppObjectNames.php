<?php

namespace App\Services\Tenant;

/**
 * 方案 B1：应用级物理隔离的「打印模板表名 / Mongo 集合名」解析器。
 *
 * - 开关 `tenant.app_db_enabled` 关闭时：返回旧的单表多应用名称（与现网一致）。
 * - 开关开启时：在公司库内按应用 system_id 拆分，返回 `system_{appId}_print_templates`。
 *
 * 本服务只保留 print 相关命名；表单/栏目命名归 forms-service。
 * 该类只做命名拼接，不持有连接；连接仍由 {@see TenantConnectionManager} 在公司库级别解析。
 */
class AppObjectNames
{
    /** 旧（单表多应用）MySQL 表名。 */
    public const LEGACY_PRINT_TEMPLATES = 'print_templates';

    /** 旧（单库多应用）Mongo 集合名。 */
    public const LEGACY_MONGO_PRINT_TEMPLATES = 'print_templates';

    public function appDbEnabled(): bool
    {
        return (bool) config('tenant.app_db_enabled', false);
    }

    /**
     * 表/集合名前缀（默认 system_），最终形如 system_{appId}_xxx。
     */
    private function prefix(): string
    {
        return (string) config('tenant.app_table_prefix', 'system_');
    }

    private function assertAppId(int $appId): void
    {
        if ($appId <= 0) {
            throw new \InvalidArgumentException('system_id (app id) is required to resolve per-app object name');
        }
    }

    public function printTemplates(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_PRINT_TEMPLATES;
        }

        return $this->perAppPrintTemplates($appId);
    }

    public function mongoPrintTemplates(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_MONGO_PRINT_TEMPLATES;
        }

        return $this->perAppMongoPrintTemplates($appId);
    }

    /**
     * 无条件按应用命名（迁移/复制用，忽略开关）。
     */
    public function perAppPrintTemplates(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_print_templates';
    }

    public function perAppMongoPrintTemplates(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_print_templates';
    }
}
