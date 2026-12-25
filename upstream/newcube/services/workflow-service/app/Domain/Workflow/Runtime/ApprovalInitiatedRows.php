<?php

namespace App\Domain\Workflow\Runtime;

/**
 * 「我发起的」列表的行拼装：把批量取回的待办与节点运行记录归到各自实例名下。
 *
 * 单独成类是为了能在不建租户库的情况下测到归属这一段——它错了不会报错，
 * 只会让 A 单据显示 B 单据的审批人。
 */
class ApprovalInitiatedRows
{
    /**
     * 各实例当前停留的节点。已结束或还没进节点的实例不参与，与只查当前节点名的口径一致。
     *
     * @param  iterable<object>  $instances  至少带 id、current_node_id
     * @return array<int, string>
     */
    public static function currentNodeIdByInstance(iterable $instances): array
    {
        $out = [];
        foreach ($instances as $row) {
            if (! ($row->current_node_id ?? null)) {
                continue;
            }
            $out[(int) $row->id] = (string) $row->current_node_id;
        }

        return $out;
    }

    /**
     * @param  iterable<object>  $tasks  至少带 instance_id、assignee_id
     * @return array<int, list<int>>
     */
    public static function assigneeIdsByInstance(iterable $tasks): array
    {
        $out = [];
        foreach ($tasks as $task) {
            $out[(int) $task->instance_id][] = (int) $task->assignee_id;
        }

        return $out;
    }

    /**
     * 节点名只认实例当前所在的那个节点；同一实例的历史节点记录会一起被取回，要丢掉。
     *
     * 名字为空时不落进结果，交给 {@see nodeNameByStatus} 兜底。
     *
     * @param  iterable<object>  $runs  至少带 instance_id、node_id、node_name
     * @param  array<int, string>  $currentNodeIdByInstance
     * @return array<int, string>
     */
    public static function nodeNamesByInstance(iterable $runs, array $currentNodeIdByInstance): array
    {
        $out = [];
        foreach ($runs as $run) {
            $instanceId = (int) $run->instance_id;
            if (($currentNodeIdByInstance[$instanceId] ?? null) !== (string) $run->node_id) {
                continue;
            }
            $name = (string) ($run->node_name ?? '');
            if ($name !== '') {
                $out[$instanceId] = $name;
            }
        }

        return $out;
    }

    /**
     * 每张表单只留最近一条审批实例，与 instance-state 按 id 倒序取第一条的口径一致。
     *
     * 撤回后重新提交会给同一张表单再起一条实例，旧的那条不能盖过新的。
     *
     * @param  iterable<object>  $instances  至少带 id、form_instance_id
     * @return array<string, object>  以 form_instance_id 为键
     */
    public static function latestByForm(iterable $instances): array
    {
        $out = [];
        foreach ($instances as $row) {
            $formId = (string) $row->form_instance_id;
            if (! isset($out[$formId]) || (int) $row->id > (int) $out[$formId]->id) {
                $out[$formId] = $row;
            }
        }

        return $out;
    }

    /**
     * 节点运行记录里没留下名字时的兜底文案。
     *
     * 仍在流转中（running/paused）的返回 null，由前端决定显示什么；
     * 已经有结局的单据则说明它为什么不再有「当前节点」。
     */
    public static function nodeNameByStatus(string $status): ?string
    {
        return match ($status) {
            'approved' => '流程结束',
            'rejected' => '已拒绝',
            'returned' => '已退回，待重新提交',
            'revoked' => '已撤回',
            default => null,
        };
    }
}
