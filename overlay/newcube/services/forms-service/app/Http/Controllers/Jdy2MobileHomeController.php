<?php

namespace App\Http\Controllers;

use App\Jdy2\InstanceWriteState;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件：手机端产品首页要的「我填过什么」（契约 product/79）。给网关用。
 *
 * 只查本人创建的，只读索引表，不碰填写内容。程序生成的单子也算在上报人名下，由网关问单据生成服务后去掉。
 */
class Jdy2MobileHomeController extends Controller
{
    private const USAGE_DAYS = 90;

    private const RECENT = 30;

    private const DRAFTS = 5;

    public function show(Request $request, TenantConnectionManager $connections, AppObjectNames $names): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', 0);
        $userId = (int) $request->header('X-User-Id', 0);
        $systemId = (int) $request->query('system_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '缺少企业、用户或系统'], 422);
        }
        $connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $table = $names->formInstancesIndex($systemId);
        try {
            if (! Schema::connection($conn)->hasTable($table)) {
                return response()->json(['usage' => (object) [], 'recent' => [], 'drafts' => []]);
            }
            $mine = static fn () => DB::connection($conn)->table($table)->where('system_id', $systemId)->where('created_by', $userId);
            $rows = static fn ($query, int $limit) => $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
                ->get(['column_id', 'definition_id', 'mongo_instance_id', 'status', 'created_at'])
                ->map(static fn (object $r): array => [
                    'column_id' => (int) $r->column_id,
                    'definition_id' => (int) $r->definition_id,
                    'record_id' => (string) $r->mongo_instance_id,
                    'status' => (string) $r->status,
                    'created_at' => $r->created_at === null ? null : Carbon::parse((string) $r->created_at)->toIso8601String(),
                ])->all();
            $done = ['draft', 'deleted', InstanceWriteState::WRITING];

            return response()->json([
                'usage' => (object) $mine()->whereNotIn('status', $done)->where('created_at', '>=', now()->subDays(self::USAGE_DAYS))
                    ->groupBy('column_id')->selectRaw('column_id, count(*) as n')->pluck('n', 'column_id')->map(static fn ($n): int => (int) $n)->all(),
                'recent' => $rows($mine()->whereNotIn('status', $done), self::RECENT),
                'drafts' => $rows($mine()->where('status', 'draft'), self::DRAFTS),
            ]);
        } finally {
            DB::purge($conn);
        }
    }
}
