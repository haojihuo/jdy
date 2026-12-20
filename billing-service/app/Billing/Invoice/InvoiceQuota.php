<?php

namespace App\Billing\Invoice;

use App\Billing\Market\MarketOrderService;
use Illuminate\Support\Facades\DB;

/**
 * 可开票额度（product/06 §2.5，规则全部来自平台开票配置）。
 *
 * 两种口径，互斥（同一时间只认一种，系统卡住不能两头都开）：
 *   按消费开（默认）：每张已支付订单的「现金实付」部分（赠送金默认不开，配置可放开）；
 *       应用市场订单只算「平台开票」的行，服务商自己开票的行平台不开（二清红线：平台是唯一开票方，但不替合作伙伴开）；
 *       违约金单不开；减去该订单的退款（含审核中的，即冻结）。
 *   按充值开：每张已入账的充值单金额，减去该充值单的退款。
 * 每个来源：剩余可开 = 净额 − 已占用（待审核 / 待开票 / 已开票的申请里用到的）；
 * 已开票金额 > 净额（开票后又退了款）→ 记为「需红冲」，这部分额度冻结，直到平台红冲。
 * 只看 apply_within_days 天内支付 / 入账的来源。
 */
class InvoiceQuota
{
    public const ORDER_TYPE_LABELS = [
        'NEW' => '开通套餐', 'RENEW' => '套餐续费', 'UPGRADE' => '套餐升级', 'DOWNGRADE' => '套餐降级', 'PACK' => '点数包 / 资源包',
        'MARKET' => '应用市场订单', 'MARKET_RENEW' => '应用市场续费', 'MARKET_ADDON' => '应用市场加购', 'MARKET_PROMO' => '市场推广位',
    ];

    private const DEAD_REFUND = ['REJECTED', 'FAILED', 'CANCELLED', 'CLOSED'];

    public static function category(string $orderType): string
    {
        return match (true) {
            in_array($orderType, ['NEW', 'RENEW', 'UPGRADE', 'DOWNGRADE'], true) => 'plan',
            $orderType === 'PACK' => 'pack',
            in_array($orderType, MarketOrderService::TYPES, true) => 'market',
            default => 'other',
        };
    }

    /**
     * 本企业所有来源（含已开完的），按支付时间倒序。
     *
     * @param  array<string, mixed>  $s  开票配置
     * @param  list<string>|null  $onlyNos  只算这些单号（提交申请时用）
     * @return list<array<string, mixed>>
     */
    public function sources(int $companyId, array $s, ?array $onlyNos = null): array
    {
        $basis = InvoiceSettings::basis($s);
        $since = now()->subDays(max(1, (int) $s['apply_within_days']));
        $rows = $basis === 'RECHARGE' ? $this->rechargeRows($companyId, $since, $onlyNos) : $this->orderRows($companyId, $s, $since, $onlyNos);
        if ($rows === []) {
            return [];
        }
        $type = $basis === 'RECHARGE' ? 'RECHARGE' : 'ORDER';
        $nos = array_column($rows, 'source_no');
        $used = DB::table('invoice_application_items as i')->join('invoice_applications as a', 'a.id', '=', 'i.application_id')
            ->where('i.company_id', $companyId)->where('i.source_type', $type)->whereIn('i.source_no', $nos)->where('i.active', true)
            ->groupBy('i.source_no')
            ->selectRaw("i.source_no, SUM(i.amount_cents) as committed, SUM(CASE WHEN a.status = 'ISSUED' THEN i.amount_cents ELSE 0 END) as issued")
            ->get()->keyBy('source_no');
        $out = [];
        foreach ($rows as $r) {
            $u = $used[$r['source_no']] ?? null;
            $committed = (int) ($u->committed ?? 0);
            $issued = (int) ($u->issued ?? 0);
            $net = max(0, $r['gross_cents'] - $r['refunded_cents']);
            $tax = InvoiceSettings::taxFor($s, $r['category']);
            $out[] = $r + [
                'source_type' => $type,
                'net_cents' => $net,
                'committed_cents' => $committed,
                'issued_cents' => $issued,
                'in_progress_cents' => max(0, $committed - $issued),
                'remaining_cents' => max(0, $net - $committed),
                'red_needed_cents' => max(0, $issued - $net),
                'category_label' => InvoiceSettings::CATEGORIES[$r['category']] ?? $r['category'],
                'item_name' => $tax['item_name'],
                'tax_rate_bp' => $tax['rate_bp'],
            ];
        }

        return $out;
    }

    /** @return array<string, int> 汇总：可开、开票中、已开、需红冲 */
    public function summary(int $companyId, array $s): array
    {
        $src = $this->sources($companyId, $s);

        return [
            'available_cents' => array_sum(array_column($src, 'remaining_cents')),
            'in_progress_cents' => array_sum(array_column($src, 'in_progress_cents')),
            'issued_cents' => array_sum(array_column($src, 'issued_cents')),
            'red_needed_cents' => array_sum(array_column($src, 'red_needed_cents')),
        ];
    }

    /**
     * 口径互斥：本企业还有按另一种口径占用着的（待审核 / 待开票 / 已开票未红冲）申请时，返回那种口径；否则 null。
     */
    public function lockedBasis(int $companyId, array $s): ?string
    {
        $other = InvoiceSettings::basis($s) === 'RECHARGE' ? 'CONSUME' : 'RECHARGE';
        $has = DB::table('invoice_applications')->where('company_id', $companyId)->where('basis', $other)
            ->whereIn('status', ['SUBMITTED', 'APPROVED', 'ISSUED'])->exists();

        return $has ? $other : null;
    }

    /** 某来源的开票后退款：需要红冲多少（平台审核台 / 红冲提示用） */
    public function redNeededFor(int $companyId, string $sourceType, string $sourceNo, array $s): int
    {
        if (($sourceType === 'RECHARGE') !== (InvoiceSettings::basis($s) === 'RECHARGE')) {
            return 0; // 口径已切换：按当时口径的来源不再重算，交平台人工判断
        }
        foreach ($this->sources($companyId, $s, [$sourceNo]) as $r) {
            return (int) $r['red_needed_cents'];
        }

        return 0;
    }

    /** @return list<array<string, mixed>> */
    private function orderRows(int $companyId, array $s, \DateTimeInterface $since, ?array $onlyNos): array
    {
        $gift = (bool) $s['allow_gift'];
        $q = DB::table('orders')->where('company_id', $companyId)->where('status', 'PAID')->where('paid_at', '>=', $since)
            ->whereNotIn('type', ['PENALTY'])->orderByDesc('paid_at')->orderByDesc('id')->limit(500);
        if ($onlyNos !== null) {
            $q->whereIn('order_no', $onlyNos);
        }
        $orders = $q->get(['order_no', 'type', 'title', 'edition_code', 'pack_code', 'paid_cash_cents', 'paid_gift_cents', 'paid_at', 'invoice_status']);
        if ($orders->isEmpty()) {
            return [];
        }
        $nos = $orders->pluck('order_no')->all();
        $walletRefunds = DB::table('refunds')->whereIn('order_no', $nos)->whereNotIn('status', self::DEAD_REFUND)
            ->groupBy('order_no')->selectRaw('order_no, SUM(amount_cents) as s')->pluck('s', 'order_no');
        $marketNos = $orders->filter(fn ($o) => in_array($o->type, MarketOrderService::TYPES, true))->pluck('order_no')->all();
        $lines = $marketNos === [] ? collect() : DB::table('market_order_lines')->whereIn('order_no', $marketNos)->get()->groupBy('order_no');
        $pendingMarket = $marketNos === [] ? collect() : DB::table('market_refunds')->whereIn('order_no', $marketNos)->where('status', 'PENDING')
            ->groupBy('order_no')->selectRaw('order_no, SUM(cash_cents) as c, SUM(gift_cents) as g')->get()->keyBy('order_no');

        $rows = [];
        foreach ($orders as $o) {
            $category = self::category((string) $o->type);
            $partner = 0;
            if ($category === 'market') {
                $gross = 0;
                $refunded = 0;
                foreach ($lines[$o->order_no] ?? [] as $l) {
                    $paid = (int) $l->paid_cash_cents + ($gift ? (int) $l->paid_gift_cents : 0);
                    $back = (int) $l->refunded_cash_cents + ($gift ? (int) $l->refunded_gift_cents : 0);
                    if (strtoupper((string) $l->invoice_issuer_type) !== 'PLATFORM') {
                        $partner += max(0, $paid - $back); // 服务商开票的行：平台不开
                        continue;
                    }
                    $gross += $paid;
                    $refunded += $back;
                }
                $pm = $pendingMarket[$o->order_no] ?? null;
                $refunded += (int) ($pm->c ?? 0) + ($gift ? (int) ($pm->g ?? 0) : 0);
            } else {
                $gross = (int) $o->paid_cash_cents + ($gift ? (int) $o->paid_gift_cents : 0);
                $refunded = 0;
            }
            $refunded += (int) ($walletRefunds[$o->order_no] ?? 0);
            if ($gross <= 0 && $partner <= 0) {
                continue;
            }
            $label = self::ORDER_TYPE_LABELS[$o->type] ?? '订单';
            $rows[] = [
                'source_no' => (string) $o->order_no,
                'category' => $category,
                'title' => trim(($o->title ?: $label).(($o->edition_code || $o->pack_code) && ! $o->title ? '（'.($o->edition_code ?: $o->pack_code).'）' : '')),
                'order_type' => (string) $o->type,
                'paid_at' => $o->paid_at !== null ? \Illuminate\Support\Carbon::parse($o->paid_at)->toIso8601String() : null,
                'gross_cents' => $gross,
                'refunded_cents' => $refunded,
                'partner_cents' => $partner,
                'gift_cents' => $gift ? 0 : (int) $o->paid_gift_cents,
                'order_invoice_status' => (string) $o->invoice_status,
            ];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function rechargeRows(int $companyId, \DateTimeInterface $since, ?array $onlyNos): array
    {
        $q = DB::table('recharges')->where('company_id', $companyId)->where('status', 'PAID')
            ->where(fn ($w) => $w->where('reviewed_at', '>=', $since)->orWhere(fn ($x) => $x->whereNull('reviewed_at')->where('updated_at', '>=', $since)))
            ->orderByDesc('id')->limit(500);
        if ($onlyNos !== null) {
            $q->whereIn('recharge_no', $onlyNos);
        }
        $list = $q->get(['recharge_no', 'amount_cents', 'channel', 'reviewed_at', 'updated_at']);
        if ($list->isEmpty()) {
            return [];
        }
        $refunds = DB::table('refunds')->whereIn('recharge_no', $list->pluck('recharge_no')->all())->whereNotIn('status', self::DEAD_REFUND)
            ->groupBy('recharge_no')->selectRaw('recharge_no, SUM(amount_cents) as s')->pluck('s', 'recharge_no');
        $rows = [];
        foreach ($list as $r) {
            $at = $r->reviewed_at ?? $r->updated_at;
            $rows[] = [
                'source_no' => (string) $r->recharge_no,
                'category' => 'recharge',
                'title' => '钱包充值',
                'order_type' => 'RECHARGE',
                'paid_at' => $at !== null ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null,
                'gross_cents' => (int) $r->amount_cents,
                'refunded_cents' => (int) ($refunds[$r->recharge_no] ?? 0),
                'partner_cents' => 0,
                'gift_cents' => 0,
                'order_invoice_status' => null,
            ];
        }

        return $rows;
    }
}
