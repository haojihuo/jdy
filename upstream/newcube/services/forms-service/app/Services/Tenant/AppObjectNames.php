<?php

namespace App\Services\Tenant;

/**
 * 方案 B1：应用级物理隔离的「表名 / Mongo 集合名」解析器。
 *
 * - 开关 `tenant.app_db_enabled` 关闭时：返回旧的单表多应用名称（与现网一致），保证零行为变化。
 * - 开关开启时：在公司库内按应用 system_id 拆分，返回 `system_{appId}_xxx`。
 *
 * 该类只做命名拼接，不持有连接；连接仍由 {@see TenantConnectionManager} 在公司库级别解析。
 */
class AppObjectNames
{
    /** 旧（单表多应用）MySQL 表名。 */
    public const LEGACY_FORM_DEFINITIONS = 'form_designer_definitions';

    public const LEGACY_FORM_INSTANCES_INDEX = 'form_instances_index';

    public const LEGACY_FORM_SERIAL_SEQUENCES = 'form_serial_sequences';

    public const LEGACY_COLUMNS = 'system_columns';

    /** 旧（单库多应用）Mongo 集合名。 */
    public const LEGACY_MONGO_FORM_SCHEMAS = 'form_designer_schemas';

    public const LEGACY_MONGO_FORM_INSTANCES = 'form_instances';

    public const LEGACY_MONGO_FORM_INSTANCE_LINES = 'form_instance_lines';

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

    // ---------------- MySQL 表名 ----------------

    public function formDefinitions(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_FORM_DEFINITIONS;
        }

        return $this->perAppFormDefinitions($appId);
    }

    public function formInstancesIndex(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_FORM_INSTANCES_INDEX;
        }

        return $this->perAppFormInstancesIndex($appId);
    }

    public function formSerialSequences(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_FORM_SERIAL_SEQUENCES;
        }

        return $this->perAppFormSerialSequences($appId);
    }

    public function columns(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_COLUMNS;
        }

        return $this->perAppColumns($appId);
    }

    // ---------------- Mongo 集合名 ----------------

    public function mongoFormSchemas(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_MONGO_FORM_SCHEMAS;
        }

        return $this->perAppMongoFormSchemas($appId);
    }

    public function mongoFormInstances(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_MONGO_FORM_INSTANCES;
        }

        return $this->perAppMongoFormInstances($appId);
    }

    public function mongoFormInstanceLines(int $appId): string
    {
        if (! $this->appDbEnabled()) {
            return self::LEGACY_MONGO_FORM_INSTANCE_LINES;
        }

        return $this->perAppMongoFormInstanceLines($appId);
    }

    // ---------------- 无条件按应用命名（迁移/复制用，忽略开关） ----------------
    // 历史数据迁移、复制上架等运维场景需要在开关开启前就拼出应用表/集合名，
    // 这些方法始终返回 system_{appId}_xxx，不受 tenant.app_db_enabled 影响。

    public function perAppFormDefinitions(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_definitions';
    }

    public function perAppFormInstancesIndex(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_instances_index';
    }

    public function perAppFormSerialSequences(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_serial_sequences';
    }

    public function perAppColumns(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_columns';
    }

    public function perAppMongoFormSchemas(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_schemas';
    }

    public function perAppMongoFormInstances(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_instances';
    }

    public function perAppMongoFormInstanceLines(int $appId): string
    {
        $this->assertAppId($appId);

        return $this->prefix().$appId.'_form_instance_lines';
    }
}
