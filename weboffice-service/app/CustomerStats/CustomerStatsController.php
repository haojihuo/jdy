<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5 weboffice 行）新增文件。只读。
 *
 *  GET /api/v1/internal/weboffice/customer-stats?company_ids=1,2     批量指标（≤200）
 *  GET /api/v1/internal/weboffice/customer-stats/{cid}/inventory     在线文档清单（元数据）
 *
 * 口令 X-Gateway-Internal-Token = GATEWAY_INTERNAL_TOKEN（按 C0 §2；本服务没有 INTERNAL_SERVICE_TOKEN），强制验，不挂 gateway.context。
 * 键：files（= documents）、versions、storage_mb（所有已存版本合计）、current_mb（各文档当前版本合计）。C0 写「无 inventory」，这里多给一个，custops 可不调。
 * 不给 source（来源 URL / 上传者信息）、dedupe_key、磁盘路径、编辑令牌、下载 / 签名直链。
 */
class CustomerStatsController
{
    private const SERVICE = 'weboffice';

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

        $byType = $this->db->countByKey('weboffice_files', 'office_type', $ids);
        $docs30 = $this->db->countBy('weboffice_files', $ids, fn ($q) => $q->where('created_at', '>=', $since30));
        $currentBytes = $this->db->sumBy('weboffice_files', 'size', $ids);
        $lastUpdated = $this->db->maxTimeBy('weboffice_files', 'updated_at', $ids);

        // 版本表没有 company_id，按 file_id 连文件表
        $versions = array_fill_keys($ids, ['c' => 0, 'b' => 0]);
        if ($this->db->has('weboffice_versions') && $this->db->has('weboffice_files')) {
            $rows = DB::table('weboffice_versions as v')->join('weboffice_files as f', 'f.file_id', '=', 'v.file_id')
                ->whereIn('f.company_id', $ids)->groupBy('f.company_id')
                ->selectRaw('f.company_id AS cid, COUNT(*) AS c, COALESCE(SUM(v.size),0) AS b')->get();
            foreach ($rows as $r) {
                $versions[(int) $r->cid] = ['c' => (int) $r->c, 'b' => (int) $r->b];
            }
        }

        $out = [];
        foreach ($ids as $cid) {
            $out[$cid] = [
                'company_id' => $cid,
                'files' => array_sum($byType[$cid]),
                'documents' => array_sum($byType[$cid]),
                'documents_by_type' => (object) $byType[$cid],
                'documents_30d' => $docs30[$cid],
                'versions' => $versions[$cid]['c'],
                'storage_mb' => StatsApi::mb($versions[$cid]['b']),
                'current_mb' => StatsApi::mb($currentBytes[$cid]),
                'last_updated_at' => $lastUpdated[$cid],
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
        $docs = [];
        $truncated = false;
        if ($this->db->has('weboffice_files')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('weboffice_files')->where('company_id', $cid)
                ->select(['id', 'file_id', 'name', 'office_type', 'source_type', 'version', 'size', 'creator_id', 'modifier_id', 'created_at', 'updated_at'])
                ->orderBy('id'), StatsDb::inventoryLimit());
            $fileIds = array_map(fn ($r) => (string) $r->file_id, $rows);
            $vers = [];
            if ($fileIds !== [] && $this->db->has('weboffice_versions')) {
                $vers = DB::table('weboffice_versions')->whereIn('file_id', $fileIds)->groupBy('file_id')
                    ->selectRaw('file_id, COUNT(*) AS c, COALESCE(SUM(size),0) AS b')->get()->keyBy(fn ($r) => (string) $r->file_id)->all();
            }
            foreach ($rows as $r) {
                $v = $vers[(string) $r->file_id] ?? null;
                $docs[] = [
                    'id' => (int) $r->id, 'file_id' => $r->file_id, 'name' => $r->name, 'office_type' => $r->office_type,
                    'source_type' => $r->source_type, 'version' => (int) $r->version, 'size_mb' => StatsApi::mb((int) $r->size),
                    'versions' => $v ? (int) $v->c : 0, 'storage_mb' => StatsApi::mb($v ? (int) $v->b : 0),
                    'creator_id' => (int) $r->creator_id, 'modifier_id' => (int) $r->modifier_id,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }

        return StatsApi::ok(self::SERVICE, [
            'company_id' => $cid, 'summary' => (object) $this->entries([$cid])[$cid],
            'documents' => $docs, 'documents_truncated' => $truncated, 'truncated' => $truncated,
        ]);
    }
}
