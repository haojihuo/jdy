<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（P4 审批兜底）：给 ApprovalRuntimeService 用的 trait（要用它的私有 withTenant）。
 * 管理员看「哪些单子走不动了」和处理它们。不返回表单内容：管审批流的人不一定有看数据的权限。
 */
trait StuckInstances
{
    /** @return list<array<string, mixed>> */
    public function jdy2ListStuck(int $companyId, int $systemId, int $columnId): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $columnId): array {
            $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('column_id', $columnId)
                ->where(function ($q): void {
                    $q->where('status', 'paused')
                        ->orWhere(fn ($w) => $w->where('status', 'running')->whereNull('current_node_id'));
                })
                ->orderByDesc('id')
                ->limit(self::LIST_LIMIT)
                ->get();

            $items = [];
            foreach ($rows as $row) {
                if (! $this->engine->jdy2IsStuck($conn, $systemId, $row)) {
                    continue;
                }
                $node = $this->engine->jdy2StuckCondition($row);
                $items[] = [
                    'instance_id' => (int) $row->id,
                    'initiator_id' => (int) $row->initiator_id,
                    'started_at' => $row->started_at,
                    'reason' => $node !== null ? 'no_branch' : ((string) $row->status === 'paused' ? 'no_approver' : 'legacy'),
                    'node_name' => $node !== null ? (string) ($node['name'] ?? '条件分支') : null,
                    'branches' => array_values(array_map(
                        static fn (array $b): array => ['id' => (string) ($b['id'] ?? ''), 'name' => (string) ($b['name'] ?? '')],
                        array_filter((array) ($node['branches'] ?? []), 'is_array')
                    )),
                ];
            }

            return $items;
        });
    }

    /** @return array{instance_status: string} */
    public function jdy2ResolveStuck(int $companyId, int $systemId, int $instanceId, int $actorId, string $action, string $branchId, ?string $comment): array
    {
        return $this->withTenant($companyId, $systemId, fn (string $conn): array => DB::connection($conn)->transaction(function () use ($conn, $systemId, $instanceId, $actorId, $action, $branchId, $comment): array {
            $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('id', $instanceId)->lockForUpdate()->first();
            if (! $instance) {
                throw new \InvalidArgumentException('没有找到这张单子');
            }

            return $this->engine->jdy2ResolveStuck($conn, $systemId, $instance, $actorId, $action, $branchId, $comment);
        }));
    }
}
