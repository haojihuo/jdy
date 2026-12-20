<?php

namespace App\Billing\Points;

use App\Billing\AlertService;
use App\Billing\EntitlementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 点数流水（point_events）：客户看的白话明细，也是成本核算器关联真实成本的入口。
 * 都在调用方的事务里写（和扣点同一个事务，要么都有要么都没有）。
 */
class PointEvents
{
    public const KINDS = [
        'HOLD' => '冻结', 'CHARGE' => '扣点', 'RELEASE' => '退回', 'PURCHASE' => '购买点数包',
        'TOPUP' => '自动续点', 'MIGRATE' => '迁移折算', 'GRANT' => '平台赠送', 'REFUND' => '退款收回',
    ];

    /** @param array<string, mixed> $row */
    public static function record(array $row): int
    {
        $row += [
            'user_id' => 0, 'action' => null, 'units' => 0, 'points' => 0, 'held' => 0, 'price_id' => null, 'service' => '',
            'request_id' => null, 'ref_type' => null, 'ref_id' => null, 'reservation_id' => null, 'ledger_id' => null, 'order_no' => null,
            'origin_company_id' => null, 'delegation_id' => null, 'description' => '', 'idempotency_key' => null, 'exempt' => false,
            'balance_after' => null,
        ];
        $row['service'] = mb_substr((string) $row['service'], 0, 48);
        $row['description'] = mb_substr((string) $row['description'], 0, 255);
        $row['request_id'] = $row['request_id'] === null ? null : mb_substr((string) $row['request_id'], 0, 128);
        $row['ref_type'] = $row['ref_type'] === null ? null : mb_substr((string) $row['ref_type'], 0, 48);
        $row['ref_id'] = $row['ref_id'] === null ? null : mb_substr((string) $row['ref_id'], 0, 128);
        $row['created_at'] = now();

        if ($row['idempotency_key'] !== null) {
            $row['idempotency_key'] = mb_substr((string) $row['idempotency_key'], 0, 160);

            return DB::table('point_events')->insertOrIgnore($row) > 0
                ? (int) DB::table('point_events')->where('company_id', $row['company_id'])->where('idempotency_key', $row['idempotency_key'])->value('id')
                : 0;
        }

        return (int) DB::table('point_events')->insertGetId($row);
    }

    /** 白话描述：调用方给了就用调用方的，否则「动作名 × 单位数」 */
    public static function describe(?object $price, ?string $action, float $units, ?string $given): string
    {
        $given = trim((string) $given);
        if ($given !== '') {
            return $given;
        }
        if ($price === null) {
            return $action ?? '点数';
        }
        $u = rtrim(rtrim(number_format($units, 2, '.', ''), '0'), '.');

        return $price->name.($units > 0 && ! ($units == 1.0 && in_array($price->unit, ['次'], true)) ? ' '.$u.' '.$price->unit : '');
    }

    /** 某企业现在还能用的点数（套餐本月剩余 + 加购剩余 − 冻结）；不限返回 -1 */
    public static function available(int $companyId): int
    {
        $ent = app(EntitlementService::class);
        $ctx = $ent->context($companyId);
        $state = $ent->meterState($ctx, app(\App\Billing\Catalog::class)->meterOrFail(PointsMode::METER));

        return (int) $state['available'];
    }

    /** 扣完点以后：剩下 ≤ 20% 或用完，给企业记一条站内提醒（每月每种只记一次） */
    public static function lowBalanceAlert(int $companyId, int $available, int $monthlyLimit, int $packTotal): void
    {
        if ($available < 0) {
            return;
        }
        $month = Carbon::now()->format('Ym');
        $alerts = app(AlertService::class);
        if ($available <= 0) {
            $alerts->raise($companyId, 'WARN', 'POINTS_EMPTY', '点数用完了', '点数已经用完，花点的功能（AI、语音、识别、短信、在线文档）暂停；填表、审批、看数据不受影响。可以在费用中心买点数包，或打开自动续点。',
                ['available' => 0], 'points-empty:'.$companyId.':'.$month);

            return;
        }
        $pct = (int) config('points.low_percent', 20);
        if (self::isLow($available, $monthlyLimit, $packTotal)) {
            // 每月一次；月中又买了包（最新包号变了）再快用完，再提醒一次
            $lastPack = (int) DB::table('pack_instances')->where('company_id', $companyId)->where('meter_key', PointsMode::METER)->max('id');
            $alerts->raise($companyId, 'INFO', 'POINTS_LOW', '点数快用完了', '可用点数还剩 '.$available.' 点（不到 '.$pct.'%）。',
                ['available' => $available], 'points-low:'.$companyId.':'.$month.':'.$lastPack);
        }
    }

    /** 「快用完」口径（提醒和费用中心横幅共用，复测 L2）：可用 ≤ (月送 + 有效点数包总量) × low_percent% */
    public static function isLow(int $available, int $monthlyLimit, int $packTotal): bool
    {
        if ($available < 0 || $monthlyLimit === -1) {
            return false;
        }
        $base = max(0, $monthlyLimit) + max(0, $packTotal);

        return $base > 0 && $available * 100 <= $base * (int) config('points.low_percent', 20);
    }

    /** @return array<string, mixed> */
    public static function present(object $e): array
    {
        return [
            'id' => (int) $e->id,
            'kind' => $e->kind,
            'kind_label' => self::KINDS[$e->kind] ?? $e->kind,
            'action' => $e->action,
            'units' => (float) $e->units,
            'points' => (float) $e->points,
            'held' => (int) $e->held,
            'balance_after' => $e->balance_after === null ? null : (float) $e->balance_after,
            'user_id' => (int) $e->user_id,
            'service' => $e->service,
            'description' => $e->description,
            'order_no' => $e->order_no,
            'delegated' => $e->delegation_id !== null,
            'created_at' => Carbon::parse($e->created_at)->toIso8601String(),
        ];
    }
}
