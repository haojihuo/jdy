<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\FlowTreeNavigator;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）：给 ApprovalRuntimeService 用的 trait（要用它的私有 withTenant 等）。
 *
 *   - jdy2RemindInstance：发起人手动提醒（POST /approval-runtime/instances/{id}/remind）
 *   - jdy2SweepCompany：命令 jdy2:flow-deadlines 按公司扫限时节点
 *   - jdy2DecorateTasks：待办列表每行补 node_kind（审批 / 告知确认 / 下发办理）、催办次数和最后催办时间
 */
trait FlowKindRuntime
{
    /** @return array{reminded: list<int>, node_id: ?string} */
    public function jdy2RemindInstance(int $companyId, int $systemId, int $instanceId, int $actorId): array
    {
        return $this->withTenant($companyId, $systemId, fn (string $conn): array => DB::connection($conn)->transaction(function () use ($conn, $systemId, $instanceId, $actorId): array {
            $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('id', $instanceId)->lockForUpdate()->first();
            if (! $instance) {
                throw new \InvalidArgumentException('没有找到这张单子');
            }

            return $this->engine->jdy2Remind($conn, $systemId, $instance, $actorId);
        }));
    }

    /**
     * @return array{systems: int, checked: int, reminded: int, auto_passed: int, escalated: int}
     */
    public function jdy2SweepCompany(int $companyId): array
    {
        $total = ['systems' => 0, 'checked' => 0, 'due' => 0, 'reminded' => 0, 'auto_passed' => 0, 'escalated' => 0];
        if (\App\Release\CompanyFrozen::why($companyId) !== null) { // jdy2-freeze: sweep —— 停用期间不催办、不自动通过、不升级
            return $total;
        }
        $frozen = \App\Release\CompanyFrozen::periods($companyId);

        $this->connections->configureMysql($companyId);
        try {
            $systemIds = $this->discoverApprovalSystemIds(TenantConnectionManager::MYSQL_CONNECTION, $companyId);
            $systemIds = \App\Support\Jdy2\SystemState::open(TenantConnectionManager::MYSQL_CONNECTION, $systemIds); // jdy2-close: sweep
        } finally {
            DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        }

        foreach ($systemIds as $systemId) {
            try {
                $stats = $this->withTenant($companyId, $systemId, fn (string $conn): array => $this->engine->jdy2SweepDeadlines($conn, $systemId, null, $frozen));
            } catch (\Throwable $e) {
                // 一个应用出错（比如应用已删）不影响别的应用
                report($e);

                continue;
            }
            $total['systems']++;
            foreach (['checked', 'due', 'reminded', 'auto_passed', 'escalated'] as $k) {
                $total[$k] += $stats[$k];
            }
        }

        return $total;
    }

    /**
     * 待办列表的每一行补三项：node_kind、jdy2_remind_count、jdy2_reminded_at。
     *
     * 按 system_id 分组，每个应用一次查实例快照、一次查催办流水；出错就原样返回，不影响列表。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function jdy2DecorateTasks(int $companyId, array $items): array
    {
        if ($companyId <= 0 || $items === [] || ! config('tenant.enabled')) {
            return $items;
        }

        $bySystem = [];
        foreach ($items as $i => $item) {
            if (is_array($item) && (int) ($item['system_id'] ?? 0) > 0 && (int) ($item['instance_id'] ?? 0) > 0) {
                $bySystem[(int) $item['system_id']][] = $i;
            }
        }
        if ($bySystem === []) {
            return $items;
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            foreach ($bySystem as $systemId => $indexes) {
                if (! Schema::connection($conn)->hasTable(ApprovalRuntimeSchema::instancesTable($systemId))) {
                    continue;
                }
                $instanceIds = array_values(array_unique(array_map(static fn (int $i): int => (int) $items[$i]['instance_id'], $indexes)));
                $snapshots = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->whereIn('id', $instanceIds)
                    ->pluck('flow_snapshot', 'id');
                $reminds = DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))
                    ->whereIn('instance_id', $instanceIds)
                    ->whereIn('action', ['remind', 'deadline_remind'])
                    ->orderBy('id')
                    ->get(['instance_id', 'from_node_id', 'payload', 'created_at']);

                $decoded = [];
                foreach ($indexes as $i) {
                    $instanceId = (int) $items[$i]['instance_id'];
                    $nodeId = (string) ($items[$i]['node_id'] ?? '');
                    if (! array_key_exists($instanceId, $decoded)) {
                        $snap = json_decode((string) ($snapshots[$instanceId] ?? ''), true);
                        $decoded[$instanceId] = is_array($snap['nodes'] ?? null) ? $snap['nodes'] : [];
                    }
                    $node = FlowTreeNavigator::findNode($decoded[$instanceId], $nodeId);
                    $items[$i]['node_kind'] = FlowNodeKinds::kindOf($node);

                    $count = 0;
                    $at = null;
                    $assignee = (int) ($items[$i]['assignee_id'] ?? 0);
                    $since = (string) ($items[$i]['created_at'] ?? '');
                    foreach ($reminds as $r) {
                        if ((int) $r->instance_id !== $instanceId || (string) $r->from_node_id !== $nodeId) {
                            continue;
                        }
                        if ($since !== '' && (string) $r->created_at < $since) {
                            continue;
                        }
                        $payload = json_decode((string) $r->payload, true);
                        $ids = is_array($payload['user_ids'] ?? null) ? array_map('intval', $payload['user_ids']) : [];
                        if ($assignee > 0 && ! in_array($assignee, $ids, true)) {
                            continue;
                        }
                        $count++;
                        $at = (string) $r->created_at;
                    }
                    $items[$i]['jdy2_remind_count'] = $count;
                    $items[$i]['jdy2_reminded_at'] = $at;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        } finally {
            DB::purge($conn);
        }

        return $items;
    }
}
