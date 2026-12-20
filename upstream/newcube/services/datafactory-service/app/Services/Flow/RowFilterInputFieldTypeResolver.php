<?php

namespace App\Services\Flow;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeInputConfig;
use App\Services\DataFactory\Executors\FilterNodeExecutor;
use App\Support\CompanyScope;

/**
 * Resolve a row_filter field type from the direct upstream input's data-source catalog.
 * Publish and materialize both call {@see self::violationForNode()} so they cannot drift.
 */
final class RowFilterInputFieldTypeResolver
{
    /**
     * @param  array<string, mixed>  $nodeConfig
     */
    public function violationForNode(int $appId, int $flowId, int $filterNodeId, array $nodeConfig, ?int $companyId): ?string
    {
        return FilterNodeExecutor::firstNumericCompareViolation(
            $nodeConfig,
            fn (array $row): ?string => $this->typeForCondition($appId, $flowId, $filterNodeId, $row, $companyId),
        );
    }

    /**
     * @param  array<string, mixed>  $condition
     */
    public function typeForCondition(int $appId, int $flowId, int $filterNodeId, array $condition, ?int $companyId): ?string
    {
        $code = trim((string) ($condition['fieldCode'] ?? $condition['field_code'] ?? ''));
        $name = trim((string) ($condition['fieldName'] ?? $condition['field_name'] ?? ''));
        if ($code !== '') {
            $byCode = $this->typeForDirectInput($appId, $flowId, $filterNodeId, $code, $companyId);
            if ($byCode !== null) {
                return $byCode;
            }
        }
        if ($name !== '' && $name !== $code) {
            return $this->typeForDirectInput($appId, $flowId, $filterNodeId, $name, $companyId);
        }

        return null;
    }

    public function typeForDirectInput(int $appId, int $flowId, int $filterNodeId, string $fieldToken, ?int $companyId): ?string
    {
        $token = trim($fieldToken);
        if ($token === '') {
            return null;
        }
        $edges = DfFlowEdge::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->where('to_node_id', $filterNodeId)
            ->get();
        if ($edges->count() !== 1) {
            return null;
        }
        $parent = DfFlowNode::query()
            ->where('id', (int) $edges->first()->from_node_id)
            ->where('flow_id', $flowId)
            ->where('app_id', $appId)
            ->first();
        if (! $parent || (string) $parent->node_type !== 'input') {
            return null;
        }
        $input = DfNodeInputConfig::query()->where('node_id', $parent->id)->first();
        if (! $input) {
            return null;
        }
        $sourceId = (int) ($input->data_source_id ?? 0);
        if ($sourceId < 1) {
            return null;
        }
        $sourceQuery = DfDataSource::query()->where('id', $sourceId)->where('app_id', $appId);
        CompanyScope::applyCompany($sourceQuery, $companyId);
        if (! $sourceQuery->exists()) {
            return null;
        }
        $fieldQuery = DfDataSourceField::query()
            ->where('data_source_id', $sourceId)
            ->where('status', 1);
        $objectId = (int) ($input->object_id ?? 0);
        if ($objectId > 0) {
            $fieldQuery->where('object_id', $objectId);
        }
        foreach ($fieldQuery->get(['field_code', 'field_name', 'field_type']) as $field) {
            $code = trim((string) $field->field_code);
            $name = trim((string) $field->field_name);
            if ($token !== $code && $token !== $name) {
                continue;
            }
            $type = trim((string) $field->field_type);

            return $type !== '' ? $type : null;
        }

        return null;
    }
}
