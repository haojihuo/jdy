<?php

namespace App\Domain\Forms;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 表单设计器「选择数据」组件：列举当前系统下可作为数据源的表单栏目。
 *
 * 方案 B1：栏目表/定义表名按 system_id 解析（开关关闭回退旧单表）。
 */
class FormDesignerDataSourceService
{
    private const NODE_TYPE_FORM = 'form';

    private const NODE_TYPE_FLOW_FORM = 'flow_form';

    /** 普通表单与流程表单都是表单栏目，只在是否走审批上不同，取数据源时一视同仁 */
    private const FORM_NODE_TYPES = [self::NODE_TYPE_FORM, self::NODE_TYPE_FLOW_FORM];

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * 列举指定系统应用下的表单栏目（普通表单 + 流程表单），并附带最新表单定义摘要（若有）。
     *
     * @return array{system_id: int, category: string, items: array<int, array<string, mixed>>}
     */
    public function listFormSources(
        int $companyId,
        int $systemId,
        ?string $keyword = null,
        ?int $excludeColumnId = null
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0 || $systemId <= 0) {
            throw new \InvalidArgumentException('company_id and system_id are required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $columnsTable = $this->appObjectNames->columns($systemId);

        try {
            if (! Schema::connection($conn)->hasTable($columnsTable)) {
                return [
                    'system_id' => $systemId,
                    'category' => self::NODE_TYPE_FORM,
                    'items' => [],
                ];
            }

            $query = DB::connection($conn)->table($columnsTable)
                ->where('system_app_id', $systemId)
                ->whereIn('node_type', self::FORM_NODE_TYPES)
                ->whereNull('deleted_at')
                ->orderBy('parent_id')
                ->orderBy('sort_no')
                ->orderBy('id');

            if ($excludeColumnId !== null && $excludeColumnId > 0) {
                $query->where('id', '!=', $excludeColumnId);
            }

            $keyword = $keyword !== null ? trim($keyword) : '';
            if ($keyword !== '') {
                $query->where('name', 'like', '%'.$keyword.'%');
            }

            $columns = $query->get();
            if ($columns->isEmpty()) {
                return [
                    'system_id' => $systemId,
                    'category' => self::NODE_TYPE_FORM,
                    'items' => [],
                ];
            }

            $columnIds = $columns->pluck('id')->map(fn ($id) => (int) $id)->all();
            $definitionMap = $this->latestDefinitionsByColumn($conn, $systemId, $columnIds);

            $items = [];
            foreach ($columns as $col) {
                $columnId = (int) $col->id;
                $def = $definitionMap[$columnId] ?? null;

                $items[] = [
                    'column_id' => $columnId,
                    'system_id' => $systemId,
                    'parent_id' => $col->parent_id !== null ? (int) $col->parent_id : null,
                    'name' => (string) ($col->name ?? ''),
                    'code' => $col->code ?? null,
                    'node_type' => (string) ($col->node_type ?? self::NODE_TYPE_FORM),
                    'status' => (string) ($col->status ?? ''),
                    'definition_id' => $def !== null ? (int) ($def->id ?? 0) : null,
                    'definition_title' => $def !== null ? ($def->title ?? null) : null,
                    'form_key' => $def !== null ? ($def->form_key ?? null) : null,
                    'mongo_object_id' => $def !== null ? (string) ($def->mongo_object_id ?? '') : null,
                    'has_definition' => $def !== null,
                ];
            }

            return [
                'system_id' => $systemId,
                'category' => self::NODE_TYPE_FORM,
                'items' => $items,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  array<int, int>  $columnIds
     * @return array<int, object> key = column_id
     */
    private function latestDefinitionsByColumn(string $conn, int $systemId, array $columnIds): array
    {
        $defTable = $this->appObjectNames->formDefinitions($systemId);
        if ($columnIds === [] || ! Schema::connection($conn)->hasTable($defTable)) {
            return [];
        }

        $rows = DB::connection($conn)->table($defTable)
            ->where('system_id', $systemId)
            ->whereIn('column_id', $columnIds)
            ->orderByDesc('id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $cid = (int) ($row->column_id ?? 0);
            if ($cid > 0 && ! isset($map[$cid])) {
                $map[$cid] = $row;
            }
        }

        return $map;
    }
}
