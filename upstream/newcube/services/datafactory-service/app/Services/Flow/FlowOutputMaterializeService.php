<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Models\DfFlowNode;
use App\Models\DfNodeOutputConfig;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Write preview-shaped rows into the output physical table.
 */
class FlowOutputMaterializeService
{
    public function __construct(
        private readonly OutputPreviewShapeBuilder $previewShapeBuilder,
        private readonly ResultTableWriter $resultTableWriter,
        private readonly TenantDataPlane $dataPlane,
        private readonly OutputResultTableProvisioner $provisioner,
    ) {}

    /**
     * @return array{inserted: int, table: string}
     */
    public function materialize(int $appId, int $flowId, ?int $companyId = null): array
    {
        $this->dataPlane->configureForCompany($companyId);
        $this->rejectInvalidNumericFilters($appId, $flowId, $companyId);

        $outputConfig = DfNodeOutputConfig::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->first();
        if (! $outputConfig || ! is_string($outputConfig->target_table_name) || trim($outputConfig->target_table_name) === '') {
            return ['inserted' => 0, 'table' => ''];
        }

        $table = Str::limit(trim($outputConfig->target_table_name), 64, '');
        if ($table === '' || ! preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return ['inserted' => 0, 'table' => $table];
        }

        $outputNode = DfFlowNode::query()
            ->where('id', $outputConfig->node_id)
            ->where('flow_id', $flowId)
            ->first();
        if (! $outputNode || $outputNode->node_type !== 'output') {
            return ['inserted' => 0, 'table' => $table];
        }

        $extra = is_array($outputConfig->extra_json) ? $outputConfig->extra_json : [];
        $outputVisible = isset($extra['output_visible_fields']) && is_array($extra['output_visible_fields'])
            ? array_values(array_map('strval', $extra['output_visible_fields']))
            : null;

        try {
            $result = $this->previewShapeBuilder->buildForOutputNode(
                $appId,
                $flowId,
                (int) $outputNode->id,
                $outputVisible,
            );
        } catch (Throwable $e) {
            Log::error('datafactory.materialize_failed', [
                'flow_id' => $flowId,
                'company_id' => $companyId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $flow = DfFlow::query()->find($flowId);
        $flowCode = $flow ? (string) $flow->flow_code : '';
        $datasetName = trim((string) ($outputConfig->dataset_name ?? ''));
        if ($datasetName === '') {
            $datasetName = 'output';
        }

        $visibleForDdl = $result['columns'];
        if (is_array($outputVisible) && $outputVisible !== []) {
            $normalized = OutputVisibleFieldNormalizer::normalize($outputVisible, $result['columns']);
            if ($normalized['status'] === 'none_matched') {
                throw ValidationException::withMessages([
                    'nodes' => [OutputVisibleFieldNormalizer::NONE_MATCHED_MESSAGE],
                ]);
            }
            if ($normalized['status'] === 'kept') {
                $visibleForDdl = $normalized['columns'];
            }
        }

        $this->provisioner->ensureForOutputNode(
            $appId,
            $flowId,
            $flowCode,
            (int) $outputNode->id,
            $datasetName,
            $table,
            $visibleForDdl,
            $companyId,
            true,
        );

        if ($result['rows'] === []) {
            return ['inserted' => 0, 'table' => $table];
        }

        return $this->resultTableWriter->flush(
            $table,
            $appId,
            $flowId,
            $result['columns'],
            $result['rows'],
            $extra,
            $companyId,
        );
    }

    /**
     * Reject illegal numeric comparisons before preview build, table rebuild, or row flush.
     */
    private function rejectInvalidNumericFilters(int $appId, int $flowId, ?int $companyId): void
    {
        $resolver = new RowFilterInputFieldTypeResolver;
        $nodes = DfFlowNode::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->where('node_type', 'row_filter')
            ->get();
        foreach ($nodes as $node) {
            $config = is_array($node->config_json) ? $node->config_json : [];
            $message = $resolver->violationForNode($appId, $flowId, (int) $node->id, $config, $companyId);
            if ($message === null) {
                continue;
            }
            throw ValidationException::withMessages([
                'nodes' => [$message],
            ]);
        }
    }
}
