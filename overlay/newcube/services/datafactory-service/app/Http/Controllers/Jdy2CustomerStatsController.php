<?php

namespace App\Http\Controllers;

use App\Jdy2\CustomerStats\StatsApi;
use App\Jdy2\CustomerStats\TenantProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计）：数据工厂只读统计。
 * 只 COUNT / SUM / MAX；不读 config_json、sql_snapshot、error_stack、error_message、password_encrypted、host、username。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const INVENTORY_LIMIT = 500;

    public function __construct(private readonly TenantProbe $probe) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            [$items, $errors] = $this->collect($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '数据工厂库暂时取不到', 503);
        }

        return StatsApi::batch('datafactory', $items, $errors);
    }

    /**
     * 中心库按 company_id 分组聚合 + 租户库结果表大小。中心库出错直接抛（整请求 503）；租户库出错只记 errors。
     *
     * @param  list<int>  $ids
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function collect(array $ids): array
    {
        $items = [];
        $errors = [];
        foreach ($ids as $cid) {
            $items[$cid] = $this->blank();
        }
        $since = Carbon::now()->subDays(30);
        $this->fold($items, 'df_flows', $ids, 'COUNT(*) AS flows, SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS flows_enabled, SUM(CASE WHEN publish_status = 1 THEN 1 ELSE 0 END) AS flows_published, MAX(updated_at) AS flows_updated_at');
        $this->fold($items, 'df_flow_schedules', $ids, 'SUM(CASE WHEN is_enabled = 1 THEN 1 ELSE 0 END) AS schedules');
        $this->fold($items, 'df_data_sources', $ids, 'SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS data_sources');
        $this->fold($items, 'df_external_connections', $ids, 'COUNT(*) AS external_connections');
        $this->fold($items, 'df_result_tables', $ids, 'COUNT(*) AS result_tables');
        $this->fold($items, 'df_flow_runs', $ids,
            "SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS runs_30d, SUM(CASE WHEN created_at >= ? AND status = 'failed' THEN 1 ELSE 0 END) AS runs_failed_30d, SUM(CASE WHEN status IN ('pending', 'running') THEN 1 ELSE 0 END) AS runs_running, MAX(created_at) AS last_run_at",
            [$since, $since]);
        $probeOk = true;
        try {
            $this->probe->load($ids);
        } catch (Throwable $e) {
            report($e);
            $probeOk = false;
        }
        foreach ($ids as $cid) {
            foreach (['flows_updated_at', 'last_run_at'] as $k) {
                $items[$cid][$k] = StatsApi::iso($items[$cid][$k]);
            }
            if (! $probeOk) {
                // 租户库取不到：结果表大小未知，给 null（其余中心库计数照常）
                $items[$cid]['result_tables_physical'] = null;
                $items[$cid]['result_rows'] = null;
                $items[$cid]['result_mb'] = null;
                $errors[$cid] = 'TENANT_DB_ERROR';

                continue;
            }
            [$rows, $bytes, $n] = $this->resultTableSize($cid);
            $items[$cid]['result_tables_physical'] = $n;
            $items[$cid]['result_rows'] = $rows;
            $items[$cid]['result_mb'] = StatsApi::mb($bytes);
        }

        return [$items, $errors];
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return [
            'flows' => 0,
            'flows_published' => 0,
            'schedules' => 0,              // 启用中的定时
            'runs_30d' => 0,
            'runs_failed_30d' => 0,
            'result_tables' => 0,          // df_result_tables 登记数
            'result_rows' => 0,            // 租户库 df_rt_* 的 information_schema TABLE_ROWS 合计（估算；sqlite 测试下 null）
            // 以下为 C0 之外的补充键
            'flows_enabled' => 0,
            'flows_updated_at' => null,
            'data_sources' => 0,           // 启用的数据源
            'external_connections' => 0,   // 只计数
            'runs_running' => 0,           // pending / running
            'last_run_at' => null,
            'result_tables_physical' => 0, // 租户库里实际存在的 df_rt_* 表
            'result_mb' => 0.0,
        ];
    }

    /**
     * 按 company_id 分组聚合并并入 items。表不在（极老库）就跳过，计数保持 0。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<int>  $ids
     * @param  list<mixed>  $bindings
     */
    private function fold(array &$items, string $table, array $ids, string $select, array $bindings = []): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $rows = DB::table($table)->selectRaw('company_id, '.$select, $bindings)->whereIn('company_id', $ids)->groupBy('company_id')->get();
        foreach ($rows as $r) {
            $cid = (int) $r->company_id;
            if (! isset($items[$cid])) {
                continue;
            }
            foreach ((array) $r as $k => $v) {
                if ($k === 'company_id') {
                    continue;
                }
                $items[$cid][$k] = str_ends_with($k, '_at') ? $v : (int) $v;
            }
        }
    }

    /** @return array{0: int|null, 1: int|null, 2: int} 租户库 df_rt_* 的行数估算、字节、表数 */
    private function resultTableSize(int $cid): array
    {
        $info = $this->probe->load([$cid])[$cid];
        $rows = 0;
        $bytes = 0;
        $n = 0;
        foreach ($info['tables'] as $name => $t) {
            if (! str_starts_with($name, 'df_rt_')) {
                continue;
            }
            $n++;
            $rows = ($rows === null || $t['rows'] === null) ? null : $rows + $t['rows'];
            $bytes = ($bytes === null || $t['bytes'] === null) ? null : $bytes + $t['bytes'];
        }

        return [$rows, $bytes, $n];
    }

    public function inventory(int $cid): JsonResponse
    {
        $limit = max(1, (int) (config('jdy2_customer_stats.inventory_limit') ?: self::INVENTORY_LIMIT));
        try {
            [$items, $errors] = $this->collect([$cid]);
            $summary = $items[$cid];
            $since = Carbon::now()->subDays(30);
            $runs = [];
            foreach (DB::table('df_flow_runs')->where('company_id', $cid)
                ->selectRaw("flow_id, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS runs_30d, SUM(CASE WHEN created_at >= ? AND status = 'failed' THEN 1 ELSE 0 END) AS failed_30d, MAX(created_at) AS last_run_at", [$since, $since])
                ->groupBy('flow_id')->get() as $r) {
                $runs[(int) $r->flow_id] = $r;
            }
            $schedules = DB::table('df_flow_schedules')->where('company_id', $cid)
                ->get(['flow_id', 'is_enabled', 'cron_expression', 'next_run_at'])->keyBy('flow_id');
            $flowRows = DB::table('df_flows')->where('company_id', $cid)
                ->orderBy('app_id')->orderBy('id')->limit($limit + 1)
                ->get(['id', 'app_id', 'flow_code', 'flow_name', 'flow_type', 'status', 'publish_status', 'publish_version', 'published_at', 'last_run_time', 'last_run_status', 'updated_at']);
            $flows = [];
            foreach ($flowRows->take($limit) as $f) {
                $sch = $schedules->get($f->id);
                $r = $runs[(int) $f->id] ?? null;
                $flows[] = [
                    'id' => (int) $f->id,
                    'name' => (string) $f->flow_name,
                    'status' => (int) $f->status,
                    'published' => (int) $f->publish_status === 1,
                    'scheduled' => $sch !== null && (int) $sch->is_enabled === 1,
                    'runs_30d' => $r ? (int) $r->runs_30d : 0,
                    'runs_failed_30d' => $r ? (int) $r->failed_30d : 0,
                    'last_run_at' => StatsApi::iso($f->last_run_time ?? ($r->last_run_at ?? null)),
                    'updated_at' => StatsApi::iso($f->updated_at),
                    // 以下为 C0 之外的补充键
                    'system_id' => (int) $f->app_id,
                    'flow_code' => (string) $f->flow_code,
                    'flow_type' => $f->flow_type !== null ? (string) $f->flow_type : null,
                    'publish_version' => (int) $f->publish_version,
                    'published_at' => StatsApi::iso($f->published_at),
                    'last_run_status' => $f->last_run_status !== null ? (string) $f->last_run_status : null,
                    'cron' => $sch?->cron_expression,
                    'next_run_at' => StatsApi::iso($sch?->next_run_at),
                ];
            }

            $tables = [];
            if (! isset($errors[$cid])) {
                $tables = $this->probe->load([$cid])[$cid]['tables'];
            }
            $resultRows = DB::table('df_result_tables')->where('company_id', $cid)->orderBy('id')->limit($limit + 1)
                ->get(['id', 'app_id', 'flow_id', 'dataset_name', 'table_name', 'status', 'last_update_time']);
            $results = [];
            foreach ($resultRows->take($limit) as $t) {
                $phys = $tables[(string) $t->table_name] ?? null;
                $results[] = [
                    'id' => (int) $t->id,
                    'name' => (string) $t->dataset_name,
                    'system_id' => (int) $t->app_id,
                    'flow_id' => (int) $t->flow_id,
                    'table_name' => (string) $t->table_name,
                    'status' => (int) $t->status,
                    'last_update_at' => StatsApi::iso($t->last_update_time),
                    'exists' => $phys !== null,
                    'rows' => $phys['rows'] ?? null,
                    'mb' => StatsApi::mb($phys['bytes'] ?? null),
                ];
            }

            $sources = DB::table('df_data_sources')->where('company_id', $cid)->orderBy('id')->limit($limit + 1)
                ->get(['id', 'app_id', 'source_name', 'source_type', 'source_category', 'connection_type', 'status', 'updated_at']);
            $conns = DB::table('df_external_connections')->where('company_id', $cid)->orderBy('id')->limit($limit + 1)
                ->get(['id', 'db_type']);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '数据工厂库暂时取不到', 503);
        }

        return StatsApi::ok('datafactory', [
            'company_id' => $cid,
            'summary' => $summary,
            'flows' => $flows,
            'result_tables' => $results,
            'data_sources' => $sources->take($limit)->map(fn ($s) => [
                'id' => (int) $s->id, 'name' => (string) $s->source_name, 'system_id' => (int) $s->app_id,
                'source_type' => (string) $s->source_type, 'source_category' => (string) $s->source_category,
                'connection_type' => (string) $s->connection_type, 'status' => (int) $s->status, 'updated_at' => StatsApi::iso($s->updated_at),
            ])->values()->all(),
            // 外部连接（C0 §3.6）：只给 {connection_id, type}；名称、主机、端口、库名、账号、口令一律不出
            'external_connections' => $conns->take($limit)->map(fn ($c) => ['connection_id' => (int) $c->id, 'type' => (string) $c->db_type])->values()->all(),
            'truncated' => $flowRows->count() > $limit || $resultRows->count() > $limit || $sources->count() > $limit || $conns->count() > $limit,
        ]);
    }

    /**
     * 只读画布：直接读 df_flows / df_flow_nodes / df_flow_edges（不走 FlowCanvasLoadService，免得写画布缓存）。
     * 节点 config 递归打码；输入节点引用的数据源只给 id / 名称 / 类型，不给 config_json；外部连接不给。
     */
    public function flow(int $cid, int $id): JsonResponse
    {
        try {
            $f = DB::table('df_flows')->where('id', $id)->where('company_id', $cid)
                ->first(['id', 'app_id', 'flow_code', 'flow_name', 'flow_type', 'status', 'publish_status', 'publish_version', 'published_at', 'canvas_json', 'updated_at']);
            if ($f === null) {
                return StatsApi::error('NOT_FOUND', '数据流不存在', 404);
            }
            $nodes = DB::table('df_flow_nodes')->where('flow_id', $id)->where('app_id', $f->app_id)->orderBy('sort_no')->orderBy('id')
                ->get(['id', 'node_code', 'node_name', 'node_type', 'pos_x', 'pos_y', 'config_json']);
            $codeById = [];
            foreach ($nodes as $n) {
                $codeById[(int) $n->id] = (string) $n->node_code;
            }
            $edges = [];
            foreach (DB::table('df_flow_edges')->where('flow_id', $id)->where('app_id', $f->app_id)->orderBy('sort_no')->orderBy('id')
                ->get(['edge_code', 'from_node_id', 'to_node_id']) as $e) {
                if (isset($codeById[(int) $e->from_node_id], $codeById[(int) $e->to_node_id])) {
                    $edges[] = ['client_id' => (string) $e->edge_code, 'from_client_id' => $codeById[(int) $e->from_node_id], 'to_client_id' => $codeById[(int) $e->to_node_id]];
                }
            }
            $sourceIds = DB::table('df_node_input_config')->where('flow_id', $id)->pluck('data_source_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $sources = $sourceIds === [] ? [] : DB::table('df_data_sources')->whereIn('id', $sourceIds)->where('company_id', $cid)
                ->get(['id', 'source_code', 'source_name', 'source_type', 'source_category'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'source_code' => (string) $s->source_code, 'source_name' => (string) $s->source_name, 'source_type' => (string) $s->source_type, 'source_category' => (string) $s->source_category])
                ->values()->all();
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '数据工厂库暂时取不到', 503);
        }

        $definition = [
            'system_id' => (int) $f->app_id,
            'flow_code' => (string) $f->flow_code,
            'flow_type' => $f->flow_type,
            'status' => (int) $f->status,
            'publish_status' => (int) $f->publish_status,
            'publish_version' => (int) $f->publish_version,
            'published_at' => StatsApi::iso($f->published_at),
            'canvas_json' => $this->scrub($this->json($f->canvas_json)),
            'nodes' => $nodes->map(fn ($n) => [
                'client_id' => (string) $n->node_code,
                'type' => (string) $n->node_type,
                'name' => (string) $n->node_name,
                'pos_x' => (float) $n->pos_x,
                'pos_y' => (float) $n->pos_y,
                'config' => $this->scrub($this->json($n->config_json) ?? []),
            ])->values()->all(),
            'edges' => $edges,
            'data_sources' => $sources,
        ];

        return StatsApi::definition('datafactory', $cid, 'df_flow', (int) $f->id, (string) $f->flow_name, $f->updated_at, $definition);
    }

    /**
     * 画布打码：StatsApi::maskSecrets（口令 / 密钥 / 连接串类键名）之外，再把 SQL 文本类键整段打码
     * （C0 §3.6：SQL 里的字面量账号一律剔除），外部连接对象只留 {connection_id, type}。
     *
     * @param  mixed  $v
     * @return mixed
     */
    private function scrub($v)
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = StatsApi::maskSecrets($v);
        $out = [];
        foreach ($v as $k => $item) {
            $key = is_string($k) ? strtolower($k) : '';
            if ($key !== '' && preg_match('/(^|_)(sql|sql_text|raw_sql|sql_snapshot|query_sql|host|username|user_name|default_database)$/', $key)) {
                $out[$k] = ($item === null || $item === '') ? $item : '***';

                continue;
            }
            if (in_array($key, ['connection', 'external_connection'], true) && is_array($item)) {
                $out[$k] = array_filter([
                    'connection_id' => isset($item['id']) ? (int) $item['id'] : (isset($item['connection_id']) ? (int) $item['connection_id'] : null),
                    'type' => $item['db_type'] ?? ($item['type'] ?? null),
                ], fn ($x) => $x !== null);

                continue;
            }
            $out[$k] = $this->scrub($item);
        }

        return $out;
    }

    private function json(mixed $v): ?array
    {
        if (is_array($v)) {
            return $v;
        }
        if ($v === null || $v === '') {
            return null;
        }
        $d = json_decode((string) $v, true);

        return is_array($d) ? $d : null;
    }
}
