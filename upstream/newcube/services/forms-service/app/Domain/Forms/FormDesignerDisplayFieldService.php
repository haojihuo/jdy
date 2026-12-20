<?php

namespace App\Domain\Forms;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 「选择数据」组件：数据源表单的可选显示字段（含子表字段缩进层级）。
 *
 * 方案 B1：定义表名按 system_id 解析（开关关闭回退旧单表）。
 */
class FormDesignerDisplayFieldService
{
    /** 仅布局/容器，不作为数据列勾选 */
    private const NON_SELECTABLE_TYPES = ['divider', 'tabs', 'subform'];

    /** 不出现在候选列表 */
    private const HIDDEN_TYPES = ['divider'];

    /** 数据源栏目已删除（软删）或不存在；控制器据此返回 404 + SOURCE_FORM_DELETED */
    public const ERR_SOURCE_COLUMN_DELETED = 'source column deleted';

    public function __construct(
        private readonly FormDesignerDefinitionService $definitions,
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * @return array{
     *   definition_id: int|null,
     *   column_id: int|null,
     *   system_id: int|null,
     *   form_title: string|null,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public function listDisplayFields(
        int $companyId,
        ?int $definitionId,
        ?int $systemId,
        ?int $columnId,
        bool $requireActiveColumn = false
    ): array {
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }

        // 栏目删除是软删，定义仍在；选择数据要求源栏目有效，否则已删表单仍可被引用
        if ($requireActiveColumn && $systemId > 0 && $columnId > 0
            && ! $this->isActiveColumn($companyId, $systemId, $columnId)) {
            throw new \RuntimeException(self::ERR_SOURCE_COLUMN_DELETED);
        }

        $resolvedDefId = $definitionId;
        if (($resolvedDefId === null || $resolvedDefId <= 0) && $systemId > 0 && $columnId > 0) {
            $resolvedDefId = $this->resolveDefinitionIdByColumn($companyId, $systemId, $columnId);
        }

        if ($resolvedDefId === null || $resolvedDefId <= 0) {
            throw new \InvalidArgumentException('definition_id or (system_id + column_id) is required');
        }

        $raw = $this->definitions->getRawSchema($companyId, $resolvedDefId, null, $systemId !== null && $systemId > 0 ? $systemId : 0);
        $definition = (array) ($raw['definition'] ?? []);
        $schema = (array) ($raw['schema'] ?? []);
        $fieldSchema = isset($schema['fieldSchema']) && is_array($schema['fieldSchema'])
            ? $schema['fieldSchema']
            : [];

        $formTitle = null;
        if (isset($schema['formSchema']) && is_array($schema['formSchema'])) {
            $formTitle = isset($schema['formSchema']['title'])
                ? (string) $schema['formSchema']['title']
                : null;
        }
        if ($formTitle === null || $formTitle === '') {
            $formTitle = isset($definition['title']) ? (string) $definition['title'] : null;
        }

        return [
            'definition_id' => (int) ($definition['id'] ?? $resolvedDefId),
            'column_id' => isset($definition['column_id']) ? (int) $definition['column_id'] : ($columnId > 0 ? $columnId : null),
            'system_id' => isset($definition['system_id']) ? (int) $definition['system_id'] : ($systemId > 0 ? $systemId : null),
            'form_title' => $formTitle,
            'items' => $this->buildItemsFromFieldSchema($fieldSchema),
        ];
    }

    private function isActiveColumn(int $companyId, int $systemId, int $columnId): bool
    {
        $connections = app(TenantConnectionManager::class);
        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $columnsTable = $this->appObjectNames->columns($systemId);

        try {
            if (! Schema::connection($conn)->hasTable($columnsTable)) {
                return false;
            }

            return DB::connection($conn)->table($columnsTable)
                ->where('id', $columnId)
                ->where('system_app_id', $systemId)
                ->whereNull('deleted_at')
                ->exists();
        } finally {
            DB::purge($conn);
        }
    }

    private function resolveDefinitionIdByColumn(int $companyId, int $systemId, int $columnId): ?int
    {
        $connections = app(TenantConnectionManager::class);
        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $defTable = $this->appObjectNames->formDefinitions($systemId);

        try {
            if (! Schema::connection($conn)->hasTable($defTable)) {
                return null;
            }

            $row = DB::connection($conn)->table($defTable)
                ->where('system_id', $systemId)
                ->where('column_id', $columnId)
                ->orderByDesc('id')
                ->first();

            return $row !== null ? (int) ($row->id ?? 0) : null;
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<int, array<string, mixed>>
     */
    private function buildItemsFromFieldSchema(array $fieldSchema): array
    {
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $id = isset($field['id']) ? (string) $field['id'] : '';
            if ($id === '') {
                continue;
            }
            $byId[$id] = $field;
        }

        $sorted = array_values(array_filter($fieldSchema, 'is_array'));
        usort($sorted, static function (array $a, array $b): int {
            return ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0));
        });

        $items = [];
        foreach ($sorted as $field) {
            $type = (string) ($field['type'] ?? '');
            if (in_array($type, self::HIDDEN_TYPES, true)) {
                continue;
            }

            $fieldId = (string) ($field['id'] ?? '');
            $parentId = isset($field['parentId']) && $field['parentId'] !== null && $field['parentId'] !== ''
                ? (string) $field['parentId']
                : null;

            $depth = $this->computeDepth($parentId, $byId);
            $displayPath = $this->buildDisplayPath($fieldId, $byId);
            $isSubformContainer = $type === 'subform';
            $subformFieldId = $this->findSubformAncestorId($parentId, $byId);

            $items[] = [
                'field_id' => $fieldId,
                'code' => $this->resolveFieldStorageCode($field),
                'label' => (string) ($field['label'] ?? ''),
                'type' => $type,
                'parent_field_id' => $parentId,
                'subform_field_id' => $subformFieldId,
                'depth' => $depth,
                'display_path' => $displayPath,
                'selectable' => ! in_array($type, self::NON_SELECTABLE_TYPES, true),
                'is_subform_container' => $isSubformContainer,
                'order' => (int) ($field['order'] ?? 0),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function resolveFieldStorageCode(array $field): string
    {
        $code = trim((string) ($field['code'] ?? ''));
        if ($code !== '') {
            return $code;
        }

        $name = trim((string) ($field['name'] ?? ''));

        return $name;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function computeDepth(?string $parentId, array $byId): int
    {
        $depth = 0;
        $pid = $parentId;
        while ($pid !== null && isset($byId[$pid])) {
            $depth++;
            $next = $byId[$pid]['parentId'] ?? null;
            $pid = $next !== null && $next !== '' ? (string) $next : null;
        }

        return $depth;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function buildDisplayPath(string $fieldId, array $byId): string
    {
        $parts = [];
        $currentId = $fieldId;
        $guard = 0;
        while ($currentId !== '' && isset($byId[$currentId]) && $guard < 32) {
            $guard++;
            $current = $byId[$currentId];
            $label = trim((string) ($current['label'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($current['code'] ?? ''));
            }
            if ($label !== '') {
                array_unshift($parts, $label);
            }
            $parent = $current['parentId'] ?? null;
            $currentId = $parent !== null && $parent !== '' ? (string) $parent : '';
        }

        return implode('.', $parts);
    }

    /**
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function findSubformAncestorId(?string $parentId, array $byId): ?string
    {
        $pid = $parentId;
        $guard = 0;
        while ($pid !== null && isset($byId[$pid]) && $guard < 32) {
            $guard++;
            if (($byId[$pid]['type'] ?? '') === 'subform') {
                return $pid;
            }
            $next = $byId[$pid]['parentId'] ?? null;
            $pid = $next !== null && $next !== '' ? (string) $next : null;
        }

        return null;
    }
}
