<?php

namespace App\Services\Flow;

use App\Models\DfFlow;
use App\Support\CompanyScope;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeJoinConfig;
use App\Models\DfNodeOutputConfig;
use App\Services\DataFactory\Executors\FilterNodeExecutor;
use Illuminate\Validation\ValidationException;

/**
 * 发布前基于已落库画布（节点/连线/节点配置）做完整性校验。
 */
final class FlowGraphPublishValidator
{
    public function __construct(
        private readonly OutputEffectiveColumnsResolver $columnsResolver,
        private readonly OutputPreviewShapeBuilder $previewShapeBuilder,
    ) {}

    public function validate(int $appId, int $flowId, ?int $companyId = null): void
    {
        $errs = $this->collectErrors($appId, $flowId, $companyId);
        if ($errs !== []) {
            throw ValidationException::withMessages(['publish' => $errs]);
        }
    }

    /**
     * @return list<string>
     */
    private function collectErrors(int $appId, int $flowId, ?int $companyId = null): array
    {
        $errors = [];
        $flow = CompanyScope::findFlow($appId, $flowId, $companyId);
        if (!$flow) {
            return ['数据流不存在或不属于当前应用'];
        }
        if (trim((string) $flow->flow_name) === '') {
            $errors[] = '数据流名称不能为空';
        }

        $nodes = DfFlowNode::query()->where('flow_id', $flowId)->where('app_id', $appId)->get();
        if ($nodes->isEmpty()) {
            return array_merge($errors, ['画布至少包含一个节点']);
        }

        $nodeIds = $nodes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $typeById = $nodes->pluck('node_type', 'id')->map(fn ($t) => (string) $t)->all();

        $inputs = $nodes->where('node_type', 'input');
        $outputs = $nodes->where('node_type', 'output');
        if ($inputs->count() < 1) {
            $errors[] = '至少需要 1 个输入节点';
        }
        if ($outputs->count() !== 1) {
            $errors[] = '必须且只能有 1 个输出节点';
        }

        $hasUnsupported = false;
        foreach ($nodes as $n) {
            $t = (string) $n->node_type;
            if (! DfFlowNode::isAllowedNodeType($t)) {
                $hasUnsupported = true;
                $errors[] = sprintf('节点「%s」类型不受支持：%s', $n->node_name, $t === '' ? '(空)' : $t);
            }
        }

        $edges = DfFlowEdge::query()->where('flow_id', $flowId)->where('app_id', $appId)->get();
        $inDeg = array_fill_keys($nodeIds, 0);
        $outDeg = array_fill_keys($nodeIds, 0);
        $adj = [];
        $rev = [];
        foreach ($nodeIds as $nid) {
            $adj[$nid] = [];
            $rev[$nid] = [];
        }
        $pairSeen = [];
        foreach ($edges as $e) {
            $from = (int) $e->from_node_id;
            $to = (int) $e->to_node_id;
            if ($from === $to) {
                $errors[] = '存在节点自环连线，请删除';

                continue;
            }
            if (!isset($inDeg[$to], $outDeg[$from])) {
                $errors[] = '连线引用了无效节点';

                continue;
            }
            $pk = $from . '>' . $to;
            if (isset($pairSeen[$pk])) {
                $errors[] = '存在重复连线：' . $from . ' → ' . $to;

                continue;
            }
            $pairSeen[$pk] = true;
            $inDeg[$to]++;
            $outDeg[$from]++;
            $adj[$from][] = $to;
            $rev[$to][] = $from;
        }

        foreach ($nodes as $n) {
            $id = (int) $n->id;
            $t = (string) $n->node_type;
            if (! DfFlowNode::isAllowedNodeType($t)) {
                continue;
            }
            if ($t === 'input' && ($inDeg[$id] ?? 0) > 0) {
                $errors[] = '输入节点只能作为连线起点（不能有入线）';
            }
            if ($t === 'output' && ($outDeg[$id] ?? 0) > 0) {
                $errors[] = '输出节点不能再连接下游';
            }
            if ($t === 'join') {
                if (($inDeg[$id] ?? 0) !== 2) {
                    $errors[] = '关联节点必须有且仅有 2 条入线';
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = '关联节点至少需要 1 条出线';
                }
                $jc = DfNodeJoinConfig::query()->where('node_id', $id)->first();
                $conds = $jc && is_array($jc->join_conditions_json) ? $jc->join_conditions_json : [];
                $ok = false;
                foreach ($conds as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $lf = trim((string) ($row['left_field'] ?? $row['leftField'] ?? ''));
                    $rf = trim((string) ($row['right_field'] ?? $row['rightField'] ?? ''));
                    if ($lf !== '' && $rf !== '') {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    $errors[] = '关联节点必须配置有效的连接字段';
                }
            }
            if ($t === 'multi_join') {
                $inc = (int) ($inDeg[$id] ?? 0);
                if ($inc < 2) {
                    $errors[] = sprintf('多表联查节点「%s」至少需要 2 条入线', $n->node_name);
                }
                if ($inc > 10) {
                    $errors[] = sprintf('多表联查节点「%s」最多允许 10 条入线', $n->node_name);
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('多表联查节点「%s」至少需要 1 条出线', $n->node_name);
                }
                if ($inc >= 2) {
                    $cfg = is_array($n->config_json) ? $n->config_json : [];
                    $mj = new MultiJoinNodeConfigNormalizer;
                    $norm = $mj->normalize($cfg, $inc);
                    foreach ($mj->validate($norm, $inc) as $msg) {
                        $errors[] = sprintf('多表联查节点「%s」%s', $n->node_name, $this->multiJoinMessage($msg));
                    }
                }
            }
            if ($t === 'union') {
                $inc = (int) ($inDeg[$id] ?? 0);
                if ($inc < 2) {
                    $errors[] = sprintf('合并节点「%s」至少需要 2 条入线', $n->node_name);
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('合并节点「%s」至少需要 1 条出线', $n->node_name);
                }
                if ($inc >= 2) {
                    $cfg = is_array($n->config_json) ? $n->config_json : [];
                    $norm = (new UnionNodeConfigNormalizer)->toNormMaps($cfg, $inc);
                    if ($norm === []) {
                        $errors[] = sprintf('合并节点「%s」须配置 result_fields + source_mappings（或旧 union_column_mappings）', $n->node_name);
                    } else {
                        foreach ($norm as $m) {
                            $okKey = trim((string) ($m['output_key'] ?? ''));
                            if ($okKey === '') {
                                $errors[] = sprintf('合并节点「%s」存在空的输出列名', $n->node_name);
                                break;
                            }
                            $bf = $m['branch_fields'] ?? [];
                            $hasAny = false;
                            foreach ($bf as $cell) {
                                if (trim((string) $cell) !== '') {
                                    $hasAny = true;
                                    break;
                                }
                            }
                            if (! $hasAny) {
                                $errors[] = sprintf('合并节点「%s」输出列「%s」至少在一个分支上须选择源字段', $n->node_name, $okKey);
                                break;
                            }
                        }
                    }
                }
            }
            if ($t === 'aggregate') {
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('分组节点「%s」至少需要 1 条出线', $n->node_name);
                }
                $ac = DfNodeAggregateConfig::query()->where('node_id', $id)->first();
                $gf = $ac && is_array($ac->group_fields_json) ? $ac->group_fields_json : [];
                $mf = $ac && is_array($ac->aggregate_fields_json) ? $ac->aggregate_fields_json : [];
                if ($gf === [] && $mf === []) {
                    $errors[] = sprintf('分组节点「%s」须配置至少一个分组字段或聚合指标', $n->node_name);
                }
                $gSeen = [];
                foreach ($gf as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $k = trim((string) ($row['field_name'] ?? $row['field_code'] ?? ''));
                    if ($k === '') {
                        continue;
                    }
                    if (isset($gSeen[$k])) {
                        $errors[] = sprintf('分组节点「%s」分组字段重复：%s', $n->node_name, $k);
                        break;
                    }
                    $gSeen[$k] = true;
                }
                $aliasSeen = [];
                $metricSigSeen = [];
                foreach ($mf as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $acode = trim((string) ($row['alias_code'] ?? ''));
                    $aname = trim((string) ($row['alias_name'] ?? ''));
                    $func = strtolower(trim((string) ($row['aggregate_func'] ?? '')));
                    $src = trim((string) ($row['field_code'] ?? $row['field_name'] ?? ''));
                    if ($func === '' || ! in_array($func, ['count', 'sum', 'avg', 'max', 'min', 'count_distinct', 'var_samp', 'stddev_samp', 'median'], true)) {
                        $errors[] = sprintf('分组节点「%s」存在无效或未填写的聚合函数', $n->node_name);
                        break;
                    }
                    if ($acode === '' || $aname === '') {
                        $errors[] = sprintf('分组节点「%s」聚合指标须填写输出别名（alias_code / alias_name）', $n->node_name);
                        break;
                    }
                    if (isset($aliasSeen[$acode])) {
                        $errors[] = sprintf('分组节点「%s」输出别名 code 重复：%s', $n->node_name, $acode);
                        break;
                    }
                    $aliasSeen[$acode] = true;
                    $sig = $src.'|'.$func;
                    if (isset($metricSigSeen[$sig])) {
                        $errors[] = sprintf('分组节点「%s」存在重复的「字段 + 聚合函数」组合', $n->node_name);
                        break;
                    }
                    $metricSigSeen[$sig] = true;
                    $ftype = strtolower((string) ($row['field_type'] ?? 'string'));
                    if (in_array($func, ['sum', 'avg', 'var_samp', 'stddev_samp', 'median'], true) && ! $this->aggregateFieldTypeIsNumeric($ftype)) {
                        $errors[] = sprintf('分组节点「%s」指标「%s」不能使用求和/平均值/方差/标准差/中位数（非数值类型）', $n->node_name, $aname);
                    }
                }
            }
            if ($t === 'filter' || $t === 'field') {
                $in = (int) ($inDeg[$id] ?? 0);
                if ($in < 1) {
                    $errors[] = sprintf('「%s」最少需要1条入线', $n->node_name);
                } elseif ($in > 1) {
                    $errors[] = sprintf('「%s」须仅有1条入线', $n->node_name);
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('「%s」最少需要1条出线', $n->node_name);
                }
                $fc = DfNodeFilterConfig::query()->where('node_id', $id)->first();
                $payload = is_array($n->config_json) ? $n->config_json : [];
                if ($fc instanceof DfNodeFilterConfig) {
                    $clean = is_array($fc->clean_rules_json) ? $fc->clean_rules_json : [];
                    $payload = array_merge($payload, $clean);
                    $fj = is_array($fc->filter_conditions_json) ? $fc->filter_conditions_json : [];
                    if ($fj !== []) {
                        $payload['filters'] = $fj;
                    }
                }
                $norm = (new CleanNodeConfigNormalizer)->normalize($payload);
                $hasEnabledField = false;
                foreach ($norm['selected_fields'] as $row) {
                    if (($row['enabled'] ?? true) && trim((string) ($row['name'] ?? '')) !== '') {
                        $hasEnabledField = true;
                        break;
                    }
                }
                $hasValidFormula = false;
                foreach ($norm['formula_fields'] as $row) {
                    $nm = trim((string) ($row['name'] ?? ''));
                    if ($nm === '') {
                        continue;
                    }
                    $kind = strtolower(trim((string) ($row['calc_kind'] ?? 'formula')));
                    if ($kind === 'rank' || $kind === 'cumulative') {
                        $src = trim((string) ($row['source_field'] ?? $row['expression'] ?? ''));
                        if ($src !== '') {
                            $hasValidFormula = true;
                            break;
                        }
                    } elseif (trim((string) ($row['expression'] ?? '')) !== '') {
                        $hasValidFormula = true;
                        break;
                    }
                }
                if (! $hasEnabledField && ! $hasValidFormula) {
                    $errors[] = sprintf('「%s」至少选择1个有效字段', $n->node_name);
                }
                $outNames = [];
                foreach ($norm['selected_fields'] as $row) {
                    if (! ($row['enabled'] ?? true)) {
                        continue;
                    }
                    $nm = trim((string) ($row['name'] ?? ''));
                    if ($nm === '') {
                        $errors[] = sprintf('「%s」已启用字段须填写输出名称', $n->node_name);
                        break;
                    }
                    if (isset($outNames[$nm])) {
                        $errors[] = sprintf('「%s」输出列名重复：%s', $n->node_name, $nm);
                        break;
                    }
                    $outNames[$nm] = true;
                }
                foreach ($norm['formula_fields'] as $row) {
                    $nm = trim((string) ($row['name'] ?? ''));
                    $ex = trim((string) ($row['expression'] ?? ''));
                    $kind = strtolower(trim((string) ($row['calc_kind'] ?? 'formula')));
                    $src = trim((string) ($row['source_field'] ?? ''));
                    if ($nm === '') {
                        $errors[] = sprintf('「%s」公式列须填写名称', $n->node_name);
                        break;
                    }
                    if ($kind === 'rank' || $kind === 'cumulative') {
                        if ($src === '' && $ex === '') {
                            $errors[] = sprintf('「%s」排名/累加列须选择引用字段', $n->node_name);
                            break;
                        }
                    } elseif ($ex === '') {
                        $errors[] = sprintf('「%s」公式列须填写名称与表达式', $n->node_name);
                        break;
                    }
                    if (isset($outNames[$nm])) {
                        $errors[] = sprintf('「%s」输出列名重复：%s', $n->node_name, $nm);
                        break;
                    }
                    $outNames[$nm] = true;
                }
                $allowedOpsUpper = ['=', '!=', '<>', '>', '>=', '<', '<=', 'LIKE', 'LEFT_LIKE', 'RIGHT_LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'];
                if ($t === 'filter') {
                    $filterMsgs = array_merge(
                        CleanFilterTree::collectValidationMessages($norm['filters']),
                        CleanFilterTree::collectInvalidOperatorMessages($norm['filters'], $allowedOpsUpper),
                    );
                    if ($filterMsgs !== []) {
                        $errors[] = sprintf('「%s」%s', $n->node_name, $filterMsgs[0]);
                    }
                }
            }
            if ($t === 'row_filter') {
                $in = (int) ($inDeg[$id] ?? 0);
                if ($in < 1) {
                    $errors[] = sprintf('筛选节点「%s」最少需要 1 条入线', $n->node_name);
                } elseif ($in > 1) {
                    $errors[] = sprintf('筛选节点「%s」须仅有 1 条入线', $n->node_name);
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('筛选节点「%s」最少需要 1 条出线', $n->node_name);
                }
                $parents = $rev[$id] ?? [];
                $cfg = is_array($n->config_json) ? $n->config_json : [];
                $logic = strtoupper(trim((string) ($cfg['row_filter_logic'] ?? $cfg['rowFilterLogic'] ?? 'AND')));
                if ($logic !== 'AND' && $logic !== 'OR') {
                    $errors[] = sprintf('筛选节点「%s」逻辑关系须为 AND 或 OR', $n->node_name);
                }
                $rawConds = $cfg['row_filter_conditions'] ?? $cfg['rowFilterConditions'] ?? [];
                if (! is_array($rawConds) || $rawConds === []) {
                    $errors[] = sprintf('筛选节点「%s」须至少配置一条有效条件', $n->node_name);
                }
                $upCols = [];
                $upLabels = [];
                if (count($parents) === 1) {
                    try {
                        $shape = $this->previewShapeBuilder->buildPreviewShapeForNode($appId, $flowId, (int) $parents[0]);
                        foreach ($shape['columns'] ?? [] as $lab) {
                            $upCols[] = (string) $lab;
                        }
                        if (is_array($shape['labels'] ?? null)) {
                            foreach ($shape['labels'] as $k => $v) {
                                $upLabels[(string) $k] = (string) $v;
                            }
                        }
                    } catch (\Throwable) {
                        $upCols = [];
                        $upLabels = [];
                    }
                }
                $allowedOps = ['=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IS NULL', 'IS NOT NULL', 'IN', 'NOT IN'];
                if (is_array($rawConds)) {
                    foreach ($rawConds as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        $fc = trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? ''));
                        $fn = trim((string) ($row['fieldName'] ?? $row['field_name'] ?? ''));
                        $op = trim((string) ($row['operator'] ?? ''));
                        if ($fc === '' || $op === '') {
                            $errors[] = sprintf('筛选节点「%s」条件须选择字段并指定运算符', $n->node_name);
                            break;
                        }
                        if (! in_array($op, $allowedOps, true)) {
                            $errors[] = sprintf('筛选节点「%s」存在不支持的运算符：%s', $n->node_name, $op);
                            break;
                        }
                        if (! FilterNodeExecutor::fieldAllowed($fc, $fn, $upCols, $upLabels)) {
                            $errors[] = sprintf('筛选节点「%s」条件字段「%s」不在上游输出列中', $n->node_name, $fn !== '' ? $fn : $fc);
                            break;
                        }
                        if ($op === 'IS NULL' || $op === 'IS NOT NULL') {
                            continue;
                        }
                        if ($op === 'IN') {
                            $rawV = $row['value'] ?? null;
                            $list = is_array($rawV)
                                ? array_values(array_filter(array_map('strval', $rawV), fn ($x) => trim($x) !== ''))
                                : array_values(array_filter(array_map('trim', preg_split('/[,，;；]/u', (string) $rawV) ?: []), fn ($x) => $x !== ''));
                            if ($list === []) {
                                $errors[] = sprintf('筛选节点「%s」「属于」条件须填写至少一个取值', $n->node_name);
                                break;
                            }

                            continue;
                        }
                        $val = $row['value'] ?? null;
                        if ($val === null || (is_string($val) && trim($val) === '')) {
                            $errors[] = sprintf('筛选节点「%s」条件「%s」须填写比较值', $n->node_name, $fc);
                            break;
                        }
                    }
                    $numericMessage = (new RowFilterInputFieldTypeResolver)->violationForNode(
                        $appId,
                        $flowId,
                        $id,
                        $cfg,
                        $companyId,
                    );
                    if ($numericMessage !== null) {
                        $errors[] = $numericMessage;
                    }
                }
            }
            if ($t === 'dedupe') {
                $in = (int) ($inDeg[$id] ?? 0);
                if ($in < 1) {
                    $errors[] = sprintf('去重节点「%s」最少需要 1 条入线', $n->node_name);
                } elseif ($in > 1) {
                    $errors[] = sprintf('去重节点「%s」须仅有 1 条入线', $n->node_name);
                }
                if (($outDeg[$id] ?? 0) < 1) {
                    $errors[] = sprintf('去重节点「%s」最少需要 1 条出线', $n->node_name);
                }
                $parents = $rev[$id] ?? [];
                $cfg = is_array($n->config_json) ? $n->config_json : [];
                $rawFields = $cfg['dedupe_fields'] ?? $cfg['dedupeFields'] ?? [];
                $hasField = false;
                if (is_array($rawFields)) {
                    foreach ($rawFields as $row) {
                        if (is_string($row) && trim($row) !== '') {
                            $hasField = true;
                            break;
                        }
                        if (is_array($row) && trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? '')) !== '') {
                            $hasField = true;
                            break;
                        }
                    }
                }
                if (! $hasField) {
                    $errors[] = sprintf('去重节点「%s」须至少选择一个去重字段', $n->node_name);
                }
                $allowed = [];
                if (count($parents) === 1) {
                    try {
                        $shape = $this->previewShapeBuilder->buildPreviewShapeForNode($appId, $flowId, (int) $parents[0]);
                        foreach ($shape['columns'] ?? [] as $lab) {
                            $allowed[(string) $lab] = true;
                        }
                    } catch (\Throwable) {
                        $allowed = [];
                    }
                }
                if (is_array($rawFields) && $allowed !== []) {
                    foreach ($rawFields as $row) {
                        $fc = is_string($row)
                            ? trim($row)
                            : (is_array($row) ? trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? '')) : '');
                        if ($fc !== '' && ! isset($allowed[$fc])) {
                            $errors[] = sprintf('去重节点「%s」字段「%s」不在上游输出列中', $n->node_name, $fc);
                            break;
                        }
                    }
                }
            }
            if ($t === 'aggregate' && ($inDeg[$id] ?? 0) !== 1) {
                $errors[] = sprintf('分组节点「%s」必须有且仅有 1 条入线', $n->node_name);
            }
        }

        $onGraph = [];
        foreach ($edges as $e) {
            $onGraph[(int) $e->from_node_id] = true;
            $onGraph[(int) $e->to_node_id] = true;
        }
        foreach ($nodes as $n) {
            $id = (int) $n->id;
            if (!isset($onGraph[$id])) {
                $errors[] = sprintf('孤立节点「%s」未参与任何连线', $n->node_name);
            }
        }

        $outputNode = $outputs->first();
        if ($outputNode) {
            $oid = (int) $outputNode->id;
            if (($inDeg[$oid] ?? 0) < 1) {
                $errors[] = '输出节点必须有上游连线';
            }
            $visited = $this->reverseReachable($oid, $rev);
            foreach ($nodeIds as $nid) {
                if (!isset($visited[$nid])) {
                    $errors[] = '存在无法从输出节点沿连线回溯到的节点（图不连通）';
                    break;
                }
            }
            if ($this->graphHasDirectedCycle($adj, $nodeIds)) {
                $errors[] = '画布存在环形依赖，无法发布';
            }

            $oc = DfNodeOutputConfig::query()->where('node_id', $oid)->where('flow_id', $flowId)->first();
            if (!$oc) {
                $errors[] = '输出节点缺少配置，请先保存画布';
            } elseif (! $hasUnsupported) {
                $ds = trim((string) $oc->dataset_name);
                if ($ds === '') {
                    $errors[] = '输出节点必须配置输出数据集名称';
                }
                $extra = is_array($oc->extra_json) ? $oc->extra_json : [];
                $vis = isset($extra['output_visible_fields']) && is_array($extra['output_visible_fields'])
                    ? array_values(array_map('strval', $extra['output_visible_fields']))
                    : null;
                try {
                    $cols = $this->columnsResolver->resolveColumnLabels($appId, $flowId, $oid, $vis);
                } catch (\Throwable) {
                    $cols = [];
                }
                if ($cols === [] && $vis !== null && $vis !== []) {
                    try {
                        $full = $this->columnsResolver->resolveColumnLabels($appId, $flowId, $oid, null);
                        $visSet = array_fill_keys($vis, true);
                        $cols = array_values(array_filter($full, fn ($c) => isset($visSet[(string) $c])));
                    } catch (\Throwable) {
                        $cols = [];
                    }
                }
                if ($cols === []) {
                    $errors[] = '输出字段无法从上游推导，请检查输入/关联/合并/分组/清洗/筛选与输出可见列';
                } else {
                    if (count(array_unique($cols)) < count($cols)) {
                        $errors[] = '输出字段存在重复列名';
                    }
                    foreach ($cols as $label) {
                        $s = trim((string) $label);
                        if ($s === '') {
                            $errors[] = '输出字段名不能为空';

                            continue;
                        }
                        if (strlen($s) > 128) {
                            $errors[] = '输出字段名超过 128 字符：' . $s;
                        }
                    }
                }
            }
        }

        foreach ($nodes as $n) {
            if ($n->node_type !== 'input') {
                continue;
            }
            $cfg = is_array($n->config_json) ? $n->config_json : [];
            $code = trim((string) ($cfg['dataset_code'] ?? $cfg['datasetCode'] ?? ''));
            if ($code === '') {
                $errors[] = sprintf('输入节点「%s」必须选择数据源', $n->node_name);
            }
        }

        foreach ($this->collectFormulaReferenceErrors($appId, $flowId, $companyId) as $formulaError) {
            $errors[] = (string) ($formulaError['message'] ?? '');
        }

        return array_values(array_unique(array_filter($errors, static fn ($message) => $message !== '')));
    }

    /**
     * Draft save keeps the formula text and returns these errors. Publish refuses them.
     * Runtime builders check again and do not trust this result.
     *
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    public function collectFormulaReferenceErrors(int $appId, int $flowId, ?int $companyId = null): array
    {
        $errors = [];
        $nodes = DfFlowNode::query()->where('flow_id', $flowId)->where('app_id', $appId)->get();
        $edges = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('app_id', $appId)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        $incoming = [];
        foreach ($edges as $edge) {
            $incoming[(int) $edge->to_node_id][] = (int) $edge->from_node_id;
        }
        $checker = new CleanFormulaReferenceValidator;
        foreach ($nodes as $node) {
            $type = (string) $node->node_type;
            $nodeId = (int) $node->id;
            $parents = $incoming[$nodeId] ?? [];
            if ($type === 'filter' || $type === 'field') {
                $errors = array_merge($errors, $this->formulaErrorsForCleanNode($appId, $flowId, $node, $parents, $checker));
            }
            if ($type === 'multi_join' && count($parents) >= 2) {
                $errors = array_merge($errors, $this->formulaErrorsForMultiJoinNode($appId, $flowId, $node, $parents, $checker));
            }
        }

        $seen = [];
        $unique = [];
        foreach ($errors as $error) {
            $message = (string) ($error['message'] ?? '');
            if ($message === '' || isset($seen[$message])) {
                continue;
            }
            $seen[$message] = true;
            $unique[] = $error;
        }

        return $unique;
    }

    /**
     * @param  list<int>  $parents
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    private function formulaErrorsForCleanNode(int $appId, int $flowId, DfFlowNode $node, array $parents, CleanFormulaReferenceValidator $checker): array
    {
        $payload = is_array($node->config_json) ? $node->config_json : [];
        $stored = DfNodeFilterConfig::query()->where('node_id', $node->id)->first();
        if ($stored instanceof DfNodeFilterConfig) {
            $clean = is_array($stored->clean_rules_json) ? $stored->clean_rules_json : [];
            $payload = array_merge($payload, $clean);
            $filters = is_array($stored->filter_conditions_json) ? $stored->filter_conditions_json : [];
            if ($filters !== []) {
                $payload['filters'] = $filters;
            }
        }
        $columns = [];
        $labels = [];
        if (count($parents) === 1) {
            try {
                $shape = $this->previewShapeBuilder->buildPreviewShapeForNode($appId, $flowId, (int) $parents[0]);
                $columns = is_array($shape['columns'] ?? null) ? $shape['columns'] : [];
                $labels = is_array($shape['labels'] ?? null) ? $shape['labels'] : [];
            } catch (FormulaReferenceException $e) {
                return $e->errors !== [] ? $e->errors : [[
                    'node_id' => (string) $node->id,
                    'node_name' => (string) $node->node_name,
                    'formula_field' => '',
                    'invalid_field' => '',
                    'message' => $e->getMessage(),
                ]];
            } catch (\Throwable) {
                $columns = [];
                $labels = [];
            }
        }

        return $checker->collectForCleanConfig($payload, $columns, $labels, (string) $node->node_name, (string) $node->id);
    }

    /**
     * @param  list<int>  $parents
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    private function formulaErrorsForMultiJoinNode(int $appId, int $flowId, DfFlowNode $node, array $parents, CleanFormulaReferenceValidator $checker): array
    {
        $branchColumns = [];
        foreach ($parents as $parentId) {
            try {
                $shape = $this->previewShapeBuilder->buildPreviewShapeForNode($appId, $flowId, (int) $parentId);
                $branchColumns[] = is_array($shape['columns'] ?? null) ? $shape['columns'] : [];
            } catch (FormulaReferenceException $e) {
                return $e->errors !== [] ? $e->errors : [[
                    'node_id' => (string) $node->id,
                    'node_name' => (string) $node->node_name,
                    'formula_field' => '',
                    'invalid_field' => '',
                    'message' => $e->getMessage(),
                ]];
            } catch (\Throwable) {
                $branchColumns[] = [];
            }
        }
        $config = is_array($node->config_json) ? $node->config_json : [];

        return $checker->collectForMultiJoinConfig($config, $branchColumns, (string) $node->node_name, (string) $node->id);
    }

    /**
     * 将 {@see MultiJoinNodeConfigNormalizer::validate} 返回的「错误码|参数」翻译为中文提示；
     * 码表须与前端 utils/multiJoinNodeConfig.ts 保持一致。
     */
    private function multiJoinMessage(string $raw): string
    {
        $parts = explode('|', $raw);
        $code = $parts[0];
        $arg = $parts[1] ?? '';

        return match ($code) {
            'MJ_MIN_IN' => sprintf('至少需要 %s 条入线', $arg),
            'MJ_MAX_IN' => sprintf('最多允许 %s 条入线', $arg),
            'MJ_DIM_NO_NAME' => '存在未填写输出编码的维度行',
            'MJ_DIM_DUP' => sprintf('维度输出编码重复：%s', $arg),
            'MJ_DIM_NO_FIELD' => sprintf('维度「%s」至少选择 1 个来源字段', $arg),
            'MJ_NEED_DIM' => '请至少配置 1 个统一维度',
            'MJ_MEASURE_NO_FIELD' => '指标须选择来源字段',
            'MJ_MEASURE_NO_OUT' => '指标须填写输出字段名',
            'MJ_MEASURE_NO_EXPR' => '指标须填写公式',
            'MJ_OUT_DUP' => sprintf('输出字段重名：%s', $arg),
            'MJ_MEASURE_BAD_BRANCH' => sprintf('指标「%s」的来源表无效', $arg),
            'MJ_MEASURE_FIELD_MISSING' => sprintf('指标「%s」的字段不在来源表中', $arg),
            'MJ_MEASURE_NO_DIM' => sprintf('指标「%s」所在输入表未映射任何维度，无法聚合', $arg),
            'MJ_MEASURE_BAD_EXPR' => sprintf('指标「%s」的公式无法解析', $arg),
            'MJ_MEASURE_BAD_TABLE' => sprintf('指标公式引用了未知来源表「%s」', $arg),
            default => $raw,
        };
    }

    private function aggregateFieldTypeIsNumeric(string $fieldType): bool
    {
        $t = strtolower(trim($fieldType));

        return in_array($t, ['int', 'integer', 'bigint', 'decimal', 'float', 'double', 'number', 'numeric'], true);
    }

    /**
     * @param  array<int, list<int>>  $rev  to -> list of from
     * @return array<int, true>
     */
    private function reverseReachable(int $outputId, array $rev): array
    {
        $seen = [$outputId => true];
        $q = [$outputId];
        while ($q !== []) {
            $u = array_shift($q);
            foreach ($rev[$u] ?? [] as $p) {
                if (!isset($seen[$p])) {
                    $seen[$p] = true;
                    $q[] = $p;
                }
            }
        }

        return $seen;
    }

    /**
     * @param  array<int, list<int>>  $adj
     * @param  list<int>  $nodeIds
     */
    private function graphHasDirectedCycle(array $adj, array $nodeIds): bool
    {
        $state = array_fill_keys($nodeIds, 0);
        foreach ($nodeIds as $nid) {
            if ($state[$nid] === 0 && $this->dfsCycle($adj, $state, $nid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, list<int>>  $adj
     * @param  array<int, int>  $state
     */
    private function dfsCycle(array $adj, array &$state, int $u): bool
    {
        $state[$u] = 1;
        foreach ($adj[$u] ?? [] as $v) {
            if (($state[$v] ?? 0) === 1) {
                return true;
            }
            if (($state[$v] ?? 0) === 0 && $this->dfsCycle($adj, $state, $v)) {
                return true;
            }
        }
        $state[$u] = 2;

        return false;
    }

}
