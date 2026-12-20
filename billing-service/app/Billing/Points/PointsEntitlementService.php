<?php

namespace App\Billing\Points;

use App\Billing\EntitlementService;
use Illuminate\Support\Facades\DB;

/**
 * 点数模式下的权益（AppServiceProvider 把 EntitlementService 绑到这里；开关关着时和父类完全一样）。
 *
 *  - points：套餐上限 = point_monthly 里这个版本每月送的点数（当月有效，月份一换 usage_monthly 换行 = 月底清零）；
 *  - 折成点数的老计量项（ocr_calls……）：权益快照、/check 都按点数算（还能用 = 点数还能用 ÷ 每单位点数，向下取整）；
 *  - 只记账的老计量项（ai_points）：不限；
 *  - 不扣点的老计量项：上限 = 防滥用上限（客户看不到）。
 */
class PointsEntitlementService extends EntitlementService
{
    /** @var array<string, int> */
    private array $monthly = [];

    public function monthlyPoints(?string $edition): int
    {
        $edition ??= '';
        if (! array_key_exists($edition, $this->monthly)) {
            $v = DB::table('point_monthly')->where('edition_code', $edition)->value('points');
            $this->monthly[$edition] = $v === null ? 0 : (int) $v;
        }

        return $this->monthly[$edition];
    }

    public function planLimit(array $ctx, string $meterKey): int
    {
        if (! PointsMode::on() || $ctx['exempt']) {
            return parent::planLimit($ctx, $meterKey);
        }
        if ($meterKey === PointsMode::METER) {
            $code = $ctx['sub']?->edition_code;
            $grant = (int) ($ctx['quotas'][PointsMode::METER] ?? 0); // 伙伴加成等（按计量项合并进 quotas 的）

            $v = $this->monthlyPoints($code);

            return $v === -1 ? -1 : $v + max(0, $grant);
        }
        if (PointsMode::costOnly($meterKey)) {
            return -1;
        }
        $cap = PointsMode::freeCap($meterKey, $ctx['sub']?->edition_code);
        if ($cap !== null) {
            $plan = parent::planLimit($ctx, $meterKey);

            return $cap === -1 || $plan === -1 ? -1 : max($plan, $cap);
        }

        return parent::planLimit($ctx, $meterKey);
    }

    public function enforced(array $ctx, object $meter): bool
    {
        if (PointsMode::costOnly((string) $meter->key)) {
            return false;
        }

        return parent::enforced($ctx, $meter);
    }

    public function canOverage(array $ctx, object $meter): bool
    {
        // 点数不走「余额续用」：用完只停花点功能（管理员可以开自动续点，见 PointsTopup）
        if (PointsMode::on() && ($meter->key === PointsMode::METER || PointsMode::translate((string) $meter->key) !== null || PointsMode::costOnly((string) $meter->key))) {
            return false;
        }

        return parent::canOverage($ctx, $meter);
    }

    /** @return array<string, mixed> */
    public function meterState(array $ctx, object $m): array
    {
        $action = PointsMode::translate((string) $m->key);
        if ($action === null) {
            return parent::meterState($ctx, $m);
        }
        $price = app(PointPrices::class)->current($action);
        $points = $this->pointsMeter();
        $ps = parent::meterState($ctx, $points);
        $per = $price !== null && $price->billable ? max(1, (int) $price->points) : 0;
        $conv = static fn (int $v): int => $v === -1 ? -1 : ($per === 0 ? -1 : intdiv(max(0, $v), $per));

        return [
            'type' => 'FLOW', 'name' => $m->name, 'unit' => $m->unit, 'enforce' => (bool) $m->enforce,
            'limit' => $conv((int) $ps['limit']),
            'used' => (int) (DB::table('usage_monthly')->where('company_id', $ctx['company_id'])->where('meter_key', $m->key)->where('month', self::month())->value('plan_used') ?? 0),
            'used_total' => 0,
            'reserved' => 0,
            'pack_remaining' => $conv((int) $ps['pack_remaining']),
            'available' => $conv((int) $ps['available']),
            'can_overage' => false,
            'points_action' => $action,
            'points_per_unit' => $per,
            'limit_breakdown' => ['edition' => $conv((int) $ps['limit']), 'partner' => [], 'packs' => $conv((int) $ps['pack_remaining'])],
            'upgrade_to' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function check(int $companyId, string $meterKey, int $qty, ?int $current): array
    {
        $action = PointsMode::translate($meterKey);
        if ($action === null) {
            return parent::check($companyId, $meterKey, $qty, $current);
        }
        $price = app(PointPrices::class)->current($action);
        $need = $price === null ? 0 : PointPrices::cost($price, $qty)['points'];
        if ($need <= 0) {
            return ['allowed' => true, 'meter' => $meterKey, 'exempt' => false, 'enforced' => false, 'points' => 0];
        }
        $r = parent::check($companyId, PointsMode::METER, $need, null);
        $r['meter'] = PointsMode::METER;
        $r['points'] = $need;
        $r['action'] = $action;
        if (! $r['allowed'] && ($r['reason_code'] ?? '') === 'QUOTA_EXCEEDED' && app(PointsTopup::class)->possible($companyId, $need)) {
            // 开了自动续点、余额够买一个包：放行，真正冻结时再买（PointsTopup）
            return ['allowed' => true, 'meter' => PointsMode::METER, 'exempt' => false, 'enforced' => true, 'points' => $need, 'action' => $action, 'auto_topup' => true];
        }

        return $r;
    }

    public function pointsMeter(): object
    {
        return app(\App\Billing\Catalog::class)->meterOrFail(PointsMode::METER);
    }
}
