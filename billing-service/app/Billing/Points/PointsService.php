<?php

namespace App\Billing\Points;

use App\Billing\Catalog;
use App\Billing\Commission\AttributionClient;
use App\Billing\Commission\CommissionService;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\UsageService;
use App\Billing\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 统一点数的业务入口：
 *  - 按动作冻结 / 结算 / 退回（各服务调，见 PointsInternalController）：先冻结 → 做成了结算 → 失败全退 → 重试只扣一次；
 *  - 企业端：余额概览、白话明细、价目表、自动续点开关；
 *  - 服务商给自己绑定的客户代买点数包（佣金按实付 10%，走推荐佣金的 RESOURCE_PACK 规则）。
 * 扣减本身全部复用 UsageService（FLOW 计量项 points 的行锁、幂等、预留）。
 */
class PointsService
{
    public function __construct(
        private readonly UsageService $usage,
        private readonly EntitlementService $entitlements,
        private readonly PointPrices $prices,
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly WalletService $wallets,
    ) {}

    // ---------------------------------------------------------------- 各服务：冻结 / 结算 / 退回

    /**
     * @param  array<string, mixed>  $in  action, units, chars?, hold_points?, idempotency_key, ttl_seconds?, request_id?, description?, ref_type?, ref_id?, user_id?
     * @param  array<string, mixed>  $attribution  origin_company_id, delegation_id
     * @return array<string, mixed>
     */
    public function hold(int $companyId, array $in, string $service, array $attribution = []): array
    {
        $price = $this->prices->currentOrFail((string) $in['action']);
        $units = (float) ($in['units'] ?? 1);
        if (! $price->billable || PointPrices::cost($price, $units)['points'] <= 0) {
            return ['hold_id' => null, 'points' => 0, 'free' => true, 'action' => $price->action, 'price_id' => (int) $price->id];
        }
        $ttl = min((int) ($in['ttl_seconds'] ?? config('points.hold_ttl', 1800)), (int) config('billing.reservation_ttl_max', 86400));
        $r = $this->usage->reserve($companyId, PointsMode::METER, 0, max(60, $ttl), (string) $in['idempotency_key'], $service, $attribution, [
            'action' => $price->action, 'units' => self::num($units), 'chars' => (int) ($in['chars'] ?? 0),
            'hold_points' => (int) ($in['hold_points'] ?? 0), 'request_id' => $in['request_id'] ?? null,
            'description' => $in['description'] ?? null, 'ref_type' => $in['ref_type'] ?? null, 'ref_id' => $in['ref_id'] ?? null,
            'user_id' => (int) ($in['user_id'] ?? 0),
        ]);

        return [
            'hold_id' => (int) $r['reservation_id'],
            'points' => (int) $r['granted'],
            'free' => false,
            'action' => $price->action,
            'price_id' => (int) $price->id,
            'expires_at' => $r['expires_at'],
            'duplicate' => (bool) $r['duplicate'],
        ];
    }

    private function holdRow(int $companyId, int $holdId): object
    {
        $res = DB::table('reservations')->where('id', $holdId)->where('meter_key', PointsMode::METER)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhere('origin_company_id', $companyId))->first();
        if ($res === null) {
            throw BillingException::notFound('冻结记录不存在');
        }

        return $res;
    }

    /**
     * 做成了：按冻结时锁定的价结算。units 不传 = 冻结时的单位数；chars = 实际读写的字数（超长加点）；add_points = 调用方另加的点（少用）。
     * 幂等：同一笔冻结只结算一次（键 settle:{hold_id}），重试返回第一次的结果。
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function settle(int $companyId, int $holdId, array $in, string $service): array
    {
        $res = $this->holdRow($companyId, $holdId);
        $idem = 'settle:'.$holdId;
        $done = DB::table('usage_ledger')->where('company_id', $res->company_id)->where('idempotency_key', $idem)->first();
        // 冻结超时自动退回后才做完的（搭系统等客户确认超过 24 小时）：照样按冻结时的价补扣，最多扣冻结量（复测 L6）；
        // 主动退回（RELEASED）的不能再结算
        $lateOk = $res->status === 'EXPIRED' && (bool) config('points.settle_expired', true);
        if ($done === null && $res->status !== 'ACTIVE' && ! $lateOk) {
            throw BillingException::conflict('HOLD_NOT_ACTIVE', $res->status === 'EXPIRED' ? '冻结已超时退回，这次不再扣点' : '这笔冻结已经退回，不能再结算', ['status' => $res->status]);
        }
        $units = isset($in['units']) ? self::num((float) $in['units']) : (string) ($res->pt_units ?? '1');
        // 明细里记「谁干的」：结算请求没带人时沿用冻结时的人
        $user = (int) ($in['user_id'] ?? 0) ?: (int) DB::table('point_events')->where('reservation_id', $res->id)->where('kind', 'HOLD')->value('user_id');
        $r = $this->usage->commit((int) $res->company_id, [
            'meter' => PointsMode::METER, 'qty' => '0', 'reservation_id' => (int) $res->id, 'idempotency_key' => $idem,
            'user_id' => $user, 'ref_type' => $in['ref_type'] ?? null, 'ref_id' => $in['ref_id'] ?? null,
            'origin_company_id' => $res->origin_company_id, 'delegation_id' => $res->delegation_id,
            'pt' => [
                'action' => (string) $res->pt_action, 'units' => $units, 'chars' => (int) ($in['chars'] ?? 0),
                'add_points' => (int) ($in['add_points'] ?? 0), 'request_id' => $res->pt_request_id, 'description' => $in['description'] ?? null,
            ],
        ], $service);

        return [
            'hold_id' => (int) $res->id, 'charged' => (float) UsageService::unitsToString(UsageService::units($r['qty_input'])),
            'ledger_id' => $r['ledger_id'], 'duplicate' => $r['duplicate'], 'overflow' => $r['overflow'],
        ];
    }

    /** 没做成：全退 */
    public function cancel(int $companyId, int $holdId): array
    {
        $res = $this->holdRow($companyId, $holdId);
        $r = $this->usage->release((int) $res->company_id, (int) $res->id);

        return ['hold_id' => (int) $res->id, 'released' => $r['released'], 'status' => $r['status']];
    }

    /** 开工前报价：要多少点、现在还有多少、够不够 @return array<string, mixed> */
    public function quote(int $companyId, string $action, float $units, int $chars = 0): array
    {
        $price = $this->prices->currentOrFail($action);
        $cost = PointPrices::cost($price, $units, $chars);
        $available = PointEvents::available($companyId);
        $enough = $available === -1 || $available >= $cost['points'];

        return [
            'action' => $price->action, 'name' => $price->name, 'unit' => $price->unit, 'units' => $units,
            'points' => $cost['points'], 'base' => $cost['base'], 'extra' => $cost['extra'], 'price' => PointPrices::present($price),
            'available' => $available, 'enough' => $enough,
            'auto_topup' => ! $enough && app(PointsTopup::class)->possible($companyId, $cost['points']),
        ];
    }

    // ---------------------------------------------------------------- 企业端

    /** @return array<string, mixed> */
    public function overview(int $companyId): array
    {
        $this->syncPurchases($companyId);
        $ctx = $this->entitlements->context($companyId);
        $meter = $this->catalog->meterOrFail(PointsMode::METER);
        $state = $this->entitlements->meterState($ctx, $meter);
        $month = EntitlementService::month();
        $monthly = $this->entitlements->monthly($companyId, PointsMode::METER, $month);
        $limit = (int) $state['limit'];
        $planUsed = (int) ($monthly->plan_used ?? 0);
        $packs = $ctx['exempt'] ? collect() : $this->entitlements->activePacksQuery($companyId, PointsMode::METER)->whereColumn('used', '<', 'total')
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')->orderBy('id')->get();
        $byAction = DB::table('point_events')->where('company_id', $companyId)->where('kind', 'CHARGE')
            ->where('created_at', '>=', now()->startOfMonth())
            ->select('action', DB::raw('COUNT(*) as n'), DB::raw('SUM(units) as units'), DB::raw('SUM(points) as points'))
            ->groupBy('action')->get();
        $names = DB::table('point_prices')->pluck('name', 'action')->all();
        $s = PointsTopup::settings($companyId);
        $topupPack = $this->catalog->pack(PointsTopup::packCode($s));
        $released = DB::table('point_events')->where('company_id', $companyId)->where('kind', 'RELEASE')->where('created_at', '>=', now()->startOfMonth())->count();

        return [
            'mode' => PointsMode::on(),
            'exempt' => $ctx['exempt'],
            'edition' => $ctx['sub']?->edition_code,
            'unlimited' => $limit === -1,
            'available' => (int) $state['available'],
            'held' => (int) $state['reserved'],
            'monthly' => [
                'limit' => $limit,
                'used' => min($planUsed, max(0, $limit)),
                'remaining' => $limit === -1 ? -1 : max(0, $limit - $planUsed),
                'resets_at' => now()->startOfMonth()->addMonth()->toIso8601String(),
            ],
            'packs' => $packs->map(fn ($p) => [
                'id' => (int) $p->id, 'pack_code' => $p->pack_code, 'source' => $p->source, 'total' => (int) $p->total, 'used' => (int) $p->used,
                'remaining' => (int) $p->total - (int) $p->used, 'expires_at' => $p->expires_at ? Carbon::parse($p->expires_at)->toIso8601String() : null,
                'remark' => $p->remark,
            ])->values()->all(),
            'pack_remaining' => (int) $state['pack_remaining'],
            'month_used' => (float) -DB::table('point_events')->where('company_id', $companyId)->where('kind', 'CHARGE')->where('created_at', '>=', now()->startOfMonth())->sum('points'),
            'month_refunded' => $released,
            'by_action' => $byAction->map(fn ($r) => [
                'action' => $r->action, 'name' => $names[$r->action] ?? ($r->action ?? '其他'), 'count' => (int) $r->n,
                'units' => (float) $r->units, 'points' => (float) -$r->points,
            ])->values()->all(),
            'auto_topup' => [
                'enabled' => (bool) $s->auto_topup, 'pack_code' => PointsTopup::packCode($s),
                'pack_name' => $topupPack->name ?? null, 'pack_points' => (int) ($topupPack->amount ?? 0), 'price_cents' => (int) ($topupPack->price_cents ?? 0),
            ],
            'low' => ! $ctx['exempt'] && $limit !== -1 && (int) $state['available'] > 0
                && PointEvents::isLow((int) $state['available'], $limit, (int) $this->entitlements->activePacksQuery($companyId, PointsMode::METER)->sum('total')),
            'empty' => ! $ctx['exempt'] && $limit !== -1 && (int) $state['available'] <= 0,
            'legacy_hidden' => PointsMode::legacyHidden(),
        ];
    }

    /** 买的 / 送的 / 迁移来的点数包补一条流水（幂等，按包实例记一次；自动续点那一笔已经有 TOPUP，不重复） */
    public function syncPurchases(int $companyId): void
    {
        $have = DB::table('point_events')->where('company_id', $companyId)->where('idempotency_key', 'like', 'pack:%')->pluck('idempotency_key')->all();
        $topups = DB::table('point_events')->where('company_id', $companyId)->where('kind', 'TOPUP')->pluck('order_no')->filter()->all();
        $rows = DB::table('pack_instances')->where('company_id', $companyId)->where('meter_key', PointsMode::METER)->orderBy('id')->get();
        foreach ($rows as $p) {
            if (in_array('pack:'.$p->id, $have, true) || ($p->order_no !== null && in_array($p->order_no, $topups, true))) {
                continue;
            }
            $kind = match ($p->source) {
                'ORDER' => 'PURCHASE', 'MIGRATE' => 'MIGRATE', default => 'GRANT',
            };
            $proxy = $p->remark !== null && str_starts_with((string) $p->remark, '服务商代买');
            DB::table('point_events')->insertOrIgnore([
                'company_id' => $companyId, 'user_id' => (int) $p->created_by, 'kind' => $kind, 'points' => (int) $p->total,
                'order_no' => $p->order_no, 'service' => 'billing', 'idempotency_key' => 'pack:'.$p->id,
                'description' => match ($kind) {
                    'PURCHASE' => ($proxy ? (string) $p->remark : '购买点数包').' +'.(int) $p->total.' 点'.($p->expires_at ? '（'.Carbon::parse($p->expires_at)->timezone('Asia/Shanghai')->format('Y-m-d').' 到期）' : ''),
                    'MIGRATE' => (string) ($p->remark ?: '老资源包折算成点数').' +'.(int) $p->total.' 点',
                    default => (string) ($p->remark ?: '平台赠送点数').' +'.(int) $p->total.' 点',
                },
                'created_at' => $p->created_at ?? now(),
            ]);
        }
    }

    /**
     * 白话明细（可按月、人、动作、类型筛）。
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function events(int $companyId, array $f): array
    {
        $this->syncPurchases($companyId);
        $q = DB::table('point_events')->where('company_id', $companyId);
        if (! empty($f['month']) && preg_match('/^(\d{4})-?(\d{2})$/', (string) $f['month'], $mm)) {
            $from = Carbon::create((int) $mm[1], (int) $mm[2], 1, 0, 0, 0);
            $q->where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth());
        }
        foreach (['user_id', 'action', 'kind'] as $k) {
            if (isset($f[$k]) && $f[$k] !== '' && $f[$k] !== null) {
                $q->where($k, $f[$k]);
            }
        }
        if (empty($f['with_holds'])) {
            // 默认不列「冻结」（结算 / 退回那一行已经说清楚了）；进行中的冻结在概览里看
            $q->where('kind', '<>', 'HOLD');
        }
        $total = (clone $q)->count();
        $page = max(1, (int) ($f['page'] ?? 1));
        $limit = max(1, min(500, (int) ($f['limit'] ?? 20)));
        $items = $q->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $limit)->get()->map(fn ($e) => PointEvents::present($e))->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    // ---------------------------------------------------------------- 服务商代买

    /**
     * 服务商给自己绑定的客户买点数包：服务商付钱（企业余额或预存款），点数进客户账户。
     * 订单记在付钱的服务商名下（发票开给服务商，对账按付款方），包实例记在客户名下；
     * 佣金：按实付金额给客户绑定的服务商记推荐佣金（RESOURCE_PACK，规则表默认 10%）。
     *
     * @param  array<string, mixed>  $in  customer_company_id, pack_code, qty?, pay_from? (MAIN|PREPAID), idempotency_key
     * @return array<string, mixed>
     */
    public function proxyPurchase(int $partnerCid, int $userId, array $in): array
    {
        $customer = (int) $in['customer_company_id'];
        if ($customer <= 0 || $customer === $partnerCid) {
            throw BillingException::invalid('INVALID_CUSTOMER', '请选择要代买的客户企业');
        }
        $pack = $this->catalog->pack(strtoupper((string) $in['pack_code']));
        if ($pack === null || (int) $pack->status !== 1 || $pack->meter_key !== PointsMode::METER) {
            throw BillingException::invalid('UNKNOWN_PACK', '没有这个点数包');
        }
        $qty = max(1, min(100, (int) ($in['qty'] ?? 1)));
        $extKey = 'pts-proxy:'.$partnerCid.':'.mb_substr((string) $in['idempotency_key'], 0, 80);
        $existing = DB::table('orders')->where('ext_idem_key', $extKey)->first();
        if ($existing !== null) {
            return $this->presentProxy($existing, true);
        }
        // 只认客户「现在」绑定的服务商（partner-service 的推荐归属）；问不到就不卖
        $attr = app(AttributionClient::class)->lookup($customer, now());
        if ($attr === null) {
            throw new BillingException('PARTNER_UNAVAILABLE', '暂时查不到客户的服务商绑定关系，请稍后再试', 503);
        }
        if (empty($attr['attributed']) || (int) ($attr['partner_company_id'] ?? 0) !== $partnerCid) {
            throw new BillingException('NOT_YOUR_CUSTOMER', '只能给自己绑定的客户代买点数包', 403);
        }
        // 先核对绑定关系，再看企业类型（复测 L9：不让非客户探出平台 / 桥接企业）
        if ($this->companies->isPlatform($customer) || $this->companies->isBridge($customer)) {
            throw BillingException::conflict('BILLING_EXEMPT', '这家企业不计费，不需要购买');
        }
        $amount = (int) $pack->price_cents * $qty;
        $points = (int) $pack->amount * $qty;
        $payFrom = strtoupper((string) ($in['pay_from'] ?? 'MAIN'));
        $order = DB::transaction(function () use ($partnerCid, $customer, $pack, $qty, $amount, $points, $payFrom, $extKey, $userId) {
            $again = DB::table('orders')->where('ext_idem_key', $extKey)->lockForUpdate()->first();
            if ($again !== null) {
                return $again;
            }
            $orderNo = Ids::make('OD');
            $expires = now()->addMonthsNoOverflow(12);
            if ($payFrom === 'MAIN') {
                $paid = $this->wallets->pay($partnerCid, $amount, true, 'ORDER_PAY', $orderNo, 'order-pay:'.$orderNo, $userId) + ['typed' => 0];
            } else {
                $code = $payFrom === 'PREPAID' ? 'PREPAID' : substr($payFrom, 0, 32);
                $r = app(PartnerOrderService::class)->payFromTyped($partnerCid, $code, 'PACK', $amount, false, 'ORDER_PAY', $orderNo, 'order-pay:'.$orderNo, $userId);
                $paid = ['gift' => 0, 'cash' => 0, 'typed' => (int) $r['typed']];
            }
            DB::table('orders')->insert([
                'order_no' => $orderNo, 'company_id' => $partnerCid, 'type' => 'PACK', 'pack_code' => $pack->code, 'qty' => $qty, 'months' => 0,
                'title' => mb_substr('代客户购买'.$pack->name, 0, 128),
                'list_cents' => $amount, 'credit_cents' => 0, 'payable_cents' => $amount, 'status' => 'PAID',
                'paid_gift_cents' => $paid['gift'], 'paid_cash_cents' => $paid['cash'], 'paid_typed_cents' => $paid['typed'],
                'paid_wallet_code' => $paid['typed'] > 0 ? ($payFrom === 'MAIN' ? null : $payFrom) : null,
                'ext_service' => 'billing-points', 'ext_idem_key' => $extKey, 'ref_type' => 'POINTS_PROXY', 'ref_id' => (string) $customer,
                'breakdown' => json_encode([
                    'pack' => $pack->code, 'meter' => PointsMode::METER, 'amount' => $points, 'qty' => $qty, 'unit_price_cents' => (int) $pack->price_cents,
                    'expires_at' => $expires->toIso8601String(), 'proxy' => ['beneficiary_company_id' => $customer, 'pay_from' => $payFrom],
                ], JSON_UNESCAPED_UNICODE),
                'operator_id' => $userId, 'created_by' => $userId, 'paid_at' => now(), 'fulfilled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pack_instances')->insert([
                'company_id' => $customer, 'pack_code' => $pack->code, 'meter_key' => PointsMode::METER, 'total' => $points, 'used' => 0,
                'source' => 'ORDER', 'order_no' => $orderNo, 'starts_at' => now(), 'expires_at' => $expires,
                'remark' => '服务商代买', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // 佣金只按现金实付（复测 M4）：赠送金、专用钱包付的部分不算；和普通订单 orders.paid_cash_cents 同一口径
            $cash = (int) $paid['cash'];
            if (CommissionService::enabled() && $cash > 0) {
                DB::table('commission_sources')->insertOrIgnore([
                    'source_key' => 'points-proxy:'.$orderNo, 'order_no' => $orderNo, 'line_no' => null, 'order_type' => 'PACK', 'company_id' => $customer,
                    'revenue_type' => 'RESOURCE_PACK', 'paid_cash_cents' => $cash, 'base_ratio_bp' => 10000, 'base_cents' => $cash,
                    'paid_at' => now(), 'status' => 'PENDING', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return DB::table('orders')->where('order_no', $orderNo)->first();
        });
        app(CommissionService::class)->processOrder((string) $order->order_no);

        return $this->presentProxy($order, false);
    }

    /** @return array<string, mixed> */
    private function presentProxy(object $o, bool $duplicate): array
    {
        $b = json_decode((string) $o->breakdown, true) ?: [];

        return [
            'order_no' => $o->order_no, 'status' => $o->status, 'pack_code' => $o->pack_code, 'qty' => (int) $o->qty,
            'points' => (int) ($b['amount'] ?? 0), 'amount_cents' => (int) $o->payable_cents,
            'customer_company_id' => (int) ($b['proxy']['beneficiary_company_id'] ?? 0), 'pay_from' => $b['proxy']['pay_from'] ?? null,
            'expires_at' => $b['expires_at'] ?? null, 'duplicate' => $duplicate,
        ];
    }

    private static function num(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.4F', max(0.0, $v)), '0'), '.');

        return $s === '' ? '0' : $s;
    }
}
