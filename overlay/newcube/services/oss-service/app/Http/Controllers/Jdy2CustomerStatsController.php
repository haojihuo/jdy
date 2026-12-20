<?php

namespace App\Http\Controllers;

use App\Jdy2\CustomerStats\StatsApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计）：文件存储只读统计。只 COUNT / SUM / MAX，不出文件名、object_key、下载地址。
 */
class Jdy2CustomerStatsController extends Controller
{
    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $items = $this->collect($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '文件库暂时取不到', 503);
        }

        return StatsApi::batch('oss', $items);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function collect(array $ids): array
    {
        $bytes = [];
        $items = [];
        foreach ($ids as $cid) {
            $bytes[$cid] = ['storage' => 0, 'recycle' => 0, 'variant' => 0];
            $items[$cid] = [
                'files' => 0,            // 在用文件（deleted_at 为空）
                'storage_mb' => 0.0,     // 在用文件 SUM(size)
                'recycle_files' => 0,    // 回收站
                'recycle_mb' => 0.0,
                // 以下为 C0 之外的补充键
                'variant_mb' => 0.0,     // 在用文件的衍生图（缩略图等）
                'total_mb' => 0.0,       // storage + recycle + variant
                'last_upload_at' => null,
            ];
        }
        $rows = DB::table('oss_files')->whereIn('enterprise_id', $ids)
            ->selectRaw('enterprise_id,
                SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS files,
                SUM(CASE WHEN deleted_at IS NULL THEN COALESCE(size, 0) ELSE 0 END) AS bytes,
                SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS recycle_files,
                SUM(CASE WHEN deleted_at IS NOT NULL THEN COALESCE(size, 0) ELSE 0 END) AS recycle_bytes,
                MAX(created_at) AS last_upload_at')
            ->groupBy('enterprise_id')->get();
        foreach ($rows as $r) {
            $cid = (int) $r->enterprise_id;
            $items[$cid]['files'] = (int) $r->files;
            $items[$cid]['recycle_files'] = (int) $r->recycle_files;
            $bytes[$cid]['storage'] = (int) $r->bytes;
            $bytes[$cid]['recycle'] = (int) $r->recycle_bytes;
            $items[$cid]['last_upload_at'] = StatsApi::iso($r->last_upload_at);
        }
        if (Schema::hasTable('oss_file_variants')) {
            $vars = DB::table('oss_file_variants as v')->join('oss_files as f', 'f.id', '=', 'v.file_id')
                ->whereIn('f.enterprise_id', $ids)->whereNull('f.deleted_at')
                ->selectRaw('f.enterprise_id AS enterprise_id, SUM(COALESCE(v.size, 0)) AS b')->groupBy('f.enterprise_id')->get();
            foreach ($vars as $r) {
                $bytes[(int) $r->enterprise_id]['variant'] = (int) $r->b;
            }
        }
        foreach ($bytes as $cid => $b) {
            $items[$cid]['storage_mb'] = StatsApi::mb($b['storage']);
            $items[$cid]['recycle_mb'] = StatsApi::mb($b['recycle']);
            $items[$cid]['variant_mb'] = StatsApi::mb($b['variant']);
            $items[$cid]['total_mb'] = StatsApi::mb($b['storage'] + $b['recycle'] + $b['variant']);
        }

        return $items;
    }

    /** C0 未要求 oss 的 inventory（custops 不调）；保留作排障：按业务域、MIME 大类分组的计数与容量，不列文件名 */
    public function inventory(int $cid): JsonResponse
    {
        try {
            $summary = $this->collect([$cid])[$cid];
            $byDomain = DB::table('oss_files')->where('enterprise_id', $cid)
                ->selectRaw('biz_domain,
                    SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS files,
                    SUM(CASE WHEN deleted_at IS NULL THEN COALESCE(size, 0) ELSE 0 END) AS bytes,
                    SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END) AS recycle_files,
                    SUM(CASE WHEN deleted_at IS NOT NULL THEN COALESCE(size, 0) ELSE 0 END) AS recycle_bytes,
                    MAX(created_at) AS last_upload_at')
                ->groupBy('biz_domain')->orderBy('biz_domain')->get();
            $byMime = DB::table('oss_files')->where('enterprise_id', $cid)->whereNull('deleted_at')
                ->selectRaw('mime_type, COUNT(*) AS files, SUM(COALESCE(size, 0)) AS bytes')->groupBy('mime_type')->get();
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '文件库暂时取不到', 503);
        }
        $mime = [];
        foreach ($byMime as $r) {
            $major = strtolower(strtok((string) ($r->mime_type ?? ''), '/') ?: 'unknown');
            if (! preg_match('/^[a-z0-9.+-]{1,32}$/', $major)) {
                $major = 'unknown';
            }
            $mime[$major] ??= ['type' => $major, 'files' => 0, 'bytes' => 0];
            $mime[$major]['files'] += (int) $r->files;
            $mime[$major]['bytes'] += (int) $r->bytes;
        }
        ksort($mime);
        foreach ($mime as $k => $m) {
            $mime[$k] = ['type' => $m['type'], 'files' => $m['files'], 'storage_mb' => StatsApi::mb($m['bytes'])];
        }

        return StatsApi::ok('oss', [
            'company_id' => $cid,
            'summary' => $summary,
            'by_biz_domain' => $byDomain->map(fn ($r) => [
                'biz_domain' => $r->biz_domain !== null ? (string) $r->biz_domain : null,
                'files' => (int) $r->files,
                'storage_mb' => StatsApi::mb((int) $r->bytes),
                'recycle_files' => (int) $r->recycle_files,
                'recycle_mb' => StatsApi::mb((int) $r->recycle_bytes),
                'last_upload_at' => StatsApi::iso($r->last_upload_at),
            ])->values()->all(),
            'by_mime_type' => array_values($mime),
            'truncated' => false,
        ]);
    }
}
