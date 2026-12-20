<?php

namespace App\Services\Dashboard;

use App\Models\DfDataSource;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeInputConfig;

/**
 * jdy2 overlay（XJ，S08-1）：数据流用到了哪些表单。
 * 输出表不记录每一行是谁的，网关据此判断查看人能不能看这份结果。
 */
final class Jdy2FlowSourceForms
{
    /** @return list<array{system_id: int, column_id: int}>  表单来源但登记信息不全时给 0，网关按「看不到」处理 */
    public static function of(int $flowId): array
    {
        $sourceIds = DfNodeInputConfig::query()->where('flow_id', $flowId)->pluck('data_source_id')->unique()->all();
        $out = [];
        foreach (DfDataSource::query()->whereIn('id', $sourceIds)->where('source_type', 'cube_menu')->get(['id', 'config_json']) as $source) {
            $config = is_array($source->config_json) ? $source->config_json : [];
            $form = ['system_id' => (int) ($config['system_id'] ?? 0), 'column_id' => (int) ($config['column_id'] ?? 0)];
            $out[$form['system_id'].':'.$form['column_id']] = $form;
        }

        return array_values($out);
    }

    /**
     * 结果是不是全都汇总过：从每个输入到输出的每一条路，都要经过「分组」或「多表联查」（它也是先分组再合并）。
     * 有一条路没经过，就可能带出一条一条的记录，不算。没有输出、没有输入、连线成圈的也不算。
     */
    public static function allGrouped(int $flowId): bool
    {
        $types = DfFlowNode::query()->where('flow_id', $flowId)->pluck('node_type', 'id')->all();
        $from = [];
        foreach (DfFlowEdge::query()->where('flow_id', $flowId)->get(['from_node_id', 'to_node_id']) as $edge) {
            $from[(int) $edge->to_node_id][] = (int) $edge->from_node_id;
        }
        $queue = array_keys($types, 'output', true);
        $seen = [];
        $grouped = false;
        while ($queue !== []) {
            $id = (int) array_pop($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $type = $types[$id] ?? '';
            if (in_array($type, ['aggregate', 'multi_join'], true)) {
                $grouped = true;

                continue;
            }
            if ($type === 'input' || ($from[$id] ?? []) === []) {
                return false;
            }
            array_push($queue, ...$from[$id]);
        }

        return $grouped;
    }
}
