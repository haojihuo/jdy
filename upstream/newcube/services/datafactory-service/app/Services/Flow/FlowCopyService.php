<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Support\CompanyScope;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeJoinConfig;
use App\Models\DfNodeOutputConfig;
use App\Services\Audit\DataFactoryAuditLogger;
use App\Services\Plan\DataFactoryCardQuotaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 复制数据流：新 flow + 全量节点/连线/节点配置，重映射 client_id（node_code/edge_code）与 DB 节点外键；
 * 不复制 df_result_tables、运行记录；发布状态回到未发布，输出物理表名清空以待重新发布生成。
 * 名称：可传入自定义标题；未传或空白时使用「源名称 + _副本」（截断至 128 字符）。
 */
final class FlowCopyService
{
    private const NAME_SUFFIX = '_副本';

    public function __construct(
        private readonly DataFactoryAuditLogger $auditLogger,
        private readonly DataFactoryCardQuotaService $cardQuotas,
    ) {}

    /**
     * @throws ModelNotFoundException
     */
    public function copy(int $appId, int $sourceFlowId, int $userId, ?string $flowName = null, ?string $requestIp = null, ?int $companyId = null): DfFlow
    {
        return DB::transaction(function () use ($appId, $sourceFlowId, $userId, $flowName, $requestIp, $companyId): DfFlow {
            $srcQ = DfFlow::query()
                ->where('id', $sourceFlowId)
                ->where('app_id', $appId);
            CompanyScope::applyCompany($srcQ, $companyId);
            $src = $srcQ->lockForUpdate()->first();
            if (! $src) {
                throw (new ModelNotFoundException)->setModel(DfFlow::class, [$sourceFlowId]);
            }

            $oldNodes = DfFlowNode::query()
                ->where('flow_id', $sourceFlowId)
                ->where('app_id', $appId)
                ->orderBy('sort_no')
                ->orderBy('id')
                ->get();

            if ($oldNodes->isEmpty()) {
                throw ValidationException::withMessages(['flow_id' => '源数据流没有节点，无法复制']);
            }

            $quotaCompanyId = $companyId;
            if ($quotaCompanyId === null || $quotaCompanyId <= 0) {
                $fromSrc = (int) ($src->company_id ?? 0);
                $quotaCompanyId = $fromSrc > 0 ? $fromSrc : null;
            }
            $this->cardQuotas->assertCanCreateCard($quotaCompanyId);

            /** @var array<string, string> $oldClientIdToNew */
            $oldClientIdToNew = [];
            foreach ($oldNodes as $n) {
                $old = (string) $n->node_code;
                $oldClientIdToNew[$old] = $this->generateUniqueNodeCode($oldClientIdToNew);
            }

            $newFlowCode = $this->generateUniqueFlowCode($appId, $companyId);
            $newFlowName = $this->resolveCopyFlowName((string) $src->flow_name, $flowName);

            $newFlow = new DfFlow;
            $newFlow->app_id = $appId;
            $newFlow->company_id = $companyId ?? $src->company_id;
            $newFlow->tenant_id = $src->tenant_id;
            $newFlow->flow_code = $newFlowCode;
            $newFlow->flow_name = $newFlowName;
            $newFlow->flow_type = (string) ($src->flow_type ?: 'etl');
            $newFlow->status = 1;
            $newFlow->canvas_json = $this->remapClientIdsInMixed($src->canvas_json, $oldClientIdToNew);
            $newFlow->description = $src->description;
            $newFlow->publish_status = 0;
            $newFlow->publish_version = 0;
            $newFlow->published_at = null;
            $newFlow->last_run_time = null;
            $newFlow->last_run_status = null;
            $newFlow->created_by = $userId > 0 ? $userId : null;
            $newFlow->updated_by = $userId > 0 ? $userId : null;
            $newFlow->save();

            $newFlowId = (int) $newFlow->id;

            /** @var array<int, int> $oldNodeDbIdToNew */
            $oldNodeDbIdToNew = [];
            $sort = 0;
            foreach ($oldNodes as $n) {
                $oldCode = (string) $n->node_code;
                $newCode = $oldClientIdToNew[$oldCode];
                $cfg = is_array($n->config_json) ? $n->config_json : [];
                $cfg = $this->remapClientIdsInMixed($cfg, $oldClientIdToNew);
                // 输出节点 config_json 常残留 target_table_name；侧表已清空时若仍带回前端，保存会撞 uk_df_result_tables_table_name
                if (($n->node_type ?? '') === 'output') {
                    $cfg = $this->stripCopiedOutputPhysicalBinding($cfg);
                }

                $row = DfFlowNode::query()->create([
                    'tenant_id' => $n->tenant_id,
                    'company_id' => $companyId ?? $src->company_id,
                    'app_id' => $appId,
                    'flow_id' => $newFlowId,
                    'node_code' => Str::limit($newCode, 64, ''),
                    'node_name' => (string) $n->node_name,
                    'node_type' => (string) $n->node_type,
                    'pos_x' => $n->pos_x,
                    'pos_y' => $n->pos_y,
                    'config_json' => $cfg,
                    'sort_no' => $sort++,
                    'status' => (int) ($n->status ?? 1),
                    'created_by' => $userId > 0 ? $userId : null,
                    'updated_by' => $userId > 0 ? $userId : null,
                ]);
                $oldNodeDbIdToNew[(int) $n->id] = (int) $row->id;
            }

            $oldEdges = DfFlowEdge::query()
                ->where('flow_id', $sourceFlowId)
                ->where('app_id', $appId)
                ->orderBy('sort_no')
                ->orderBy('id')
                ->get();

            $edgeSort = 0;
            foreach ($oldEdges as $e) {
                $fromOld = (int) $e->from_node_id;
                $toOld = (int) $e->to_node_id;
                if (! isset($oldNodeDbIdToNew[$fromOld], $oldNodeDbIdToNew[$toOld])) {
                    continue;
                }
                $newEdgeCode = $this->generateUniqueEdgeCode($newFlowId, $edgeSort);
                DfFlowEdge::query()->create([
                    'tenant_id' => $e->tenant_id,
                    'app_id' => $appId,
                    'flow_id' => $newFlowId,
                    'edge_code' => $newEdgeCode,
                    'from_node_id' => $oldNodeDbIdToNew[$fromOld],
                    'to_node_id' => $oldNodeDbIdToNew[$toOld],
                    'from_port' => $e->from_port,
                    'to_port' => $e->to_port,
                    'condition_json' => $this->remapClientIdsInMixed($e->condition_json, $oldClientIdToNew),
                    'sort_no' => $edgeSort++,
                    'status' => (int) ($e->status ?? 1),
                    'created_by' => $userId > 0 ? $userId : null,
                    'updated_by' => $userId > 0 ? $userId : null,
                ]);
            }

            $this->copyNodeSideTables(
                $appId,
                $sourceFlowId,
                $newFlowId,
                $oldNodes,
                $oldNodeDbIdToNew,
                $oldClientIdToNew,
                $userId,
            );

            $operatorId = $userId > 0 ? $userId : null;
            $this->auditLogger->log(
                $appId,
                'flow.copy',
                'flow',
                $newFlowId,
                $src->tenant_id !== null ? (int) $src->tenant_id : null,
                $operatorId,
                $requestIp,
                [
                    'source_flow_id' => $sourceFlowId,
                    'source_flow_name' => (string) $src->flow_name,
                    'source_flow_code' => (string) $src->flow_code,
                    'flow_name' => $newFlowName,
                    'flow_code' => $newFlowCode,
                ],
            );

            return DfFlow::query()->where('id', $newFlowId)->where('app_id', $appId)->firstOrFail();
        });
    }

    /**
     * @param  Collection<int, DfFlowNode>  $oldNodes
     * @param  array<int, int>  $oldNodeDbIdToNew
     * @param  array<string, string>  $oldClientIdToNew
     */
    private function copyNodeSideTables(
        int $appId,
        int $sourceFlowId,
        int $newFlowId,
        $oldNodes,
        array $oldNodeDbIdToNew,
        array $oldClientIdToNew,
        int $userId,
    ): void {
        foreach ($oldNodes as $n) {
            $oldNodeId = (int) $n->id;
            $newNodeId = $oldNodeDbIdToNew[$oldNodeId] ?? null;
            if ($newNodeId === null) {
                continue;
            }
            $type = (string) $n->node_type;

            if ($type === 'input') {
                $ic = DfNodeInputConfig::query()->where('node_id', $oldNodeId)->first();
                if ($ic) {
                    DfNodeInputConfig::query()->create([
                        'tenant_id' => $ic->tenant_id,
                        'app_id' => $appId,
                        'flow_id' => $newFlowId,
                        'node_id' => $newNodeId,
                        'data_source_id' => (int) $ic->data_source_id,
                        'object_id' => (int) $ic->object_id,
                        'select_fields_json' => $ic->select_fields_json,
                        'filter_json' => $ic->filter_json,
                        'incremental_json' => $ic->incremental_json,
                        'extra_json' => $this->remapClientIdsInMixed($ic->extra_json, $oldClientIdToNew),
                        'created_by' => $userId > 0 ? $userId : null,
                        'updated_by' => $userId > 0 ? $userId : null,
                    ]);
                }
            }

            if ($type === 'join') {
                $jc = DfNodeJoinConfig::query()->where('node_id', $oldNodeId)->first();
                if ($jc) {
                    $leftOld = (int) $jc->left_node_id;
                    $rightOld = (int) $jc->right_node_id;
                    $leftNew = $oldNodeDbIdToNew[$leftOld] ?? null;
                    $rightNew = $oldNodeDbIdToNew[$rightOld] ?? null;
                    if ($leftNew !== null && $rightNew !== null) {
                        DfNodeJoinConfig::query()->create([
                            'tenant_id' => $jc->tenant_id,
                            'app_id' => $appId,
                            'flow_id' => $newFlowId,
                            'node_id' => $newNodeId,
                            'join_type' => (string) $jc->join_type,
                            'left_node_id' => $leftNew,
                            'right_node_id' => $rightNew,
                            'join_conditions_json' => $this->remapClientIdsInMixed($jc->join_conditions_json, $oldClientIdToNew),
                            'select_fields_json' => $this->remapClientIdsInMixed($jc->select_fields_json, $oldClientIdToNew),
                            'post_filter_json' => $this->remapClientIdsInMixed($jc->post_filter_json, $oldClientIdToNew),
                            'extra_json' => $this->remapClientIdsInMixed($jc->extra_json, $oldClientIdToNew),
                            'created_by' => $userId > 0 ? $userId : null,
                            'updated_by' => $userId > 0 ? $userId : null,
                        ]);
                    }
                }
            }

            if ($type === 'aggregate') {
                $ag = DfNodeAggregateConfig::query()->where('node_id', $oldNodeId)->first();
                if ($ag) {
                    DfNodeAggregateConfig::query()->create([
                        'tenant_id' => $ag->tenant_id,
                        'app_id' => $appId,
                        'flow_id' => $newFlowId,
                        'node_id' => $newNodeId,
                        'group_fields_json' => $this->remapAggregateFieldsJson($ag->group_fields_json, $oldClientIdToNew),
                        'aggregate_fields_json' => $this->remapAggregateFieldsJson($ag->aggregate_fields_json, $oldClientIdToNew),
                        'having_json' => $this->remapClientIdsInMixed($ag->having_json, $oldClientIdToNew),
                        'extra_json' => $this->remapClientIdsInMixed($ag->extra_json, $oldClientIdToNew),
                        'created_by' => $userId > 0 ? $userId : null,
                        'updated_by' => $userId > 0 ? $userId : null,
                    ]);
                }
            }

            if ($type === 'filter') {
                $fc = DfNodeFilterConfig::query()->where('node_id', $oldNodeId)->first();
                if ($fc) {
                    DfNodeFilterConfig::query()->create([
                        'tenant_id' => $fc->tenant_id,
                        'app_id' => $appId,
                        'flow_id' => $newFlowId,
                        'node_id' => $newNodeId,
                        'filter_conditions_json' => $this->remapClientIdsInMixed($fc->filter_conditions_json, $oldClientIdToNew),
                        'clean_rules_json' => $this->remapClientIdsInMixed($fc->clean_rules_json, $oldClientIdToNew),
                        'dedup_enabled' => (bool) $fc->dedup_enabled,
                        'dedup_keys_json' => $this->remapClientIdsInMixed($fc->dedup_keys_json, $oldClientIdToNew),
                        'extra_json' => $this->remapClientIdsInMixed($fc->extra_json, $oldClientIdToNew),
                        'created_by' => $userId > 0 ? $userId : null,
                        'updated_by' => $userId > 0 ? $userId : null,
                    ]);
                }
            }

            if ($type === 'output') {
                $oc = DfNodeOutputConfig::query()->where('node_id', $oldNodeId)->first();
                if ($oc) {
                    $extra = is_array($oc->extra_json) ? $oc->extra_json : null;
                    if (is_array($extra)) {
                        unset($extra['column_label_to_physical']);
                    }
                    $extra = $this->remapClientIdsInMixed($extra, $oldClientIdToNew);

                    DfNodeOutputConfig::query()->create([
                        'tenant_id' => $oc->tenant_id,
                        'app_id' => $appId,
                        'flow_id' => $newFlowId,
                        'node_id' => $newNodeId,
                        'output_mode' => (string) ($oc->output_mode ?: 'result_table'),
                        'dataset_name' => (string) $oc->dataset_name,
                        'target_table_name' => null,
                        'write_mode' => (string) ($oc->write_mode ?: 'replace'),
                        'partition_json' => $oc->partition_json,
                        'batch_size' => (int) ($oc->batch_size ?? 1000),
                        'extra_json' => $extra,
                        'created_by' => $userId > 0 ? $userId : null,
                        'updated_by' => $userId > 0 ? $userId : null,
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $map
     */
    /**
     * 复制输出节点时清除物理表名等物化产物，避免新流保存时复用全局唯一的 table_name。
     *
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    private function stripCopiedOutputPhysicalBinding(array $cfg): array
    {
        unset(
            $cfg['target_table_name'],
            $cfg['targetTableName'],
            $cfg['output_table_name'],
            $cfg['outputTableName'],
            $cfg['column_label_to_physical'],
            $cfg['columnLabelToPhysical'],
        );

        return $cfg;
    }

    private function remapAggregateFieldsJson(mixed $json, array $map): mixed
    {
        if (! is_array($json)) {
            return $json;
        }
        $out = [];
        foreach ($json as $row) {
            if (! is_array($row)) {
                $out[] = $row;

                continue;
            }
            $r = $row;
            foreach (['origin_node_id', 'originNodeId'] as $k) {
                if (! isset($r[$k])) {
                    continue;
                }
                $v = $r[$k];
                if (is_string($v) && isset($map[$v])) {
                    $r[$k] = $map[$v];
                }
            }
            $out[] = $r;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $oldToNewClientId
     */
    private function remapClientIdsInMixed(mixed $data, array $oldToNewClientId): mixed
    {
        if ($data === null) {
            return null;
        }
        if (is_string($data)) {
            return $oldToNewClientId[$data] ?? $data;
        }
        if (! is_array($data)) {
            return $data;
        }
        $isList = array_is_list($data);
        $out = [];
        foreach ($data as $k => $v) {
            $nk = $k;
            if (is_string($k) && isset($oldToNewClientId[$k])) {
                $nk = $oldToNewClientId[$k];
            }
            $nv = $this->remapClientIdsInMixed($v, $oldToNewClientId);
            if ($isList) {
                $out[] = $nv;
            } else {
                $out[$nk] = $nv;
            }
        }

        return $out;
    }

    /**
     * 解析复制后的数据流名称：优先使用前端指定标题（去空白、限长）；空则回退为「原名 + _副本」。
     */
    private function resolveCopyFlowName(string $original, ?string $requested): string
    {
        $trim = $requested !== null ? trim($requested) : '';
        if ($trim === '') {
            return $this->buildCopyFlowName($original);
        }

        return Str::limit($trim, 128, '');
    }

    private function buildCopyFlowName(string $original): string
    {
        $suffix = self::NAME_SUFFIX;
        $maxBase = 128 - mb_strlen($suffix, 'UTF-8');
        if ($maxBase < 1) {
            return mb_substr($suffix, 0, 128, 'UTF-8');
        }
        $base = $original;
        if (mb_strlen($base, 'UTF-8') > $maxBase) {
            $base = mb_substr($base, 0, $maxBase, 'UTF-8');
        }

        return $base.$suffix;
    }

    /**
     * @param  array<string, string>  $alreadyChosen  old_code => new_code（本批已分配的新编码，需全局唯一于本次映射值集合）
     */
    private function generateUniqueNodeCode(array $alreadyChosen): string
    {
        $existingValues = array_flip(array_values($alreadyChosen));

        for ($i = 0; $i < 30; $i++) {
            $c = 'n_'.Str::lower(Str::random(20));
            $c = Str::limit($c, 64, '');
            if (! isset($existingValues[$c])) {
                return $c;
            }
        }

        return Str::limit('n_'.Str::lower(uniqid('', true)), 64, '');
    }

    private function generateUniqueFlowCode(int $appId, ?int $companyId = null): string
    {
        for ($i = 0; $i < 8; $i++) {
            $code = 'flow_'.Str::lower(Str::random(12));
            $code = Str::limit($code, 64, '');
            $q = DfFlow::query()->where('app_id', $appId)->where('flow_code', $code);
            CompanyScope::applyCompany($q, $companyId);
            if (! $q->exists()) {
                return $code;
            }
        }

        return Str::limit('flow_'.Str::lower(uniqid('', true)), 64, '');
    }

    private function generateUniqueEdgeCode(int $newFlowId, int $sort): string
    {
        $base = 'e_'.$newFlowId.'_'.$sort.'_';
        $rand = Str::lower(Str::random(12));

        return Str::limit($base.$rand, 64, '');
    }
}
