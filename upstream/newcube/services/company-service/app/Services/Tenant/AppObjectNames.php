<?php

namespace App\Services\Tenant;

/**
 * 方案 B1：应用级物理隔离的「表名」解析器（company-service 侧，主要用于栏目表）。
 *
 * - 开关 `tenant.app_db_enabled` 关闭时：返回旧的单表多应用名称（与现网一致），保证零行为变化。
 * - 开关开启时：在公司库内按应用 system_id 拆分，返回 `system_{appId}_columns`。
 *
 * 该类只做命名拼接，不持有连接；连接仍由 {@see TenantConnectionManager} 在公司库级别解析。
 */
class AppObjectNames
{
    /** 旧（单表多应用）栏目表名。 */
    public const LEGACY_COLUMNS = 'system_columns';

    /** 旧（单表多应用）表单实例索引表名（与 forms-service 一致）。 */
    public const LEGACY_FORM_INSTANCES_INDEX = 'form_instances_index';

    /** 关闭应用隔离时的表单定义表，与 forms-service 同名。 */
    public const LEGACY_FORM_DEFINITIONS = 'form_designer_definitions';

    public function appDbEnabled(): bool
    {
        return (bool) config('tenant.app_db_enabled', false);
    }

    private function prefix(): string
    {
        return (string) config('tenant.app_table_prefix', 'system_');
    }

    private function assertAppId(int $appId): void
    {
        if ($appId <= 0) {
            throw new \InvalidArgumentException('system_app_id is required to resolve per-app table name');
        }
    }

    public function columns(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_COLUMNS;
        }

        return $this->perAppColumns($appId);
    }

    /**
     * 表单实例索引表（判断栏目下是否有业务数据记录）。
     */
    public function formInstancesIndex(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_FORM_INSTANCES_INDEX;
        }

        return $this->perAppFormInstancesIndex($appId);
    }

    /**
     * 无条件返回应用栏目表名 system_{appId}_columns（忽略开关）。
     * 历史数据迁移、复制上架等运维场景需要在开关开启前就拼出应用表名。
     */
    public function perAppColumns(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_columns';
    }

    public function perAppFormInstancesIndex(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_instances_index';
    }

    /**
     * 表单定义表。关闭应用隔离时为 form_designer_definitions；开启时为 system_{appId}_form_definitions。
     * 规则与 forms-service AppObjectNames::formDefinitions 一致。
     */
    public function formDefinitions(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_FORM_DEFINITIONS;
        }

        return $this->perAppFormDefinitions($appId);
    }

    public function perAppFormDefinitions(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_definitions';
    }
}
