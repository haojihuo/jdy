<?php

namespace App\Http\Controllers;

use App\Jdy2\CustomerStats\StatsApi;
use App\Jdy2\CustomerStats\TenantProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计，C0 §3.4）：审批流只读统计。只 COUNT / MAX，不读 flow_snapshot / form_data。
 * 表名：{tenant.app_table_prefix}{systemId}_approval_{flows|instances|tasks}（恒分表，与 ApprovalRuntimeSchema 一致），懒建，不在按 0。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const RUNNING = ['running', 'paused'];

    private const INVENTORY_LIMIT = 500;

    public function __construct(private readonly TenantProbe $probe) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $this->probe->load($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }
        $out = [];
        $errors = [];
        foreach ($ids as $cid) {
            try {
                $out[$cid] = $this->summary($cid);
            } catch (Throwable $e) {
                report($e);
                $out[$cid] = array_map(fn () => null, $this->blank());
                $errors[$cid] = 'TENANT_DB_ERROR';
            }
        }

        return StatsApi::batch('workflow', $out, $errors);
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return [
            'tenant_db' => false,
            'flows' => 0,                 // 各系统 approval_flows 行数合计（所有版本）
            'instances_total' => 0,
            'instances_30d' => 0,
            'todo_open' => 0,             // 待办任务（status = pending）
            // 以下为 C0 之外的补充键
            'flow_columns' => 0,          // 配了流程的栏目数
            'flows_active' => 0,          // 启用中的流程版本（每栏目至多 1 个）
            'instances_running' => 0,     // running / paused
            'last_instance_at' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(int $cid): array
    {
        $out = $this->blank();
        $out['tenant_db'] = $this->probe->exists($cid);
        if (! $out['tenant_db']) {
            return $out;
        }
        $since = Carbon::now()->subDays(30);
        $last = null;
        foreach ($this->systemIds($cid) as $sid) {
            $flows = $this->table('flows', $sid);
            if ($this->probe->hasTable($cid, $flows)) {
                $out['flows'] += $this->probe->count($cid, $flows);
                $out['flows_active'] += $this->probe->count($cid, $flows, fn ($q) => $q->where('status', 'active'));
                $out['flow_columns'] += (int) $this->probe->table($cid, $flows)->distinct()->count('column_id');
            }
            $inst = $this->table('instances', $sid);
            if ($this->probe->hasTable($cid, $inst)) {
                $out['instances_total'] += $this->probe->count($cid, $inst);
                $out['instances_30d'] += $this->probe->count($cid, $inst, fn ($q) => $q->where('created_at', '>=', $since));
                $out['instances_running'] += $this->probe->count($cid, $inst, fn ($q) => $q->whereIn('status', self::RUNNING));
                $max = $this->probe->table($cid, $inst)->max('created_at');
                if ($max !== null && ($last === null || (string) $max > (string) $last)) {
                    $last = $max;
                }
            }
            $tasks = $this->table('tasks', $sid);
            if ($this->probe->hasTable($cid, $tasks)) {
                $out['todo_open'] += $this->probe->count($cid, $tasks, fn ($q) => $q->where('status', 'pending'));
            }
        }
        $out['last_instance_at'] = StatsApi::iso($last);

        return $out;
    }

    public function inventory(int $cid): JsonResponse
    {
        $limit = max(1, (int) (config('jdy2_customer_stats.inventory_limit') ?: self::INVENTORY_LIMIT));
        try {
            $summary = $this->summary($cid);
            $columns = [];
            $truncated = false;
            $since = Carbon::now()->subDays(30);
            foreach ($summary['tenant_db'] ? $this->systemIds($cid) : [] as $sid) {
                $flowsTable = $this->table('flows', $sid);
                if ($this->probe->hasTable($cid, $flowsTable)) {
                    foreach ($this->probe->table($cid, $flowsTable)
                        ->selectRaw("column_id, COUNT(*) AS flows, MAX(updated_at) AS flow_updated_at, MAX(CASE WHEN status = 'active' THEN version ELSE NULL END) AS active_version, MAX(version) AS latest_version")
                        ->groupBy('column_id')->orderBy('column_id')->get() as $r) {
                        $col = (string) (int) $r->column_id;
                        $columns[$col] ??= $this->colBlank($sid);
                        $columns[$col]['system_id'] = $sid;
                        $columns[$col]['flows'] = (int) $r->flows;
                        $columns[$col]['flow_updated_at'] = StatsApi::iso($r->flow_updated_at);
                        $columns[$col]['active_version'] = $r->active_version !== null ? (int) $r->active_version : null;
                        $columns[$col]['latest_version'] = (int) $r->latest_version;
                    }
                }
                $inst = $this->table('instances', $sid);
                if ($this->probe->hasTable($cid, $inst)) {
                    foreach ($this->probe->table($cid, $inst)
                        ->selectRaw("column_id, COUNT(*) AS total, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS d30, SUM(CASE WHEN status IN ('running', 'paused') THEN 1 ELSE 0 END) AS running, MAX(created_at) AS last_at", [$since])
                        ->groupBy('column_id')->get() as $r) {
                        $col = (string) (int) $r->column_id;
                        $columns[$col] ??= $this->colBlank($sid);
                        $columns[$col]['instances'] = (int) $r->total;
                        $columns[$col]['instances_30d'] = (int) $r->d30;
                        $columns[$col]['instances_running'] = (int) $r->running;
                        $columns[$col]['last_instance_at'] = StatsApi::iso($r->last_at);
                    }
                }
            }
            ksort($columns, SORT_NATURAL);
            if (count($columns) > $limit) {
                $columns = array_slice($columns, 0, $limit, true);
                $truncated = true;
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }

        return StatsApi::ok('workflow', ['company_id' => $cid, 'summary' => $summary, 'columns' => (object) $columns, 'truncated' => $truncated]);
    }

    /** @return array<string, mixed> */
    private function colBlank(int $sid): array
    {
        return ['system_id' => $sid, 'flows' => 0, 'flow_updated_at' => null, 'active_version' => null, 'latest_version' => null,
            'instances' => 0, 'instances_30d' => 0, 'instances_running' => 0, 'last_instance_at' => null];
    }

    /** 只读流程图：栏目号在租户内唯一，扫各系统的 approval_flows 找到它；启用版本优先，否则最新版本 */
    public function flow(int $cid, int $colId): JsonResponse
    {
        try {
            $row = null;
            foreach ($this->probe->exists($cid) ? $this->systemIds($cid) : [] as $sid) {
                $table = $this->table('flows', $sid);
                if (! $this->probe->hasTable($cid, $table)) {
                    continue;
                }
                $base = fn () => $this->probe->table($cid, $table)->where('column_id', $colId);
                $row = $base()->where('status', 'active')->orderByDesc('version')->first()
                    ?: $base()->orderByDesc('version')->orderByDesc('id')->first();
                if ($row !== null) {
                    break;
                }
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }
        if ($row === null) {
            return StatsApi::error('NOT_FOUND', '流程不存在', 404);
        }
        $decoded = json_decode((string) ($row->flow_json ?? ''), true);
        $definition = StatsApi::maskSecrets(is_array($decoded) ? $decoded : ['nodes' => []]);
        if (is_array($definition)) {
            $definition['version'] = (int) $row->version;
        }

        return StatsApi::definition('workflow', $cid, 'flow', $colId, null, $row->updated_at, $definition, [
            'system_id' => (int) $row->system_id,
            'column_id' => (int) $row->column_id,
            'flow_id' => (int) $row->id,
            'version' => (int) $row->version,
            'status' => (string) $row->status,
            'node_count' => (int) $row->node_count,
            'published_at' => StatsApi::iso($row->published_at),
        ]);
    }

    /** @return list<int> 该企业租户库里有审批表的系统 id */
    private function systemIds(int $cid): array
    {
        $prefix = preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/');
        $ids = [];
        foreach ($this->probe->tablesMatching($cid, '/^'.$prefix.'\d+_approval_(flows|instances|tasks)$/') as $t) {
            if (preg_match('/^'.$prefix.'(\d+)_approval_/', $t, $m)) {
                $ids[(int) $m[1]] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    private function table(string $kind, int $systemId): string
    {
        return (string) config('tenant.app_table_prefix', 'system_').$systemId.'_approval_'.$kind;
    }
}
