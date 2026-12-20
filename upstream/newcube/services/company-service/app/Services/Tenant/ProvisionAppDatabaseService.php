<?php

namespace App\Services\Tenant;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 方案 B1：为单个系统应用在「公司库内」物理建表（应用级隔离）。
 *
 * - 仅在 `tenant.app_db_enabled` 开启时被调用；
 * - 幂等：表已存在则跳过；
 * - 当前阶段（Phase 1）只建栏目表 system_{appId}_columns，
 *   表单/实例等 Mongo 集合与 forms-service 的应用表由各自服务在写入时按需建立；
 * - 必须在租户连接 {@see TenantConnectionManager::MYSQL_CONNECTION} 已配置后调用。
 *
 * 表结构与 database/migrations/tenant_mysql/*_create_system_columns_table.php 保持一致，
 * 仅索引名追加 _{appId} 以避免 SQLite 等「索引名全库唯一」环境下冲突。
 */
class ProvisionAppDatabaseService
{
    public function __construct(
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * 为应用建立其专属业务表（幂等）。
     *
     * @return array<int, string> 实际新建的表名（已存在则不在列表内）
     */
    public function provision(int $appId): array
    {
        if (! $this->appObjectNames->appDbEnabled()) {
            return [];
        }

        return $this->provisionForApp($appId);
    }

    /**
     * 无条件为应用建表（忽略 tenant.app_db_enabled 开关，幂等）。
     *
     * 用于历史数据迁移、复制上架等运维场景：需要在开关开启前先把应用表建好。
     *
     * @return array<int, string> 实际新建的表名（已存在则不在列表内）
     */
    public function provisionForApp(int $appId): array
    {
        if ($appId <= 0) {
            throw new \InvalidArgumentException('system_app_id is required to provision app tables');
        }

        $created = [];
        $schema = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);

        $columnsTable = $this->appObjectNames->perAppColumns($appId);
        if (! $schema->hasTable($columnsTable)) {
            $this->createColumnsTable($columnsTable, $appId);
            $created[] = $columnsTable;
        }

        return $created;
    }

    private function createColumnsTable(string $tableName, int $appId): void
    {
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)
            ->create($tableName, function (Blueprint $table) use ($appId): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('system_app_id')->comment('关联 system_apps.id');
                $table->unsignedBigInteger('parent_id')->nullable()->comment('父节点 ID，根为 NULL');
                $table->string('node_type', 32)->comment('group/form/dashboard/aggregate/flow_form');
                $table->string('name', 100)->comment('节点名称');
                $table->decimal('sort_no', 20, 10)->default(0)->comment('同级排序，中点法');
                $table->string('code', 64)->nullable()->comment('业务编码，服务端生成 col_{id}');
                $table->string('status', 16)->default('draft')->comment('draft/active');
                $table->string('client_node_id', 64)->nullable()->comment('幂等键：前端临时 ID');
                $table->unsignedBigInteger('created_by_user_id')->comment('创建人 users.id');
                $table->unsignedBigInteger('updated_by_user_id')->comment('最近修改人 users.id');
                $table->unsignedInteger('version')->default(1)->comment('行级乐观锁');
                $table->timestamp('deleted_at')->nullable()->comment('软删除');
                $table->timestamps();

                $table->index(['system_app_id', 'parent_id', 'sort_no'], 'idx_app_parent_sort_'.$appId);
                $table->index(['system_app_id', 'node_type'], 'idx_app_type_'.$appId);
                $table->unique('code', 'uniq_code_'.$appId);
                $table->unique(['system_app_id', 'client_node_id'], 'uniq_app_client_node_'.$appId);
                $table->index('deleted_at', 'idx_deleted_at_'.$appId);
            });
    }
}
