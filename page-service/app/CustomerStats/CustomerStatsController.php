<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5 page 行）新增文件。只读。
 *
 *  GET /api/v1/internal/page/customer-stats?company_ids=1,2     批量指标（≤200）
 *  GET /api/v1/internal/page/customer-stats/{cid}/inventory     页面清单（元数据）
 *  GET /api/v1/internal/page/customer-stats/{cid}/pages/{id}    页面定义摘要（各版本）
 *
 * 口令 X-Internal-Service-Token = INTERNAL_SERVICE_TOKEN（按 C0 §2，不用 page-internal 那把 ai 专用口令），强制验；
 * 不要求 X-Company-Id / X-User-Id（调用方是服务）。
 * 定义按 C0 §3.13：当前版本源码前 2000 字符（去掉 URL 查询串与疑似 token）+ 清单里数据源 / 动作的类型计数；
 * 另给全文 sha256、字节数（MySQL LENGTH）、各版本编译摘要。不给源码全文、resolved（换成存储标识后的清单）、
 * bundle_key（猜不出的产物直链路径，等同访问凭证）。
 */
class CustomerStatsController
{
    private const SERVICE = 'page';

    public function __construct(private readonly StatsDb $db) {}

    public function stats(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }

        return StatsApi::guard(self::SERVICE, fn () => StatsApi::batch(self::SERVICE, $this->entries($ids)));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $ids): array
    {
        $since30 = Carbon::now()->subDays(30);

        $byStatus = $this->db->countByKey('pg_pages', 'status', $ids);
        $versions = $this->db->countBy('pg_versions', $ids);
        $versions30 = $this->db->countBy('pg_versions', $ids, fn ($q) => $q->where('created_at', '>=', $since30));
        $lastUpdated = $this->db->maxTimeBy('pg_pages', 'updated_at', $ids);
        $lastPublished = $this->db->maxTimeBy('pg_pages', 'published_at', $ids);
        $assistRuns = $this->db->countBy('pg_assist_runs', $ids);
        $assistPoints = $this->db->sumBy('pg_assist_threads', 'points', $ids);

        $out = [];
        foreach ($ids as $cid) {
            $out[$cid] = [
                'company_id' => $cid,
                'pages' => array_sum($byStatus[$cid]),
                'pages_published' => (int) ($byStatus[$cid]['published'] ?? 0),
                'pages_by_status' => (object) $byStatus[$cid],
                'versions' => $versions[$cid],
                'versions_30d' => $versions30[$cid],
                'last_updated_at' => $lastUpdated[$cid],
                'last_published_at' => $lastPublished[$cid],
                'assist_runs' => $assistRuns[$cid],
                'assist_points' => round($assistPoints[$cid], 3),
            ];
        }

        return $out;
    }

    public function inventory(int $cid): JsonResponse
    {
        return StatsApi::guard(self::SERVICE, fn () => $this->buildInventory($cid));
    }

    private function buildInventory(int $cid): JsonResponse
    {
        $pages = [];
        $truncated = false;
        if ($this->db->has('pg_pages')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('pg_pages')->where('company_id', $cid)
                ->select(['id', 'system_id', 'column_id', 'name', 'status', 'current_version_id', 'published_version_id', 'published_at', 'published_by', 'created_by', 'updated_by', 'created_at', 'updated_at'])
                ->orderBy('id'), StatsDb::inventoryLimit());
            $pageIds = array_map(fn ($r) => (int) $r->id, $rows);
            $vers = [];
            if ($pageIds !== [] && $this->db->has('pg_versions')) {
                $vers = DB::table('pg_versions')->where('company_id', $cid)->whereIn('page_id', $pageIds)
                    ->groupBy('page_id')->selectRaw('page_id, COUNT(*) AS c, MAX(version_no) AS m')->get()
                    ->keyBy(fn ($r) => (int) $r->page_id)->all();
            }
            foreach ($rows as $r) {
                $v = $vers[(int) $r->id] ?? null;
                $pages[] = [
                    'id' => (int) $r->id, 'system_id' => (int) $r->system_id, 'column_id' => (int) $r->column_id,
                    'title' => $r->name, 'name' => $r->name, 'status' => $r->status,
                    'current_version_id' => $r->current_version_id === null ? null : (int) $r->current_version_id,
                    'published_version_id' => $r->published_version_id === null ? null : (int) $r->published_version_id,
                    'versions' => $v ? (int) $v->c : 0, 'latest_version_no' => $v ? (int) $v->m : null,
                    'published_at' => StatsApi::iso($r->published_at), 'published_by' => $r->published_by === null ? null : (int) $r->published_by,
                    'created_by' => (int) $r->created_by, 'updated_by' => (int) $r->updated_by,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }

        return StatsApi::ok(self::SERVICE, [
            'company_id' => $cid, 'summary' => (object) $this->entries([$cid])[$cid],
            'pages' => $pages, 'pages_truncated' => $truncated, 'truncated' => $truncated,
        ]);
    }

    public function page(int $cid, int $id): JsonResponse
    {
        return StatsApi::guard(self::SERVICE, fn () => $this->buildPage($cid, $id));
    }

    /**
     * C0 §3.13：kind=page，definition = {version, components_summary, source_digest}。
     * source_digest = 当前版本源码前 2000 字符，去掉 URL 查询串与疑似 token；另给全文 sha256、字节数，以及各版本的编译摘要（不含源码）。
     */
    private function buildPage(int $cid, int $id): JsonResponse
    {
        if (! $this->db->has('pg_pages')) {
            return StatsApi::error('NOT_FOUND', '页面不存在', 404);
        }
        $p = DB::table('pg_pages')->where('company_id', $cid)->where('id', $id)
            ->first(['id', 'system_id', 'column_id', 'name', 'status', 'current_version_id', 'published_version_id', 'published_at', 'created_at', 'updated_at']);
        if ($p === null) {
            return StatsApi::error('NOT_FOUND', '页面不存在', 404);
        }

        $versions = [];
        $truncated = false;
        $current = null;
        if ($this->db->has('pg_versions')) {
            // 不 select source / resolved / bundle_key；源码只取长度
            [$rows, $truncated] = StatsDb::limited(DB::table('pg_versions')->where('company_id', $cid)->where('page_id', $id)
                ->select(['id', 'version_no', 'manifest', 'source_digest', 'build_status', 'build_errors', 'bundle_bytes', 'runtime_version', 'origin', 'created_by', 'created_at'])
                ->selectRaw('LENGTH(source) AS source_bytes')
                ->orderByDesc('version_no'), 50);
            foreach ($rows as $r) {
                $errors = json_decode((string) ($r->build_errors ?? ''), true);
                $one = [
                    'id' => (int) $r->id,
                    'version_no' => (int) $r->version_no,
                    'is_current' => (int) $r->id === (int) $p->current_version_id,
                    'is_published' => (int) $r->id === (int) $p->published_version_id,
                    'build_status' => $r->build_status,
                    'build_error_count' => is_array($errors) ? count($errors) : 0,
                    'source_bytes' => (int) $r->source_bytes,
                    'source_sha256' => $r->source_digest,
                    'bundle_bytes' => (int) $r->bundle_bytes,
                    'runtime_version' => $r->runtime_version,
                    'origin' => $r->origin,
                    'manifest_summary' => $this->manifestSummary($r->manifest),
                    'components_summary' => $this->componentsSummary($r->manifest),
                    'created_by' => (int) $r->created_by,
                    'created_at' => StatsApi::iso($r->created_at),
                ];
                $versions[] = $one;
                if ($one['is_current'] || ($current === null && $p->current_version_id === null)) {
                    $current ??= $one;
                }
            }
            $current ??= $versions[0] ?? null;
        }

        $excerpt = null;
        if ($current !== null) {
            $head = DB::table('pg_versions')->where('id', $current['id'])->selectRaw('SUBSTR(source, 1, 2000) AS h')->value('h');
            $excerpt = StatsApi::scrubText(mb_substr((string) $head, 0, 2000));
        }

        return StatsApi::ok(self::SERVICE, [
            'company_id' => $cid,
            'kind' => 'page',
            'id' => (string) $p->id,
            'name' => $p->name,
            'updated_at' => StatsApi::iso($p->updated_at),
            'page' => [
                'id' => (int) $p->id, 'system_id' => (int) $p->system_id, 'column_id' => (int) $p->column_id,
                'name' => $p->name, 'status' => $p->status, 'published_at' => StatsApi::iso($p->published_at),
                'created_at' => StatsApi::iso($p->created_at), 'updated_at' => StatsApi::iso($p->updated_at),
            ],
            'definition' => [
                'version' => $current['version_no'] ?? null,
                'components_summary' => $current['components_summary'] ?? [],
                'source_digest' => $excerpt,
                'source_sha256' => $current['source_sha256'] ?? null,
                'source_bytes' => $current['source_bytes'] ?? null,
                'versions' => $versions,
                'versions_truncated' => $truncated,
            ],
        ]);
    }

    /** 清单里的数据源 / 动作按类型计数：form_source / flow_source / action */
    private function componentsSummary(mixed $json): array
    {
        $m = json_decode((string) ($json ?? ''), true);
        if (! is_array($m)) {
            return [];
        }
        $count = [];
        foreach (is_array($m['sources'] ?? null) ? $m['sources'] : [] as $src) {
            $from = is_array($src) && is_array($src['from'] ?? null) ? $src['from'] : [];
            $type = isset($from['form']) ? 'form_source' : (isset($from['flow']) ? 'flow_source' : 'source');
            $count[$type] = ($count[$type] ?? 0) + 1;
        }
        if (is_array($m['actions'] ?? null) && $m['actions'] !== []) {
            $count['action'] = count($m['actions']);
        }
        ksort($count);
        $out = [];
        foreach ($count as $type => $n) {
            $out[] = ['type' => $type, 'count' => $n];
        }

        return $out;
    }

    /** 清单只给顶层键 → 类型 / 条数，不给值 */
    private function manifestSummary(mixed $json): array
    {
        $m = json_decode((string) ($json ?? ''), true);
        if (! is_array($m)) {
            return [];
        }
        $out = [];
        foreach ($m as $k => $v) {
            if (! is_string($k) || StatsApi::isSecretKey($k)) {
                continue;
            }
            $out[$k] = is_array($v) ? ['type' => array_is_list($v) ? 'list' : 'object', 'count' => count($v)] : ['type' => get_debug_type($v)];
        }

        return $out;
    }
}
