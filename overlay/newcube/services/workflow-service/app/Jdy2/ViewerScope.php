<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalFormValues;
use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay（S06-2 / S06-8 / S06-9）：ApprovalRuntimeService 的补充方法，由 patches.d/99z-xb-forms.mjs 挂进去。
 *
 *   - 待办 / 已办 / 抄送列表按每条任务所在的节点剪掉隐藏字段和隐藏的子表列，和详情同一套算法、同一个口径：
 *     发起人看自己提交的数据不剪；
 *   - 按表单编号查审批状态时，带上「这条是不是我参与的」，网关据此决定给不给看；
 *   - 审批动作的事务遇到数据库死锁自动重试。
 */
trait ViewerScope
{
    /** @return array<string, mixed> 这个人在这条任务上能看到的表单数据 */
    private function jdy2TaskFormData(object $row, int $viewerId): array
    {
        $formData = json_decode((string) ($row->form_data ?? ''), true);
        if (! is_array($formData) || $formData === []) {
            return [];
        }
        if ((int) ($row->initiator_id ?? 0) === $viewerId) {
            return $formData;
        }
        $snapshot = json_decode((string) ($row->flow_snapshot ?? ''), true);
        if (! is_array($snapshot)) {
            // 流程快照坏了就算不出该藏什么，宁可不给
            return [];
        }

        return $this->fieldVisibility->strip(
            $formData,
            $this->fieldVisibility->hiddenFieldIds($snapshot, [['id' => (int) $row->id, 'node_id' => (string) $row->node_id]]),
            ApprovalFormValues::codesFromJson((string) ($row->field_map ?? ''))
        );
    }

    /**
     * 给「按表单编号查状态」的结果补上栏目、发起人、查看人是否参与。只给网关用，网关判断完会去掉。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function jdy2WithViewer(string $conn, int $systemId, array $items, int $viewerId): array
    {
        if ($items === [] || $viewerId <= 0) {
            return $items;
        }
        $ids = array_map(static fn (array $i): int => (int) $i['instance_id'], $items);
        $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
            ->whereIn('id', $ids)->get(['id', 'column_id', 'initiator_id'])->keyBy('id');
        $mine = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->whereIn('instance_id', $ids)->where('assignee_id', $viewerId)->where('status', '!=', 'queued')
            ->distinct()->pluck('instance_id')->map(static fn ($v): int => (int) $v)->all();
        foreach ($items as $k => $item) {
            $row = $rows->get((int) $item['instance_id']);
            $initiator = (int) ($row->initiator_id ?? 0);
            $items[$k]['viewer'] = [
                'column_id' => (int) ($row->column_id ?? 0),
                'initiator_id' => $initiator,
                'participant' => $initiator === $viewerId || in_array((int) $item['instance_id'], $mine, true),
            ];
        }

        return $items;
    }

    /** 同意和撤回锁的先后次序不同，碰在一起会死锁；数据库已经整个回滚，重来一遍即可 */
    private function jdy2Transaction(string $conn, \Closure $fn): mixed
    {
        return DB::connection($conn)->transaction($fn, 5);
    }
}
