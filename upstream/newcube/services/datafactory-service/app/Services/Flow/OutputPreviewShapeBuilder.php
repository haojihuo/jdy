<?php

namespace App\Services\Flow;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeJoinConfig;
use App\Services\DataFactory\Executors\DedupeNodeExecutor;
use App\Services\DataFactory\Executors\FilterNodeExecutor;
use Illuminate\Validation\ValidationException;

/**
 * 根据输出 flow 节点解析上游，生成与预览/物化一致的数据表头与行（列名均为业务侧 field_name / 预览 key）。
 */
class OutputPreviewShapeBuilder
{
    private readonly UnionResultBuilder $unionBuilder;

    private readonly PreviewSubtableJoinHelper $subtableJoin;

    public function __construct(
        private readonly DataSourcePreviewReader $previewReader,
        private readonly JoinResultBuilder $joinBuilder,
        private readonly UnionNodeConfigNormalizer $unionConfigNormalizer,
        ?PreviewSubtableJoinHelper $subtableJoin = null,
    ) {
        $this->unionBuilder = new UnionResultBuilder;
        $this->subtableJoin = $subtableJoin ?? new PreviewSubtableJoinHelper;
    }

    /**
     * @param  list<string>|null  $outputVisible  null：不按输出节点裁剪（等价 extra 无 output_visible_fields）；非空且非 []：仅保留这些列
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function buildForOutputNode(int $appId, int $flowId, int $outputFlowNodeId, ?array $outputVisible): array
    {
        $outputNode = DfFlowNode::query()
            ->where('id', $outputFlowNodeId)
            ->where('flow_id', $flowId)
            ->first();
        if (!$outputNode || $outputNode->node_type !== 'output') {
            return ['columns' => [], 'rows' => []];
        }

        $inEdge = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $outputNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (!$inEdge) {
            return ['columns' => [], 'rows' => []];
        }

        $upstream = DfFlowNode::query()
            ->where('id', $inEdge->from_node_id)
            ->where('flow_id', $flowId)
            ->first();
        if (!$upstream) {
            return ['columns' => [], 'rows' => []];
        }

        $stack = [];

        return $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $upstream->id, $outputVisible, $stack);
    }

    /**
     * @param  list<int>  $stack  防环（合并节点递归上游）
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function buildPreviewShapeForNodeId(int $appId, int $flowId, int $nodeId, ?array $outputVisible, array &$stack): array
    {
        if (in_array($nodeId, $stack, true)) {
            return ['columns' => [], 'rows' => []];
        }

        $node = DfFlowNode::query()
            ->where('id', $nodeId)
            ->where('flow_id', $flowId)
            ->first();
        if (! $node) {
            return ['columns' => [], 'rows' => []];
        }

        $stack[] = $nodeId;
        try {
            $t = (string) $node->node_type;
            if (! DfFlowNode::isAllowedNodeType($t)) {
                throw ValidationException::withMessages([
                    'node_type' => [sprintf(
                        '节点「%s」类型不受支持：%s',
                        (string) $node->node_name,
                        $t === '' ? '(空)' : $t
                    )],
                ]);
            }
            if ($t === 'input') {
                return $this->shapeFromInput($appId, $node, $outputVisible);
            }
            if ($t === 'join') {
                return $this->shapeFromJoin($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'union') {
                return $this->shapeFromUnion($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'multi_join') {
                return $this->shapeFromMultiJoin($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'aggregate') {
                return $this->shapeFromAggregate($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'filter' || $t === 'field') {
                return $this->shapeFromFilter($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'row_filter') {
                return $this->shapeFromRowFilter($appId, $flowId, $node, $outputVisible, $stack);
            }
            if ($t === 'dedupe') {
                return $this->shapeFromDedupe($appId, $flowId, $node, $outputVisible, $stack);
            }

            return ['columns' => [], 'rows' => []];
        } finally {
            array_pop($stack);
        }
    }

    /**
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromMultiJoin(int $appId, int $flowId, DfFlowNode $node, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        if ($incoming->count() < 2) {
            return ['columns' => [], 'rows' => []];
        }
        $branchShapes = [];
        foreach ($incoming as $e) {
            $branchShapes[] = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $e->from_node_id, null, $stack);
        }
        $cfg = is_array($node->config_json) ? $node->config_json : [];
        $built = (new MultiJoinResultBuilder)->build(
            $branchShapes,
            $cfg,
            (string) $node->node_name,
            (string) $node->id,
        );
        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }
        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromUnion(int $appId, int $flowId, DfFlowNode $unionNode, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $unionNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        if ($incoming->count() < 2) {
            return ['columns' => [], 'rows' => []];
        }

        $branchShapes = [];
        $branchNodes = [];
        foreach ($incoming as $edge) {
            $fromId = (int) $edge->from_node_id;
            $branchShapes[] = $this->buildPreviewShapeForNodeId($appId, $flowId, $fromId, null, $stack);
            $branchNodes[] = DfFlowNode::query()->find($fromId);
        }

        $cfg = is_array($unionNode->config_json) ? $unionNode->config_json : [];
        $branchCount = count($branchShapes);
        $schemaSync = new UnionUpstreamSchemaSync(unionNormalizer: $this->unionConfigNormalizer);
        $normMaps = $schemaSync->resolveNormMaps($branchShapes, $cfg, $branchNodes);
        if ($normMaps === []) {
            return ['columns' => [], 'rows' => []];
        }

        $built = $this->unionBuilder->build($branchShapes, $normMaps, $this->unionBuildOptionsFromConfig($cfg));

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * 清洗节点：单入线，对上游预览形状应用字段设置 / 公式 / 筛选。
     *
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromFilter(int $appId, int $flowId, DfFlowNode $filterNode, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $filterNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $incoming) {
            return ['columns' => [], 'rows' => []];
        }

        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);
        if ($up['columns'] === [] && $up['rows'] === []) {
            return ['columns' => [], 'rows' => []];
        }

        $payload = is_array($filterNode->config_json) ? $filterNode->config_json : [];
        $fc = DfNodeFilterConfig::query()->where('node_id', $filterNode->id)->first();
        if ($fc instanceof DfNodeFilterConfig) {
            $clean = is_array($fc->clean_rules_json) ? $fc->clean_rules_json : [];
            $payload = array_merge($payload, $clean);
            $fj = is_array($fc->filter_conditions_json) ? $fc->filter_conditions_json : [];
            if ($fj !== []) {
                $payload['filters'] = $fj;
            }
        }

        $labels = is_array($up['labels'] ?? null) ? $up['labels'] : [];
        $built = (new CleanNodeResultBuilder)->build(
            $up['columns'],
            $up['rows'],
            $payload,
            $labels,
            (string) $filterNode->node_name,
            (string) $filterNode->id,
        );

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * 筛选节点（row_filter）：单入线，仅按条件过滤行，列结构与上游一致。
     *
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromRowFilter(int $appId, int $flowId, DfFlowNode $node, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $incoming) {
            return ['columns' => [], 'rows' => []];
        }

        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);
        if ($up['columns'] === [] && $up['rows'] === []) {
            return ['columns' => [], 'rows' => []];
        }

        $payload = is_array($node->config_json) ? $node->config_json : [];
        try {
            $built = (new FilterNodeExecutor)->applyToShape($up, $payload);
        } catch (\InvalidArgumentException $e) {
            if (! FilterNodeExecutor::isNumericCompareMessage($e->getMessage())) {
                throw $e;
            }
            // Draft save derives output columns through this shape. Keep the upstream columns
            // instead of failing the save or presenting the illegal comparison as zero rows.
            $built = $up;
        }
        if (! isset($built['labels']) && isset($up['labels'])) {
            $built['labels'] = $up['labels'];
        }

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * 去重节点（dedupe）：单入线，按选定字段组合键保留首行。
     *
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromDedupe(int $appId, int $flowId, DfFlowNode $node, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $incoming) {
            return ['columns' => [], 'rows' => []];
        }

        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);
        if ($up['columns'] === [] && $up['rows'] === []) {
            return ['columns' => [], 'rows' => []];
        }

        $payload = is_array($node->config_json) ? $node->config_json : [];
        $built = (new DedupeNodeExecutor)->applyToShape($up, $payload);

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * 对外：计算某画布节点当前输出形状（无输出节点列裁剪），供发布校验等复用。
     *
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function buildPreviewShapeForNode(int $appId, int $flowId, int $nodeId): array
    {
        $stack = [];

        return $this->buildPreviewShapeForNodeId($appId, $flowId, $nodeId, null, $stack);
    }

    /**
     * 将输入节点 select_fields_json 解析为当前预览列键（CUBE 为 field_code，文件/库为 field_name）。
     * 兼容旧画布同时存过 field_code 与中文 field_name。
     *
     * @param  list<string>  $selectTokens   select_fields_json（field_code 或 field_name）
     * @param  list<string>  $previewColumns 预览列顺序
     * @return list<string>  与预览对齐的列键；若无法解析出任何一项则回退为全部预览列
     */
    private function resolveInputSelectToPreviewColumnLabels(int $dataSourceId, int $objectId, array $selectTokens, array $previewColumns): array
    {
        if ($selectTokens === []) {
            return $previewColumns;
        }
        $fields = DfDataSourceField::query()
            ->where('data_source_id', $dataSourceId)
            ->where('object_id', $objectId)
            ->where('status', 1)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get(['field_code', 'field_name']);
        $codeToName = [];
        $nameToCode = [];
        foreach ($fields as $f) {
            $fc = trim((string) $f->field_code);
            $fn = trim((string) $f->field_name);
            if ($fc !== '') {
                $codeToName[$fc] = $fn !== '' ? $fn : $fc;
            }
            if ($fn !== '') {
                $nameToCode[$fn] = $fc !== '' ? $fc : $fn;
            }
        }
        $previewSet = array_fill_keys(array_map('strval', $previewColumns), true);
        $resolved = [];
        $seen = [];
        foreach ($selectTokens as $token) {
            $t = trim((string) $token);
            if ($t === '') {
                continue;
            }
            $name = null;
            if (isset($previewSet[$t])) {
                $name = $t;
            } elseif (isset($codeToName[$t]) && isset($previewSet[$codeToName[$t]])) {
                $name = $codeToName[$t];
            } elseif (isset($nameToCode[$t]) && isset($previewSet[$nameToCode[$t]])) {
                $name = $nameToCode[$t];
            }
            if ($name !== null && ! isset($seen[$name])) {
                $resolved[] = $name;
                $seen[$name] = true;
            }
        }

        return $resolved !== [] ? $resolved : $previewColumns;
    }

    /**
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromInput(int $appId, DfFlowNode $inputNode, ?array $outputVisible): array
    {
        $ic = DfNodeInputConfig::query()->where('node_id', $inputNode->id)->first();
        $sourceCode = '';
        if ($ic) {
            $ds = DfDataSource::query()->find($ic->data_source_id);
            $sourceCode = $ds ? (string) $ds->source_code : '';
        }
        if ($sourceCode === '') {
            return ['columns' => [], 'rows' => []];
        }
        $companyId = isset($inputNode->company_id) ? (int) $inputNode->company_id : null;
        $p = $this->previewReader->preview($appId, $sourceCode, $companyId > 0 ? $companyId : null, true);
        $columns = $p['columns'];
        $rows = $p['rows'];
        $sel = $ic && is_array($ic->select_fields_json) ? array_values(array_map('strval', $ic->select_fields_json)) : null;
        if ($sel === []) {
            return ['columns' => [], 'rows' => [], 'labels' => []];
        }
        if ($sel !== null) {
            $labels = $this->resolveInputSelectToPreviewColumnLabels(
                (int) $ic->data_source_id,
                (int) $ic->object_id,
                $sel,
                $columns,
            );
            $set = array_fill_keys($labels, true);
            $columns = array_values(array_filter($columns, fn ($c) => isset($set[(string) $c])));
            foreach ($rows as &$r) {
                $nr = [];
                foreach ($columns as $c) {
                    $nr[$c] = $r[$c] ?? null;
                }
                $r = $nr;
            }
            unset($r);
        }
        if ($outputVisible !== null && $outputVisible !== []) {
            $set = array_fill_keys($outputVisible, true);
            $columns = array_values(array_filter($columns, fn ($c) => isset($set[(string) $c])));
            foreach ($rows as &$r) {
                $nr = [];
                foreach ($columns as $c) {
                    $nr[$c] = $r[$c] ?? null;
                }
                $r = $nr;
            }
            unset($r);
        }

        $layout = is_array($p['preview_layout'] ?? null) ? $p['preview_layout'] : null;
        $previewColumns = $p['columns'];
        if (
            $this->subtableJoin->layoutHasSubtableStructure($layout, $previewColumns)
            && ! $this->subtableJoin->shouldUseSubtableRowJoin($layout, $columns, $previewColumns)
        ) {
            $rows = $this->subtableJoin->collapseRowsToMainTable($rows, $columns, $layout);
        }

        $rawNames = is_array($layout) && is_array($layout['column_display_names'] ?? null)
            ? $layout['column_display_names']
            : [];
        $labels = [];
        foreach ($columns as $c) {
            $key = (string) $c;
            $lab = trim((string) ($rawNames[$key] ?? ''));
            $labels[$key] = $lab !== '' ? $lab : $key;
        }

        return ['columns' => $columns, 'rows' => $rows, 'labels' => $labels];
    }

    /**
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromAggregate(int $appId, int $flowId, DfFlowNode $aggregateNode, ?array $outputVisible, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $aggregateNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $incoming) {
            return ['columns' => [], 'rows' => []];
        }

        $up = $this->buildPreviewShapeForNodeId($appId, $flowId, (int) $incoming->from_node_id, null, $stack);
        if ($up['columns'] === [] && $up['rows'] === []) { // jdy2-k1: aggregate shape without rows
            return ['columns' => [], 'rows' => []];
        }

        $ac = DfNodeAggregateConfig::query()->where('node_id', $aggregateNode->id)->first();
        $payload = is_array($aggregateNode->config_json) ? $aggregateNode->config_json : [];
        if ($ac) {
            $payload = array_merge($payload, [
                'groupFields' => is_array($ac->group_fields_json) ? $ac->group_fields_json : [],
                'metrics' => is_array($ac->aggregate_fields_json) ? $ac->aggregate_fields_json : [],
            ]);
        }

        $norm = (new AggregateNodeConfigNormalizer)->normalize($payload);
        if ($norm['groups'] === [] && $norm['metrics'] === []) {
            return ['columns' => [], 'rows' => []];
        }

        $built = (new AggregateResultBuilder)->build($up['rows'], $norm['groups'], $norm['metrics']);

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * @param  list<int>  $stack
     * @param  list<string>|null  $outputVisible
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function shapeFromJoin(int $appId, int $flowId, DfFlowNode $joinNode, ?array $outputVisible, array &$stack): array
    {
        $jc = DfNodeJoinConfig::query()->where('node_id', $joinNode->id)->first();
        if (!$jc) {
            return ['columns' => [], 'rows' => []];
        }

        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $joinNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->limit(2)
            ->get();
        if ($incoming->count() < 2) {
            return ['columns' => [], 'rows' => []];
        }

        $leftId = (int) $incoming[0]->from_node_id;
        $rightId = (int) $incoming[1]->from_node_id;
        $leftShape = $this->buildPreviewShapeForNodeId($appId, $flowId, $leftId, null, $stack);
        $rightShape = $this->buildPreviewShapeForNodeId($appId, $flowId, $rightId, null, $stack);

        $conds = [];
        $rawConds = $jc->join_conditions_json;
        if (is_array($rawConds)) {
            foreach ($rawConds as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $conds[] = [
                    'leftField' => (string) ($row['left_field'] ?? $row['leftField'] ?? ''),
                    'rightField' => (string) ($row['right_field'] ?? $row['rightField'] ?? ''),
                ];
            }
        }

        $joinType = (string) $jc->join_type;
        $joinVisible = is_array($jc->select_fields_json) ? array_map('strval', $jc->select_fields_json) : [];
        $joinVisibleArg = $joinVisible !== [] ? $joinVisible : null;

        $conds = $this->mapJoinConditionsToPreviewColumnKeys(
            $leftId,
            $rightId,
            $conds,
            $leftShape['columns'],
            $rightShape['columns'],
        );

        $built = $this->joinBuilder->build(
            $leftShape['columns'],
            $leftShape['rows'],
            $rightShape['columns'],
            $rightShape['rows'],
            $joinType !== '' ? $joinType : 'inner',
            $conds,
            $joinVisibleArg,
        );

        if ($outputVisible === null || $outputVisible === []) {
            return $built;
        }

        $set = array_fill_keys($outputVisible, true);
        $cols = array_values(array_filter($built['columns'], fn ($c) => isset($set[(string) $c])));
        $rows = [];
        foreach ($built['rows'] as $r) {
            $line = [];
            foreach ($cols as $c) {
                $line[$c] = $r[$c] ?? null;
            }
            $rows[] = $line;
        }

        return ['columns' => $cols, 'rows' => $rows];
    }

    /**
     * 将 join_conditions 中的左右键规范为预览行使用的列名（与 DataSourcePreviewReader 一致，一般为 field_name）。
     * 旧数据可能存 field_code，会导致所有行 join key 为空串而错误匹配。
     *
     * @param  list<array{leftField: string, rightField: string}>  $conds
     * @param  list<string>  $leftPreviewColumns
     * @param  list<string>  $rightPreviewColumns
     * @return list<array{leftField: string, rightField: string}>
     */
    private function mapJoinConditionsToPreviewColumnKeys(
        int $leftInputNodeId,
        int $rightInputNodeId,
        array $conds,
        array $leftPreviewColumns,
        array $rightPreviewColumns,
    ): array {
        $out = [];
        foreach ($conds as $c) {
            if (!is_array($c)) {
                continue;
            }
            $lf = $this->joinCondFieldToPreviewColumn($leftInputNodeId, (string) ($c['leftField'] ?? ''), $leftPreviewColumns);
            $rf = $this->joinCondFieldToPreviewColumn($rightInputNodeId, (string) ($c['rightField'] ?? ''), $rightPreviewColumns);
            if (trim($lf) === '' || trim($rf) === '') {
                continue;
            }
            $out[] = ['leftField' => $lf, 'rightField' => $rf];
        }

        return $out;
    }

    /**
     * @param  list<string>  $previewColumns
     */
    private function joinCondFieldToPreviewColumn(int $upstreamNodeId, string $raw, array $previewColumns): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        $previewColumns = array_map('strval', $previewColumns);
        if (in_array($raw, $previewColumns, true)) {
            return $raw;
        }
        $node = DfFlowNode::query()->find($upstreamNodeId);
        if ($node && (string) $node->node_type === 'input') {
            $ic = DfNodeInputConfig::query()->where('node_id', $upstreamNodeId)->first();
            if ($ic) {
                $rows = DfDataSourceField::query()
                    ->where('data_source_id', (int) $ic->data_source_id)
                    ->where('object_id', (int) $ic->object_id)
                    ->get(['field_code', 'field_name']);
                foreach ($rows as $f) {
                    $fc = trim((string) $f->field_code);
                    $fn = trim((string) $f->field_name);
                    if ($raw === $fc && $fn !== '' && in_array($fn, $previewColumns, true)) {
                        return $fn;
                    }
                    if ($raw === $fn && $fc !== '' && in_array($fc, $previewColumns, true)) {
                        return $fc;
                    }
                    if ($raw === $fc && $fc !== '' && in_array($fc, $previewColumns, true)) {
                        return $fc;
                    }
                }
            }
        }
        foreach ($previewColumns as $col) {
            if (strcasecmp(trim($col), $raw) === 0) {
                return $col;
            }
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array{empty_fill: 'null'|'empty_string', dedupe_enabled: bool, dedupe_fields: list<string>}
     */
    private function unionBuildOptionsFromConfig(array $cfg): array
    {
        $fillRaw = (string) ($cfg['union_empty_fill'] ?? $cfg['unionEmptyFill'] ?? 'null');
        $emptyFill = $fillRaw === 'empty_string' ? 'empty_string' : 'null';
        $dedupeEnabled = (bool) ($cfg['union_dedupe_enabled'] ?? $cfg['unionDedupeEnabled'] ?? false);
        $rawFields = $cfg['union_dedupe_fields'] ?? $cfg['unionDedupeFields'] ?? [];
        $dedupeFields = [];
        if (is_array($rawFields)) {
            foreach ($rawFields as $f) {
                $s = trim((string) $f);
                if ($s !== '') {
                    $dedupeFields[] = $s;
                }
            }
        }

        return [
            'empty_fill' => $emptyFill,
            'dedupe_enabled' => $dedupeEnabled,
            'dedupe_fields' => $dedupeFields,
        ];
    }
}
