<?php

namespace App\Billing\Cost\Sources;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 对接点：统一点数的扣点流水 point_events（同事在 billing 里做，迁移 2026_12_28_000001，交接单 PT-统一点数.md）。
 *
 * 只认 kind = CHARGE（真正扣掉的那一笔；HOLD 冻结、RELEASE 退回不算收入），points 是余额变动（扣点为负），这里取绝对值。
 * exempt = 1 的（内部企业只记账不扣点）不算收入。表还没有（没部署统一点数）时 available() = false，成本核算按价目表估点数。
 * 关联：action（动作编码，和本模块 cost_actions / point_prices 同名）、service（服务来源）、request_id（关联请求）、ref_type/ref_id。
 */
final class PointsLedgerSource
{
    public function available(): bool
    {
        try {
            return Schema::hasTable('point_events');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<array{source_id: string, id: int, company_id: int, action: string, service: string, request_id: ?string, points: float, at: string}> */
    public function after(int $lastId, int $limit): array
    {
        if (! $this->available()) {
            return [];
        }
        try {
            $rows = DB::table('point_events')->where('id', '>', $lastId)->where('kind', 'CHARGE')->orderBy('id')->limit($limit)
                ->get(['id', 'company_id', 'action', 'service', 'request_id', 'points', 'exempt', 'created_at']);
        } catch (Throwable $e) {
            Log::warning('cost.points_ledger_unreadable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'source_id' => 'pe:'.$r->id, 'id' => (int) $r->id, 'company_id' => (int) $r->company_id, 'action' => (string) ($r->action ?? ''),
                'service' => (string) $r->service, 'request_id' => $r->request_id !== null ? (string) $r->request_id : null,
                'points' => $r->exempt ? 0.0 : abs((float) $r->points), 'at' => (string) $r->created_at,
            ];
        }

        return $out;
    }

    /**
     * 回填真实成本：扣点流水里还没有成本、带了 ref_type / ref_id 的那几笔，按 同企业 + 同 ref 找本模块的动作，把成本写回去
     * （point_events.cost_micros / cost_detail / cost_recorded_at 是同事给成本核算器留的列，和他的 /internal/billing/points/costs 同一个写法）。
     */
    public function backfillCosts(int $limit = 500): int
    {
        if (! $this->available() || ! Schema::hasColumn('point_events', 'cost_micros')) {
            return 0;
        }
        $n = 0;
        try {
            $rows = DB::table('point_events')->where('kind', 'CHARGE')->whereNull('cost_micros')->whereNotNull('ref_type')->whereNotNull('ref_id')
                ->where('created_at', '>=', now()->subDays(40))->orderBy('id')->limit($limit)->get(['id', 'company_id', 'ref_type', 'ref_id']);
            foreach ($rows as $e) {
                $run = DB::table('cost_runs')->where('company_id', $e->company_id)->where('ref_type', $e->ref_type)->where('ref_id', (string) $e->ref_id)
                    ->selectRaw('SUM(cost_micros) as cost, COUNT(*) as runs, MIN(action_key) as action_key')->first();
                if ($run === null || (int) $run->runs === 0) {
                    continue;
                }
                $n += DB::table('point_events')->where('id', $e->id)->whereNull('cost_micros')->update([
                    'cost_micros' => (int) $run->cost,
                    'cost_detail' => json_encode(['by' => 'cost-accounting', 'runs' => (int) $run->runs, 'action' => $run->action_key], JSON_UNESCAPED_UNICODE),
                    'cost_recorded_at' => now(),
                ]);
            }
        } catch (Throwable $e) {
            Log::info('cost.points_backfill_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return $n;
    }
}
