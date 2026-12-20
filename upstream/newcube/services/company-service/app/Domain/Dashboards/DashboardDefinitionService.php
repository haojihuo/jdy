<?php

namespace App\Domain\Dashboards;

use App\Domain\SystemApps\SystemAppService;
use App\Domain\SystemColumns\SystemColumnService;
use App\Models\Tenant\DashboardDefinition;
use App\Models\Tenant\FormPublish;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * 仪表盘定义：租户库每次保存 insert 一版；编辑器读最新；运行态按 form_publish.definition_id 读已发布版。
 */
class DashboardDefinitionService
{
    public function __construct(
        private readonly SystemAppService $systemApps,
        private readonly SystemColumnService $systemColumns
    ) {}

    /**
     * 该栏目最新一版 definition。从未保存返回 null。
     */
    public function getLatest(int $systemAppId, int $columnId): ?DashboardDefinition
    {
        $this->assertDashboardColumn($systemAppId, $columnId);

        return $this->latestQuery($systemAppId, $columnId)->first();
    }

    /**
     * 按主键读取属于该栏目的 definition；不存在或不属于该栏目返回 null。
     */
    public function getById(int $systemAppId, int $columnId, int $definitionId): ?DashboardDefinition
    {
        $this->assertDashboardColumn($systemAppId, $columnId);
        if ($definitionId <= 0) {
            return null;
        }

        /** @var DashboardDefinition|null $row */
        $row = DashboardDefinition::query()
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->whereKey($definitionId)
            ->first();

        return $row;
    }

    /**
     * 已发布版：读取 form_publish 钉住的 definition_id。未发布或指针无效返回 null。
     */
    public function getPublished(int $companyId, int $systemAppId, int $columnId): ?DashboardDefinition
    {
        $this->assertDashboardColumn($systemAppId, $columnId);

        /** @var FormPublish|null $publish */
        $publish = FormPublish::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->where('status', FormPublish::STATUS_PUBLISHED)
            ->first();

        if ($publish === null || $publish->definition_id === null) {
            return null;
        }

        return $this->getById($systemAppId, $columnId, (int) $publish->definition_id);
    }

    /**
     * 插入新版本。version 按栏目内已有最大值 +1，从 1 起。
     * 事务内先锁 system_columns 行，避免首次保存并发都算出 version=1 撞唯一键。
     *
     * @param  array<string, mixed>  $schema
     */
    public function save(int $systemAppId, int $columnId, array $schema, int $createdBy): DashboardDefinition
    {
        $this->assertDashboardColumn($systemAppId, $columnId);
        $this->assertSchemaObject($schema);

        if ($createdBy <= 0) {
            throw new InvalidArgumentException('created_by is required');
        }

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($systemAppId, $columnId, $schema, $createdBy): DashboardDefinition {
            $column = $this->systemColumns->lock($columnId, $systemAppId);
            if ((int) $column->system_app_id !== $systemAppId) {
                throw new RuntimeException('column not found');
            }
            if ((string) $column->node_type !== SystemColumn::TYPE_DASHBOARD) {
                throw new InvalidArgumentException('column is not a dashboard');
            }

            $latest = $this->latestQuery($systemAppId, $columnId)->first();
            $version = $latest !== null ? ((int) $latest->version) + 1 : 1;
            $schema = DashboardDataScope::onSave($schema, $latest?->schema_json); // jdy2-xj: data scope

            $row = new DashboardDefinition;
            $row->system_app_id = $systemAppId;
            $row->column_id = $columnId;
            $row->version = $version;
            $row->schema_json = $schema;
            $row->created_by = $createdBy;
            $row->save();

            return $row->fresh() ?? $row;
        });
    }

    /**
     * @return array{
     *     id: int|null,
     *     system_app_id: int,
     *     column_id: int,
     *     version: int,
     *     schema: array<string, mixed>|null,
     *     created_by: int|null,
     *     created_at: string|null,
     *     updated_at: string|null
     * }
     */
    public function toPayload(?DashboardDefinition $row, int $systemAppId, int $columnId): array
    {
        if ($row === null) {
            return [
                'id' => null,
                'system_app_id' => $systemAppId,
                'column_id' => $columnId,
                'version' => 0,
                'schema' => null,
                'created_by' => null,
                'created_at' => null,
                'updated_at' => null,
            ];
        }

        $schema = $row->schema_json;
        if (! is_array($schema)) {
            $schema = [];
        }

        return [
            'id' => (int) $row->id,
            'system_app_id' => (int) $row->system_app_id,
            'column_id' => (int) $row->column_id,
            'version' => (int) $row->version,
            'schema' => $schema,
            'created_by' => (int) $row->created_by,
            'created_at' => $row->created_at?->toJSON(),
            'updated_at' => $row->updated_at?->toJSON(),
        ];
    }

    /**
     * @return Builder<DashboardDefinition>
     */
    private function latestQuery(int $systemAppId, int $columnId): Builder
    {
        return DashboardDefinition::query()
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->orderByDesc('version')
            ->orderByDesc('id');
    }

    private function assertDashboardColumn(int $systemAppId, int $columnId): void
    {
        if ($systemAppId <= 0 || $columnId <= 0) {
            throw new InvalidArgumentException('system_app_id and column_id are required');
        }

        if ($this->systemApps->find($systemAppId) === null) {
            throw new RuntimeException('system app not found');
        }

        $column = $this->systemColumns->find($columnId, $systemAppId);
        if ($column === null || (int) $column->system_app_id !== $systemAppId) {
            throw new RuntimeException('column not found');
        }

        if ((string) $column->node_type !== SystemColumn::TYPE_DASHBOARD) {
            throw new InvalidArgumentException('column is not a dashboard');
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertSchemaObject(array $schema): void
    {
        if ($schema === [] || array_is_list($schema)) {
            throw new InvalidArgumentException('schema must be a JSON object');
        }

        $pageType = $schema['pageType'] ?? null;
        if ($pageType !== null && $pageType !== 'dashboard') {
            throw new InvalidArgumentException('schema.pageType must be dashboard');
        }

        if (array_key_exists('widgets', $schema) && ! is_array($schema['widgets'])) {
            throw new InvalidArgumentException('schema.widgets must be an array');
        }
    }
}
