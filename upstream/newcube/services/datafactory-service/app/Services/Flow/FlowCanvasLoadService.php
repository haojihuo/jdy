<?php

namespace App\Services\Flow;

use App\Models\DfDataSource;
use App\Models\DfFlow;
use App\Services\Cache\DataFactoryCacheService;
use App\Support\CompanyScope;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeJoinConfig;
use App\Models\DfNodeOutputConfig;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 从数据库组装编排画布，供 GET 详情 / 编辑回显（与 FlowCanvasSaveService 字段互逆）。
 */
class FlowCanvasLoadService
{
    public function __construct(
        private readonly DataFactoryCacheService $cache,
    ) {}
    /**
     * @return array{
     *     flow_id: int,
     *     flow_code: string,
     *     flow_name: string,
     *     canvas_json: array<string, mixed>|null,
     *     nodes: list<array<string, mixed>>,
     *     edges: list<array<string, mixed>>,
     *     publish_status: int,
     *     publish_version: int,
     *     published_at: string|null
     * }
     */
    public function loadForEdit(int $appId, int $flowId, ?int $companyId = null): array
    {
        // jdy2-audit: Z-020 check owner before cache —— 缓存键不含企业，命中缓存时回调里的归属校验不会执行
        if (CompanyScope::findFlow($appId, $flowId, $companyId) === null) {
            throw (new ModelNotFoundException)->setModel(DfFlow::class, [$flowId]);
        }

        return $this->cache->rememberFlowCanvas($flowId, function () use ($appId, $flowId, $companyId) {
            return $this->loadForEditFromDb($appId, $flowId, $companyId);
        });
    }

    private function loadForEditFromDb(int $appId, int $flowId, ?int $companyId = null): array
    {
        $flow = CompanyScope::findFlow($appId, $flowId, $companyId);
        if (! $flow) {
            throw (new ModelNotFoundException)->setModel(DfFlow::class, [$flowId]);
        }

        $nodes = DfFlowNode::query()
            ->where('flow_id', $flowId)
            ->where('app_id', $appId)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();

        $dbIdToClientId = [];
        foreach ($nodes as $n) {
            $dbIdToClientId[(int) $n->id] = (string) $n->node_code;
        }

        $inputByNodeId = DfNodeInputConfig::query()->where('flow_id', $flowId)->get()->keyBy('node_id');
        $joinByNodeId = DfNodeJoinConfig::query()->where('flow_id', $flowId)->get()->keyBy('node_id');
        $aggregateByNodeId = DfNodeAggregateConfig::query()->where('flow_id', $flowId)->get()->keyBy('node_id');
        $outputByNodeId = DfNodeOutputConfig::query()->where('flow_id', $flowId)->get()->keyBy('node_id');
        $filterByNodeId = DfNodeFilterConfig::query()->where('flow_id', $flowId)->get()->keyBy('node_id');

        $nodesPayload = [];
        foreach ($nodes as $n) {
            $clientId = (string) $n->node_code;
            $type = (string) $n->node_type;
            $config = is_array($n->config_json) ? $n->config_json : [];

            if ($type === 'input') {
                $ic = $inputByNodeId->get($n->id);
                if ($ic instanceof DfNodeInputConfig) {
                    $source = DfDataSource::query()->find($ic->data_source_id);
                    if ($source) {
                        $config['datasetCode'] = $source->source_code;
                    }
                    $config = InputFieldSelection::applyToClientConfig(
                        is_array($ic->select_fields_json) ? $ic->select_fields_json : null,
                        $config,
                    );
                }
            }

            if ($type === 'join') {
                $jc = $joinByNodeId->get($n->id);
                if ($jc instanceof DfNodeJoinConfig) {
                    $config['join_type'] = $jc->join_type;
                    $rawConds = $jc->join_conditions_json;
                    $joinConds = [];
                    if (is_array($rawConds)) {
                        $i = 0;
                        foreach ($rawConds as $row) {
                            if (! is_array($row)) {
                                continue;
                            }
                            $lf = (string) ($row['left_field'] ?? $row['leftField'] ?? '');
                            $rf = (string) ($row['right_field'] ?? $row['rightField'] ?? '');
                            $joinConds[] = [
                                'id' => 'jc_loaded_'.$n->id.'_'.($i++),
                                'leftField' => $lf,
                                'rightField' => $rf,
                            ];
                        }
                    }
                    $config['join_conditions'] = $joinConds;
                    $vis = $jc->select_fields_json;
                    if (is_array($vis) && count($vis) > 0) {
                        $config['join_visible_fields'] = array_values(array_map('strval', $vis));
                    } else {
                        unset($config['join_visible_fields'], $config['joinVisibleFields']);
                    }
                }
            }

            if ($type === 'aggregate') {
                $ag = $aggregateByNodeId->get($n->id);
                if ($ag instanceof DfNodeAggregateConfig) {
                    $norm = new AggregateNodeConfigNormalizer;
                    $client = $norm->toClient(
                        is_array($ag->group_fields_json) ? $ag->group_fields_json : [],
                        is_array($ag->aggregate_fields_json) ? $ag->aggregate_fields_json : [],
                    );
                    $config['groupFields'] = $client['groupFields'];
                    $config['metrics'] = $client['metrics'];
                }
            }

            if ($type === 'filter' || $type === 'field') {
                $fc = $filterByNodeId->get($n->id);
                if ($fc instanceof DfNodeFilterConfig) {
                    $clean = is_array($fc->clean_rules_json) ? $fc->clean_rules_json : [];
                    if (isset($clean['selected_fields']) && is_array($clean['selected_fields'])) {
                        $config['selected_fields'] = $clean['selected_fields'];
                    }
                    if (isset($clean['formula_fields']) && is_array($clean['formula_fields'])) {
                        $config['formula_fields'] = $clean['formula_fields'];
                    }
                    $fj = is_array($fc->filter_conditions_json) ? $fc->filter_conditions_json : [];
                    if ($fj !== []) {
                        $config['filters'] = $fj;
                    } elseif (isset($clean['filters']) && is_array($clean['filters'])) {
                        $config['filters'] = $clean['filters'];
                    }
                }
            }

            if ($type === 'output') {
                $oc = $outputByNodeId->get($n->id);
                if ($oc instanceof DfNodeOutputConfig) {
                    $config['output_dataset_name'] = $oc->dataset_name;
                    if ($oc->target_table_name) {
                        $config['target_table_name'] = $oc->target_table_name;
                    }
                    $extra = $oc->extra_json;
                    if (is_array($extra) && isset($extra['output_visible_fields']) && is_array($extra['output_visible_fields'])) {
                        $config['output_visible_fields'] = array_values(array_map('strval', $extra['output_visible_fields']));
                    }
                }
                // 侧表未登记物理表时，不以节点 JSON 里遗留的 target_table_name 为准（复制流/历史脏数据）
                if (! ($oc instanceof DfNodeOutputConfig) || ! $oc->target_table_name) {
                    unset($config['target_table_name'], $config['targetTableName']);
                }
            }

            $nodesPayload[] = [
                'client_id' => $clientId,
                'type' => $type,
                'name' => (string) $n->node_name,
                'pos_x' => (float) $n->pos_x,
                'pos_y' => (float) $n->pos_y,
                'config' => $config,
            ];
        }

        $edgesOut = [];
        $edgeRows = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('app_id', $appId)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();

        foreach ($edgeRows as $e) {
            $fromId = (int) $e->from_node_id;
            $toId = (int) $e->to_node_id;
            if (! isset($dbIdToClientId[$fromId], $dbIdToClientId[$toId])) {
                continue;
            }
            $edgesOut[] = [
                'client_id' => (string) $e->edge_code,
                'from_client_id' => $dbIdToClientId[$fromId],
                'to_client_id' => $dbIdToClientId[$toId],
            ];
        }

        return [
            'flow_id' => (int) $flow->id,
            'flow_code' => (string) $flow->flow_code,
            'flow_name' => (string) $flow->flow_name,
            'canvas_json' => $flow->canvas_json,
            'nodes' => $nodesPayload,
            'edges' => $edgesOut,
            'publish_status' => (int) ($flow->publish_status ?? 0),
            'publish_version' => (int) ($flow->publish_version ?? 0),
            'published_at' => $flow->published_at?->toIso8601String(),
        ];
    }
}
