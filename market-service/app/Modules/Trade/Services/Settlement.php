<?php

namespace App\Modules\Trade\Services;

use App\Modules\Core\Services\Outbox;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴结算明细与售后义务（M2 §5.1 第 4 步、§5.5；契约 P7）。全部经 Outbox 外发，失败重试，不阻塞业务。
 * 形状照 billing-service MarketInternalController（MH.md §4）：
 *   pushLine($line)        行交付 → POST settlement-items {items:[{idempotency_key, item_type:SALE, order_no, line_no, partner_subject_id, basis_cents,
 *                          commission_bp, settle_due_at, line_final:true, ...}]}；基数 = 行结算基数（实付 + 平台承担，建单时已作为 settle_basis_cents 给 billing），
 *                          交付前已发生的伙伴责任退款随后补冲回，保证 billing 行恒等式（明细 + 冲回 = 行结算基数）在 line_final 后成立。
 *                          免费 / 自营 / 服务行（MS2 按里程碑推）不推。
 *   hold / release($line, $ref)  售后期内开售后单冻结、售后结束解冻（billing 按 order_no + line_no + hold_ref）
 *   reverse($line, ...)    退款成功后冲回（平台 / 安装器原因的退款不冲伙伴，M1 §5.3）：POST settlement-items/reverse
 *                          {order_no, line_no, refund_no?, basis_cents | ratio_bp, idempotency_key, reason}；行已全退时按 ratio_bp = 10000 冲干净
 *   registerObligation / resolveObligation  P7：伙伴商品成交登记售后义务，售后期满或全退后 resolve
 * 订单号一律传市场订单号（billing 按 ref_id 也认）。
 */
final class Settlement
{
    public function __construct(private readonly Outbox $outbox) {}

    public static function key(object $l, int $milestoneNo = 0, string $type = 'SALE'): string
    {
        return $l->order_no.':'.$l->line_no.':'.$l->owner_partner_id.':'.$milestoneNo.':'.$type;
    }

    /** 行结算基数（建单时给 billing 的 settle_basis_cents）：伙伴行 = 实付 + 平台承担的优惠与补贴；自营行 0 */
    /**
     * 是否伙伴行。market 内部约定：owner_partner_id = 0 表示平台自营（伙伴主体 id 从 1 起，1 是合法伙伴）；
     * 行上有 owner_type 时以它为准。对 billing 一律传 owner_type，不靠 id 魔数（MH.md §6.3）。
     */
    public static function isPartnerLine(object $l): bool
    {
        $t = strtoupper((string) ($l->owner_type ?? ''));

        return $t !== '' ? $t === 'PARTNER' : (int) $l->owner_partner_id > 0;
    }

    public static function basis(object $l): int
    {
        return self::isPartnerLine($l) ? max(0, (int) $l->pay_cents + (int) $l->platform_borne_cents) : 0;
    }

    /** 扣掉已退后的当前结算基数（展示用） */
    public static function base(object $l): int
    {
        return max(0, self::basis($l) - (int) $l->refunded_cents);
    }

    public function pushLine(object $l): void
    {
        if (! self::isPartnerLine($l) || $l->settle_pushed_at !== null || self::basis($l) <= 0 || $l->fulfill_type === 'SERVICE') {
            return; // 服务行按里程碑由 MS2 推（M2 §5.4）
        }
        $delivered = Clock::parse((string) ($l->delivered_at ?? Clock::ts())) ?? Clock::now();
        $item = [
            'idempotency_key' => self::key($l), 'item_type' => 'SALE', 'order_no' => $l->order_no, 'market_order_no' => $l->order_no, 'line_no' => (int) $l->line_no,
            'partner_subject_id' => (int) $l->owner_partner_id, 'membership_id' => $l->listing_role_id !== null ? (int) $l->listing_role_id : null,
            // ME：带上伙伴企业号，billing 据此落伙伴结算档案 settlement_partners.partner_company_id（伙伴端按企业号看结算）；下单时的账单行不带
            'partner_company_id' => ($pc = (int) DB::table('mkt_products')->where('id', $l->product_id)->value('owner_company_id')) > 0 ? $pc : null,
            'product_id' => (int) $l->product_id, 'basis_cents' => self::basis($l), 'commission_bp' => (int) $l->commission_bp,
            'bundle_id' => $l->bundle_product_id !== null ? (int) $l->bundle_product_id : null, 'discount_bearer' => $l->discount_bearer, 'retention_flag' => false,
            'settle_due_at' => $delivered->addDays((int) $l->after_sale_days)->format('Y-m-d H:i:s'), 'settle_mode' => $l->settle_mode,
            'line_final' => true, // 软件行只推这一条
        ];
        $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'items', 'items' => [$item]], 'stl:'.self::key($l));
        DB::table('mkt_order_lines')->where('id', $l->id)->update(['settle_pushed_at' => Clock::ts(), 'updated_at' => now()]);
        // 交付前已成功的伙伴责任退款：明细推出去之后补冲回（outbox 按 id 顺序发）
        $pre = 0;
        foreach (DB::table('mkt_refunds')->where('order_no', $l->order_no)->where('status', 'SUCCESS')->where('responsible', '<>', 'PLATFORM')->where('source', '<>', 'COMPENSATION')->get() as $r) {
            foreach (Clock::decode($r->lines) ?? [] as $p) {
                $pre += (int) ($p['line_no'] ?? 0) === (int) $l->line_no ? max(0, (int) ($p['amount_cents'] ?? 0)) : 0;
            }
        }
        if ($pre > 0) {
            $this->reverse(DB::table('mkt_order_lines')->where('id', $l->id)->first(), $pre, 'pre:'.$l->order_no, '交付前退款冲回');
        }
    }

    public function hold(object $l, string $ref): void
    {
        if ($l->settle_pushed_at !== null) {
            $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'hold', 'body' => ['order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'hold_ref' => mb_substr($ref, 0, 64)]],
                'stlh:'.self::key($l).':'.$ref);
        }
    }

    public function release(object $l, string $ref): void
    {
        if ($l->settle_pushed_at !== null) {
            $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'release', 'body' => ['order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'hold_ref' => mb_substr($ref, 0, 64)]],
                'stlr:'.self::key($l).':'.$ref);
        }
    }

    /**
     * 退款成功后冲回（MH.md §3 第 6 条：billing 不自动冲，由 market 调）。还没推明细的行不发：推明细时会把交付前的退款一起补冲。
     * 先行赔付（K5）不走这里，走 recoverCompensation（同一笔赔付不能再普通冲回，否则重复追）。
     */
    public function reverse(object $l, int $amountCents, string $refundKey, string $reason, string $refundNo = ''): void
    {
        if (! self::isPartnerLine($l) || $l->settle_pushed_at === null || $amountCents <= 0 || self::basis($l) <= 0) {
            return;
        }
        $full = (int) $l->refunded_cents >= (int) $l->pay_cents;
        $body = ['order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'idempotency_key' => 'rv:'.$refundKey.':'.$l->line_no, 'reason' => mb_substr($reason, 0, 255)]
            + ($full ? ['ratio_bp' => 10000] : ['basis_cents' => min($amountCents, self::basis($l))])
            + ($refundNo !== '' ? ['refund_no' => $refundNo] : []);
        $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'reverse', 'body' => $body], 'stlv:'.$refundKey.':'.$l->line_no);
    }

    /**
     * K5 先行赔付向伙伴追偿（MH.md §6.1 第 2 条）：POST settlement-items/compensation-recover
     * {idempotency_key: cp:<赔付单号>:<行>, amount_cents, compensation_no, order_no, line_no, reason}。与明细是否已推无关；
     * billing 登记 COMPENSATION 欠款，按 抵后两期 → 保证金 → 应付平台款 → 违约账单 追。
     */
    public function recoverCompensation(object $l, int $amountCents, string $compNo, string $reason): void
    {
        if (! self::isPartnerLine($l) || $amountCents <= 0) {
            return;
        }
        $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'compensation_recover', 'body' => [
            'idempotency_key' => 'cp:'.$compNo.':'.$l->line_no, 'amount_cents' => $amountCents, 'compensation_no' => $compNo,
            'order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'reason' => mb_substr($reason, 0, 255),
        ]], 'stlc:'.$compNo.':'.$l->line_no);
    }

    public function registerObligation(object $l, ?string $uid = null): void
    {
        if (! self::isPartnerLine($l) || $l->listing_role_id === null) {
            return;
        }
        $this->outbox->enqueue('PARTNER_OBLIGATION', ['op' => 'register', 'line_id' => (int) $l->id, 'body' => [
            'membership_id' => (int) $l->listing_role_id, 'kind' => 'MARKET', 'ref' => 'mkt:'.$l->order_no.':'.$l->line_no, 'owner' => 'market-service',
            'title' => '应用市场订单 '.$l->order_no.' 第 '.$l->line_no.' 行售后义务',
            'deadline_at' => Clock::now()->addDays(30 + (int) $l->after_sale_days)->format('Y-m-d H:i:s'),
        ]], $uid ?? 'obl:'.$l->order_no.':'.$l->line_no);
    }

    public function resolveObligation(object $l, string $note): void
    {
        if (! self::isPartnerLine($l) || $l->listing_role_id === null) {
            return;
        }
        $this->outbox->enqueue('PARTNER_OBLIGATION', ['op' => 'resolve', 'line_id' => (int) $l->id, 'note' => $note], 'oblr:'.$l->order_no.':'.$l->line_no);
    }
}
