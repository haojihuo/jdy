<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）同步「哪些栏目只能由程序生成」。
 *
 *  PUT /api/v1/internal/docgen/column-locks    Header X-Docgen-Internal-Token
 *      { "companies": [ { "company_id": 1, "locks": [ { "system_id": 4, "column_id": 185 } ] } ], "complete": false }
 *      每家企业整个换掉：列出来的就是这家企业现在锁着的全部栏目，没列的解锁；locks 给空数组 = 这家企业全部解锁。
 *      complete=true（docgen-service 定时对账时用）：没出现在 companies 里的企业一律解锁。
 *      同一个请求发几遍结果一样。
 *  GET /api/v1/internal/docgen/column-locks?company_id=1    查看，排查用。
 *
 * 只有 docgen-service 调（内部口令）；企业号在这里是请求体里的字段——调用方是受信的内部服务，
 * 它自己的企业隔离见 docgen-service 的 LockSync。这张表只影响「能不能手工新建」，不存业务数据。
 */
class DocgenColumnLocksController extends Controller
{
    private const MAX_COMPANIES = 5000;

    private const MAX_LOCKS_PER_COMPANY = 500;

    public function replace(Request $request): JsonResponse
    {
        $companies = $request->input('companies');
        if (! is_array($companies) || count($companies) > self::MAX_COMPANIES) {
            return response()->json(['code' => 'INVALID', 'message' => 'companies must be a list'], 422);
        }

        $wanted = [];
        foreach ($companies as $entry) {
            $companyId = is_array($entry) ? (int) ($entry['company_id'] ?? 0) : 0;
            $locks = is_array($entry) && is_array($entry['locks'] ?? null) ? $entry['locks'] : null;
            if ($companyId <= 0 || $locks === null || count($locks) > self::MAX_LOCKS_PER_COMPANY) {
                return response()->json(['code' => 'INVALID', 'message' => 'each company needs company_id and locks'], 422);
            }
            $set = [];
            foreach ($locks as $lock) {
                $systemId = is_array($lock) ? (int) ($lock['system_id'] ?? 0) : 0;
                $columnId = is_array($lock) ? (int) ($lock['column_id'] ?? 0) : 0;
                if ($systemId <= 0 || $columnId <= 0) {
                    return response()->json(['code' => 'INVALID', 'message' => 'each lock needs system_id and column_id'], 422);
                }
                $set[$systemId.':'.$columnId] = [$systemId, $columnId];
            }
            $wanted[$companyId] = $set;
        }
        $complete = $request->boolean('complete');

        $changed = DB::transaction(function () use ($wanted, $complete): int {
            $changed = 0;
            $now = now();
            foreach ($wanted as $companyId => $set) {
                $existing = [];
                foreach (DB::table('docgen_column_locks')->where('company_id', $companyId)->lockForUpdate()->get(['id', 'system_app_id', 'column_id']) as $row) {
                    $existing[(int) $row->system_app_id.':'.(int) $row->column_id] = (int) $row->id;
                }
                $drop = array_values(array_diff_key($existing, $set));
                if ($drop !== []) {
                    $changed += DB::table('docgen_column_locks')->where('company_id', $companyId)->whereIn('id', $drop)->delete();
                }
                foreach (array_diff_key($set, $existing) as [$systemId, $columnId]) {
                    DB::table('docgen_column_locks')->insertOrIgnore([
                        'company_id' => $companyId, 'system_app_id' => $systemId, 'column_id' => $columnId,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $changed++;
                }
            }
            if ($complete) {
                $query = DB::table('docgen_column_locks');
                if ($wanted !== []) {
                    $query->whereNotIn('company_id', array_keys($wanted));
                }
                $changed += $query->delete();
            }

            return $changed;
        });

        return response()->json(['ok' => true, 'companies' => count($wanted), 'changed' => $changed]);
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->query('company_id', 0);
        if ($companyId <= 0) {
            return response()->json(['code' => 'INVALID', 'message' => 'company_id is required'], 422);
        }
        $items = DB::table('docgen_column_locks')->where('company_id', $companyId)->orderBy('id')
            ->get(['system_app_id', 'column_id', 'updated_at'])
            ->map(static fn ($r): array => [
                'system_id' => (int) $r->system_app_id, 'column_id' => (int) $r->column_id, 'updated_at' => (string) $r->updated_at,
            ])->all();

        return response()->json(['company_id' => $companyId, 'items' => $items]);
    }
}
