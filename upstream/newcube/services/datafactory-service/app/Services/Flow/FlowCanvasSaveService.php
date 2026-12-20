<?php

namespace App\Services\Flow;

use App\Models\DfDataSource;
use App\Models\DfDataSourceObject;
use App\Models\DfFlow;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfFlowRun;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeJoinConfig;
use App\Models\DfNodeOutputConfig;
use App\Models\DfResultTable;
use App\Services\Cache\DataFactoryCacheService;
use App\Services\Plan\DataFactoryCardQuotaService;
use App\Support\CompanyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * 将前端画布（nodes/edges + node.config）落库到 df_flows / df_flow_nodes / df_flow_edges
 * 及 df_node_input_config、df_node_join_config、df_node_output_config。
 *
 * node.config 映射约定：
 * - 输入：datasetCode|dataset_code → 解析 df_data_sources + 首个 df_data_source_objects；
 *   select_field_codes|selectFieldCodes → select_fields_json。缺省或 null 存 null（未配置，默认全选）；显式 [] 原样保存。
 * - 关联：join_type、join_conditions（{leftField,rightField}）、join_visible_fields →
 *   join_type、join_conditions_json、select_fields_json。
 * - 清洗（filter）：selected_fields / formula_fields / filters → df_node_filter_config.clean_rules_json
 *   与 filter_conditions_json（与 filters 对象一致，便于兼容读取）。
 * - 输出：output_visible_fields → extra_json；可选 output_dataset_name、target_table_name。
 * - 输出物理表：事务内先写入 df_flow_edges 与 df_node_output_config（便于推导列）；CREATE / ALTER（补齐缺失列）在事务提交之后执行（避免 MySQL DDL 隐式提交破坏事务）。
 *   物化写入由发布 / 手动更新数据触发，save 不执行物化。
 */
class FlowCanvasSaveService
{
    /**
     * 输出物理表 DDL（CREATE TABLE / ALTER ADD 列）不能在 MySQL 中与 {@see DB::transaction} 同事务执行：DDL 会隐式提交并结束事务，
     * 导致事务收尾时报 “There is no active transaction”。在图数据写入提交后再执行建表。
     *
     * @var list<array{app_id: int, flow_id: int, flow_code: string, node_id: int, dataset_name: string, target_table: string, columns: list<string>, company_id: int|null, mode: string, registry_id: int}>
     */
    private array $pendingOutputTableProvisions = [];

    public function __construct(
        private readonly OutputResultTableProvisioner $outputResultTableProvisioner,
        private readonly OutputEffectiveColumnsResolver $outputEffectiveColumnsResolver,
        private readonly OutputPhysicalColumnNaming $columnNaming,
        private readonly DataFactoryCardQuotaService $cardQuotas,
        private readonly DataFactoryCacheService $dfCache,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  已通过校验的请求体
     * @return array{flow_id: int, flow_code: string, flow_name: string}
     */
    public function save(array $payload, ?int $companyId = null): array
    {
        $this->pendingOutputTableProvisions = [];

        $existingFlowId = isset($payload['flow_id']) ? (int) $payload['flow_id'] : 0;
        $editLocked = false;
        if ($existingFlowId > 0) {
            if (! $this->dfCache->acquireFlowEditLock($existingFlowId)) {
                throw ValidationException::withMessages([
                    'flow_id' => "\u{5f53}\u{524d}\u{6570}\u{636e}\u{6d41}\u{6b63}\u{5728}\u{4fdd}\u{5b58}\u{6216}\u{53d1}\u{5e03}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{518d}\u{8bd5}",
                ]);
            }
            $editLocked = true;
        }

        try {
        OutputTableOwnershipGuard::assertSingleOutputPayload(
            is_array($payload['nodes'] ?? null) ? $payload['nodes'] : []
        );
        $result = DB::transaction(function () use ($payload, $companyId) {
            $appId = (int) $payload['app_id'];
            $flowName = (string) $payload['flow_name'];
            $canvasJson = $payload['canvas_json'] ?? null;
            $nodes = $payload['nodes'];
            $edges = $payload['edges'];
            $flowId = isset($payload['flow_id']) ? (int) $payload['flow_id'] : null;

            $flowWasCreated = false;
            if ($flowId) {
                $flow = CompanyScope::findFlow($appId, $flowId, $companyId);
                if (! $flow) {
                    throw ValidationException::withMessages(['flow_id' => '数据流不存在或不属于当前应用']);
                }
                $flow = DfFlow::query()->where('id', $flow->id)->lockForUpdate()->first();
                if (! $flow) {
                    throw ValidationException::withMessages(['flow_id' => '数据流不存在或不属于当前应用']);
                }
                \App\Support\Jdy2FlowRunHealer::failStaleRuns($appId, $flowId); // jdy2-audit: Z-084 heal stale runs
                $activeRun = DfFlowRun::query()
                    ->where('app_id', $appId)
                    ->where('flow_id', $flowId)
                    ->whereIn('status', ['pending', 'running']);
                if ($companyId !== null) {
                    $activeRun->where(function ($w) use ($companyId) {
                        $w->where('company_id', $companyId); // jdy2-audit: Z-081 strict company
                    });
                }
                if ($this->dfCache->getFlowRunLockHolder($flowId) !== null || $activeRun->exists()) {
                    throw ValidationException::withMessages([
                        'flow_id' => "\u{5f53}\u{524d}\u{6570}\u{636e}\u{6d41}\u{6b63}\u{5728}\u{6267}\u{884c}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{518d}\u{4fdd}\u{5b58}",
                    ]);
                }
            } else {
                $this->cardQuotas->assertCanCreateCard($companyId);
                $flowCode = isset($payload['flow_code']) && is_string($payload['flow_code']) && $payload['flow_code'] !== ''
                    ? Str::limit(trim($payload['flow_code']), 64, '')
                    : $this->generateFlowCode($appId, $companyId);
                if ($flowCode === '') {
                    $flowCode = $this->generateFlowCode($appId, $companyId);
                }
                $this->assertFlowCodeAvailable($appId, $flowCode, $companyId);
                $flow = new DfFlow;
                $flow->app_id = $appId;
                $flow->company_id = $companyId;
                $flow->flow_code = $flowCode;
                $flow->flow_name = $flowName;
                $flow->flow_type = 'etl';
                $flow->status = 1;
                $flow->canvas_json = $canvasJson;
                $flow->save();
                $flowId = (int) $flow->id;
                $flowWasCreated = true;
            }

            $flow->flow_name = $flowName;
            if ($canvasJson !== null) {
                $flow->canvas_json = $canvasJson;
            }
            if ($companyId !== null && $flow->company_id === null) {
                $flow->company_id = $companyId;
            }
            $flow->draft_revision = (int) ($flow->draft_revision ?? 0) + 1;
            $flow->has_unpublished_changes = UnpublishedFlowRunGuard::flagAfterDraftSave((int) ($flow->publish_status ?? 0));
            $flow->save();

            $this->replaceGraph($appId, $flowId, $nodes, $edges, $companyId, $flowWasCreated);

            return [
                'flow_id' => $flowId,
                'flow_code' => $flow->flow_code,
                'flow_name' => $flow->flow_name,
            ];
        });
        } finally {
            if ($editLocked) {
                $this->dfCache->releaseFlowEditLock($existingFlowId);
            }
        }

        foreach ($this->pendingOutputTableProvisions as $p) {
            if (($p['mode'] ?? '') === 'paused') {
                continue;
            }
            try {
                if (($p['mode'] ?? '') === 'create') {
                    $this->outputResultTableProvisioner->createNewRegisteredTable(
                        (int) $p['registry_id'],
                        $p['app_id'],
                        $p['flow_id'],
                        $p['flow_code'],
                        $p['node_id'],
                        $p['dataset_name'],
                        $p['target_table'],
                        $p['columns'],
                        (int) $p['company_id'],
                    );
                } else {
                    $this->outputResultTableProvisioner->ensureForOutputNode(
                        $p['app_id'],
                        $p['flow_id'],
                        $p['flow_code'],
                        $p['node_id'],
                        $p['dataset_name'],
                        $p['target_table'],
                        $p['columns'],
                        $p['company_id'],
                    );
                }
            } catch (Throwable $e) {
                if (($p['mode'] ?? '') === 'create') {
                    try {
                        OutputTableOwnershipGuard::deleteCreatingRegistry(
                            (int) ($p['registry_id'] ?? 0),
                            (int) ($p['company_id'] ?? 0),
                            (int) $p['flow_id'],
                            (string) $p['target_table'],
                        );
                    } catch (Throwable) {
                        // Keep the create failure. Compensation never drops a physical table.
                    }
                }
                throw $e;
            }
        }

        $this->dfCache->forgetFlowCanvas((int) $result['flow_id']);
        $this->dfCache->forgetQuota((int) $payload['app_id'], $companyId);

        return $result;
    }

    /**
     * 节点显示名：name / node_name / label；空则按类型默认（与前端 {@see getDefaultNodeName} 对齐）。
     *
     * @param  array<string, mixed>  $nodePayload
     */
    private function resolveNodeDisplayName(string $type, array $nodePayload): string
    {
        $raw = trim((string) ($nodePayload['name'] ?? $nodePayload['node_name'] ?? $nodePayload['label'] ?? ''));
        $name = Str::limit($raw, 128, '');
        if ($name !== '') {
            return $name;
        }

        return match (strtolower(trim($type))) {
            'input' => '输入',
            'join' => '关联',
            'multi_join' => '多表联查',
            'union' => '合并',
            'aggregate' => '分组',
            'filter' => '清洗',
            'field' => '列设置',
            'row_filter' => '筛选',
            'dedupe' => '去重',
            'output' => '输出',
            default => '未命名节点',
        };
    }

    private function generateFlowCode(int $appId, ?int $companyId = null): string
    {
        for ($i = 0; $i < 5; $i++) {
            $code = 'flow_'.Str::lower(Str::random(12));
            if (! $this->flowCodeExists($appId, $code, $companyId)) {
                return Str::limit($code, 64, '');
            }
        }

        return Str::limit('flow_'.Str::lower(uniqid('', true)), 64, '');
    }

    private function flowCodeExists(int $appId, string $code, ?int $companyId = null): bool
    {
        $q = DfFlow::query()->where('app_id', $appId)->where('flow_code', $code);
        CompanyScope::applyCompany($q, $companyId);

        return $q->exists();
    }

    private function assertFlowCodeAvailable(int $appId, string $code, ?int $companyId = null): void
    {
        if ($this->flowCodeExists($appId, $code, $companyId)) {
            throw ValidationException::withMessages(['flow_code' => '数据流编码已存在，请更换']);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     */
    private function replaceGraph(int $appId, int $flowId, array $nodes, array $edges, ?int $companyId = null, bool $flowWasCreated = false): void
    {
        OutputTableOwnershipGuard::assertSingleOutputPayload($nodes);

        DB::table('df_flow_edges')->where('flow_id', $flowId)->delete();
        DB::table('df_node_input_config')->where('flow_id', $flowId)->delete();
        DB::table('df_node_join_config')->where('flow_id', $flowId)->delete();
        DB::table('df_node_output_config')->where('flow_id', $flowId)->delete();
        DB::table('df_node_filter_config')->where('flow_id', $flowId)->delete();
        DB::table('df_node_aggregate_config')->where('flow_id', $flowId)->delete();
        DB::table('df_flow_nodes')->where('flow_id', $flowId)->delete();

        $flowCode = (string) (DfFlow::query()->where('id', $flowId)->value('flow_code') ?? '');

        $clientToDbId = [];
        $sortNo = 0;
        $nodeRows = [];

        foreach ($nodes as $nodePayload) {
            $clientId = (string) $nodePayload['client_id'];
            $nodeCode = Str::limit($clientId, 64, '');
            $type = (string) $nodePayload['type'];
            $name = $this->resolveNodeDisplayName($type, $nodePayload);
            if (! DfFlowNode::isAllowedNodeType($type)) {
                throw ValidationException::withMessages([
                    'nodes' => [sprintf('节点「%s」类型不受支持：%s', $name, $type)],
                ]);
            }
            $posX = isset($nodePayload['pos_x']) ? (float) $nodePayload['pos_x'] : 0.0;
            $posY = isset($nodePayload['pos_y']) ? (float) $nodePayload['pos_y'] : 0.0;
            $config = is_array($nodePayload['config'] ?? null) ? $nodePayload['config'] : [];

            $row = DfFlowNode::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'flow_id' => $flowId,
                'node_code' => $nodeCode,
                'node_name' => $name,
                'node_type' => $type,
                'pos_x' => $posX,
                'pos_y' => $posY,
                'config_json' => $config,
                'sort_no' => $sortNo++,
                'status' => 1,
            ]);

            $dbId = (int) $row->id;
            $clientToDbId[$clientId] = $dbId;
            $nodeRows[] = ['client_id' => $clientId, 'type' => $type, 'name' => $name, 'db_id' => $dbId, 'config' => $config];
        }

        $edgeSort = 0;
        foreach ($edges as $edgePayload) {
            $fromClient = (string) $edgePayload['from_client_id'];
            $toClient = (string) $edgePayload['to_client_id'];
            if (!isset($clientToDbId[$fromClient], $clientToDbId[$toClient])) {
                throw ValidationException::withMessages(['edges' => '连线引用了不存在的节点：' . $fromClient . ' → ' . $toClient]);
            }
            $edgeCode = isset($edgePayload['client_id']) && is_string($edgePayload['client_id']) && $edgePayload['client_id'] !== ''
                ? Str::limit($edgePayload['client_id'], 64, '')
                : Str::limit(md5($fromClient . '|' . $toClient . '|' . $edgeSort), 32, '');
            DfFlowEdge::query()->create([
                'tenant_id' => null,
                'company_id' => $companyId,
                'app_id' => $appId,
                'flow_id' => $flowId,
                'edge_code' => $edgeCode,
                'from_node_id' => $clientToDbId[$fromClient],
                'to_node_id' => $clientToDbId[$toClient],
                'from_port' => null,
                'to_port' => null,
                'condition_json' => null,
                'sort_no' => $edgeSort++,
                'status' => 1,
            ]);
        }

        foreach ($nodeRows as $nr) {
            $type = $nr['type'];
            $dbId = $nr['db_id'];
            $config = $nr['config'];
            if ($type === 'input') {
                $this->createInputConfig($appId, $flowId, $dbId, $config, $companyId);
            } elseif ($type === 'join') {
                $this->createJoinConfig($appId, $flowId, $dbId, $config, $edges, $nr['client_id'], $clientToDbId);
            } elseif ($type === 'aggregate') {
                $this->createAggregateConfig($appId, $flowId, $dbId, $config);
            } elseif ($type === 'filter' || $type === 'field') {
                $this->createFilterConfig($appId, $flowId, $dbId, $config);
            } elseif ($type === 'output') {
                $this->createOutputConfig($appId, $flowId, $flowCode, $dbId, $config, $companyId, $flowWasCreated);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function createInputConfig(int $appId, int $flowId, int $nodeId, array $config, ?int $companyId = null): void
    {
        $datasetCode = trim((string) ($config['dataset_code'] ?? $config['datasetCode'] ?? ''));
        if ($datasetCode === '') {
            throw ValidationException::withMessages(['nodes' => '输入节点缺少 datasetCode / dataset_code']);
        }

        $source = CompanyScope::findDataSource($appId, $datasetCode, $companyId);
        if (! $source) {
            throw ValidationException::withMessages(['nodes' => '输入节点引用的数据源不存在：' . $datasetCode]);
        }

        $object = DfDataSourceObject::query()
            ->where('data_source_id', $source->id)
            ->orderBy('id')
            ->first();
        if (!$object) {
            throw ValidationException::withMessages(['nodes' => '数据源下无可用对象（sheet）：' . $datasetCode]);
        }

        $selectFields = InputFieldSelection::forStorage($config);

        DfNodeInputConfig::query()->create([
            'tenant_id' => null,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'data_source_id' => (int) $source->id,
            'object_id' => (int) $object->id,
            'select_fields_json' => $selectFields,
            'filter_json' => null,
            'incremental_json' => null,
            'extra_json' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function createAggregateConfig(int $appId, int $flowId, int $nodeId, array $config): void
    {
        $norm = (new AggregateNodeConfigNormalizer)->normalize($config);
        $groupsDb = [];
        foreach ($norm['groups'] as $g) {
            $row = [
                'field_code' => $g['field_code'],
                'field_name' => $g['field_name'],
                'field_type' => $g['field_type'],
                'sort_order' => $g['sort_order'],
            ];
            if (! empty($g['origin_node_id'])) {
                $row['origin_node_id'] = $g['origin_node_id'];
            }
            if (! empty($g['origin_field_code'])) {
                $row['origin_field_code'] = $g['origin_field_code'];
            }
            if (! empty($g['group_mode'])) {
                $row['group_mode'] = $g['group_mode'];
            }
            $groupsDb[] = $row;
        }
        $metricsDb = [];
        foreach ($norm['metrics'] as $m) {
            $row = [
                'field_code' => $m['field_code'],
                'field_name' => $m['field_name'],
                'field_type' => $m['field_type'],
                'aggregate_func' => $m['aggregate_func'],
                'alias_code' => $m['alias_code'],
                'alias_name' => $m['alias_name'],
                'sort_order' => $m['sort_order'],
            ];
            if (! empty($m['origin_node_id'])) {
                $row['origin_node_id'] = $m['origin_node_id'];
            }
            if (! empty($m['origin_field_code'])) {
                $row['origin_field_code'] = $m['origin_field_code'];
            }
            $metricsDb[] = $row;
        }

        DfNodeAggregateConfig::query()->create([
            'tenant_id' => null,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'group_fields_json' => $groupsDb,
            'aggregate_fields_json' => $metricsDb,
            'having_json' => null,
            'extra_json' => null,
        ]);
    }

    /**
     * 清洗节点：字段启用/重命名/类型、公式列、条件筛选写入 df_node_filter_config。
     *
     * @param  array<string, mixed>  $config
     */
    private function createFilterConfig(int $appId, int $flowId, int $nodeId, array $config): void
    {
        $norm = (new CleanNodeConfigNormalizer)->normalize($config);
        $cleanPayload = [
            'selected_fields' => array_map(static function (array $f): array {
                return [
                    'field_code' => $f['field_code'],
                    'name' => $f['name'],
                    'type' => $f['type'],
                    'enabled' => $f['enabled'],
                    'source_column' => $f['source_column'],
                    'sort_order' => (int) ($f['sort_order'] ?? 0),
                ];
            }, $norm['selected_fields']),
            'formula_fields' => $norm['formula_fields'],
            'filters' => $norm['filters'],
        ];

        DfNodeFilterConfig::query()->create([
            'tenant_id' => null,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'filter_conditions_json' => $norm['filters'],
            'clean_rules_json' => $cleanPayload,
            'dedup_enabled' => false,
            'dedup_keys_json' => null,
            'extra_json' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<int, array<string, mixed>>  $edges
     * @param  array<string, int>  $clientToDbId  已创建的节点 client_id → db id（仅含本轮已插入）
     */
    private function createJoinConfig(
        int $appId,
        int $flowId,
        int $nodeId,
        array $config,
        array $edges,
        string $joinClientId,
        array $clientToDbId,
    ): void {
        $incoming = [];
        foreach ($edges as $e) {
            if ((string) ($e['to_client_id'] ?? '') === $joinClientId) {
                $incoming[] = (string) ($e['from_client_id'] ?? '');
            }
        }
        if (count($incoming) < 2) {
            throw ValidationException::withMessages(['nodes' => '关联节点需要两条入线（左右输入）']);
        }
        $leftClient = $incoming[0];
        $rightClient = $incoming[1];
        if (!isset($clientToDbId[$leftClient], $clientToDbId[$rightClient])) {
            throw ValidationException::withMessages(['nodes' => '关联节点入线来源无效']);
        }

        $joinType = $config['join_type'] ?? $config['joinType'] ?? 'inner';
        $joinType = is_string($joinType) ? strtolower(trim($joinType)) : 'inner';
        if (!in_array($joinType, ['inner', 'left', 'right', 'full'], true)) {
            $joinType = 'inner';
        }

        $condsRaw = $config['join_conditions'] ?? $config['joinConditions'] ?? [];
        $conditions = [];
        if (is_array($condsRaw)) {
            foreach ($condsRaw as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $lf = trim((string) ($row['leftField'] ?? $row['left_field'] ?? ''));
                $rf = trim((string) ($row['rightField'] ?? $row['right_field'] ?? ''));
                if ($lf !== '' && $rf !== '') {
                    $conditions[] = ['left_field' => $lf, 'right_field' => $rf];
                }
            }
        }

        $visibleRaw = $config['join_visible_fields'] ?? $config['joinVisibleFields'] ?? [];
        $visible = is_array($visibleRaw) ? array_values(array_filter(array_map('strval', $visibleRaw))) : [];

        DfNodeJoinConfig::query()->create([
            'tenant_id' => null,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'join_type' => $joinType,
            'left_node_id' => $clientToDbId[$leftClient],
            'right_node_id' => $clientToDbId[$rightClient],
            'join_conditions_json' => $conditions,
            'select_fields_json' => $visible === [] ? null : $visible,
            'post_filter_json' => null,
            'extra_json' => null,
        ]);
    }

    /**
     * 未指定输出数据集名称时：数据集_{Ymd}_{flowId}_{随机6位十六进制}
     */
    private function generateAutoDatasetName(int $flowId, int $nodeId): string
    {
        $rand = strtolower(substr(bin2hex(random_bytes(4)), 0, 6));

        return Str::limit('数据集_' . date('Ymd') . '_' . $flowId . '_' . $rand, 128, '');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function createOutputConfig(int $appId, int $flowId, string $flowCode, int $nodeId, array $config, ?int $companyId = null, bool $flowWasCreated = false): void
    {
        $explicit = trim((string) ($config['output_dataset_name'] ?? $config['outputDatasetName'] ?? ''));
        $datasetName = $explicit !== ''
            ? Str::limit($explicit, 128, '')
            : $this->generateAutoDatasetName($flowId, $nodeId);

        $clientTable = $config['target_table_name'] ?? $config['targetTableName'] ?? '';
        $clientTable = is_string($clientTable) ? trim($clientTable) : '';

        $visibleRaw = $config['output_visible_fields'] ?? $config['outputVisibleFields'] ?? [];
        $visible = is_array($visibleRaw) ? array_values(array_filter(array_map('strval', $visibleRaw))) : [];
        if ($visible !== []) {
            $upstream = $this->outputEffectiveColumnsResolver->resolveColumnLabels($appId, $flowId, $nodeId, null);
            $normalized = OutputVisibleFieldNormalizer::normalize($visible, $upstream);
            if ($normalized['status'] === 'none_matched') {
                throw ValidationException::withMessages([
                    'nodes' => [OutputVisibleFieldNormalizer::NONE_MATCHED_MESSAGE],
                ]);
            }
            $visible = $normalized['columns'];
        }

        $reserved = $this->resolveOutputTableReservation($appId, $flowId, $flowCode, $nodeId, $datasetName, $clientTable, $companyId, $flowWasCreated);
        $targetTable = $reserved['table'];
        $outputMode = $reserved['mode'];
        $registryId = $reserved['registry_id'];

        $effectiveForDdl = $visible;
        if ($visible === []) {
            $derived = $this->outputEffectiveColumnsResolver->resolveColumnLabels($appId, $flowId, $nodeId, null);
            $effectiveForDdl = $derived;
        }

        $extra = null;
        if ($visible !== []) {
            $extra = ['output_visible_fields' => $visible];
        } elseif ($effectiveForDdl !== []) {
            $extra = ['output_visible_fields' => $effectiveForDdl];
        }
        if ($effectiveForDdl !== []) {
            $columnMap = $this->columnNaming->labelToPhysicalMap($effectiveForDdl);
            if ($columnMap !== []) {
                if ($extra === null) {
                    $extra = [];
                }
                $extra['column_label_to_physical'] = $columnMap;
            }
        }

        DfNodeOutputConfig::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => $appId,
            'flow_id' => $flowId,
            'node_id' => $nodeId,
            'output_mode' => 'result_table',
            'dataset_name' => $datasetName,
            'target_table_name' => $targetTable,
            'write_mode' => 'replace',
            'partition_json' => null,
            'batch_size' => 1000,
            'extra_json' => $extra,
        ]);

        $this->pendingOutputTableProvisions[] = [
            'app_id' => $appId,
            'flow_id' => $flowId,
            'flow_code' => $flowCode,
            'node_id' => $nodeId,
            'dataset_name' => $datasetName,
            'target_table' => $targetTable,
            'columns' => $effectiveForDdl,
            'company_id' => $companyId,
            'mode' => $outputMode,
            'registry_id' => $registryId,
        ];
    }

    /**
     * @return array{table: string, mode: string, registry_id: int}
     */
    private function resolveOutputTableReservation(
        int $appId,
        int $flowId,
        string $flowCode,
        int $nodeId,
        string $datasetName,
        string $clientTable,
        ?int $companyId,
        bool $flowWasCreated = false,
    ): array {
        unset($nodeId);
        $company = (int) ($companyId ?? 0);
        if ($company < 1) {
            throw new OutputTableOwnershipException(OutputTableOwnershipGuard::REASON_COMPANY, $company, $flowId, $clientTable);
        }

        $rows = DfResultTable::query()
            ->where('company_id', $company)
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->get();
        $ready = $rows->filter(static fn ($row): bool => (int) $row->status === 1)->values();
        $creating = $rows->filter(static fn ($row): bool => (int) $row->status === 0)->values();
        if ($ready->count() > 1 || ($ready->count() === 1 && $creating->count() > 0) || ($ready->count() === 0 && $creating->count() > 0)) {
            throw ValidationException::withMessages([
                'nodes' => "\u{8f93}\u{51fa}\u{8868}\u{767b}\u{8bb0}\u{5c1a}\u{672a}\u{5b8c}\u{6210}\u{ff0c}\u{5df2}\u{6682}\u{505c}\u{5efa}\u{8868}",
            ]);
        }
        if ($ready->count() === 0 && ! $flowWasCreated) {
            return [
                'table' => OutputTableOwnershipGuard::serverTableName($company, $appId, $flowId),
                'mode' => 'paused',
                'registry_id' => 0,
            ];
        }
        if ($ready->count() === 1) {
            $registered = (string) $ready[0]->table_name;
            if ($registered === '' || strlen($registered) > 64 || ! preg_match('/^[A-Za-z0-9_]+$/', $registered)) {
                throw new OutputTableOwnershipException(OutputTableOwnershipGuard::REASON_UNSAFE_NAME, $company, $flowId, $registered);
            }
            $shared = DfResultTable::query()
                ->where('company_id', $company)
                ->where('table_name', $registered)
                ->where('flow_id', '!=', $flowId)
                ->exists();
            if ($shared) {
                throw ValidationException::withMessages([
                    'nodes' => "\u{540c}\u{4e00}\u{8f93}\u{51fa}\u{8868}\u{88ab}\u{591a}\u{4e2a}\u{6d41}\u{7a0b}\u{767b}\u{8bb0}\u{ff0c}\u{5df2}\u{62d2}\u{7edd}\u{4fdd}\u{5b58}",
                ]);
            }

            return [
                'table' => OutputTableOwnershipGuard::tableNameForSave($clientTable, $registered, $company, $appId, $flowId),
                'mode' => 'alter',
                'registry_id' => (int) $ready[0]->id,
            ];
        }

        $created = $this->outputResultTableProvisioner->insertCreatingRegistry(
            $appId,
            $flowId,
            $flowCode,
            $datasetName,
            $company,
        );

        return [
            'table' => $created['table'],
            'mode' => 'create',
            'registry_id' => $created['id'],
        ];
    }
}
