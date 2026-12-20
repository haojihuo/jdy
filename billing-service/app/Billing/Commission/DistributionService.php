<?php

namespace App\Billing\Commission;

use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 官网 Q4 · 商品分销佣金（product/29 J6；口径见 product/site-handoff/Q4-分销接口.md §6）。钱只在 billing 算（J8）。
 *
 * 计算顺序（每个订单行，四舍五入到分 half-up）：
 *   结算基数 B = settle_basis_cents → 平台抽成 P = round(B × commission_bp) → 卖家到手 N = B − P → 分销佣金 D = round(N × dist_rate_bp)。
 *   D 从卖家到手里扣：分销人拿 D（V2 佣金明细，revenue_type = DISTRIBUTION，冷静期 / 月结 / 双审入推广收益钱包全部复用），
 *   卖家结算单里多一条 DIST_DEDUCT 代扣行（basis 0、commission +D、amount −D，满足「净额 + 佣金 = 基数」）。平台实得 P 不变。
 *
 * 1. capture（付款事务内）：订单行带了分销人 + 比例快照 → 记计提来源 commission_sources（source_key = dist:{订单}:{行}，唯一 → 每行只记一次）。
 *    paid_cash_cents 对 DISTRIBUTION 来源记的是**这一行的实付合计**（现金 + 赠送金 + 钱包），退款按「累计已退 / 实付」比例冲；refunded_cash_cents 同理记累计已退合计。
 * 2. 计提（CommissionService::processOne 分支）：问 partner 分销人是否正常、挂哪个企业 → 写分销人明细 + 卖家代扣行（同一事务）。
 *    卖家代扣行先是 WAITING，冷静期满且该行卖家的销售明细已到期 / 已出单 / 已结后才转 DUE 进卖家结算单（sweep，避免先扣后收）。
 * 3. 退款（CommissionService::onRefund 分支，退款审批事务内）：按累计退款比例算应冲总额（全退 = D，不留尾差），本次冲 = 应冲 − 已冲；
 *    分销人侧未出账原地调减、已出账 / 已结追偿（CLAWBACK）；卖家侧镜像：代扣行未出单原地调减、已出单 / 已结补正数冲回行进下一期。
 * 4. 对账：identityIssues()——每行 Σ分销人净额 + Σ卖家代扣 = 0，0 ≤ 分销人净额 ≤ D，只有伙伴行有分销且分销人 ≠ 卖家。
 */
class DistributionService
{
    public const TYPE = 'DISTRIBUTION';

    public const DEDUCT = 'DIST_DEDUCT';

    /** product_kind（market product_type[:template_subtype]，大写）→ 平台官方主题 / 区块 */
    public const SITE_KINDS = ['TEMPLATE:SITE_THEME', 'TEMPLATE:SITE_SECTION'];

    private static ?bool $hasColumns = null;

    public function __construct(private readonly DistributionClient $client) {}

    public static function enabled(): bool
    {
        return (bool) config('billing.commission.distribution_enabled', true);
    }

    public static function maxRateBp(): int
    {
        return max(0, min(3000, (int) config('billing.commission.distribution_max_rate_bp', 3000)));
    }

    public static function key(string $orderNo, int $lineNo): string
    {
        return 'dist:'.$orderNo.':'.$lineNo;
    }

    /** round(a × b / c)，half-up，非负 */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        if ($a <= 0 || $b <= 0 || $c <= 0) {
            return 0;
        }

        return intdiv(2 * $a * $b + $c, 2 * $c);
    }

    /** @return array{0:int, 1:int} [平台抽成 P, 卖家到手 N]，P 的算法与卖家结算明细（SettlementService::ingestOne）一致 */
    public static function sellerNet(int $basis, int $commissionBp): array
    {
        $p = CommissionService::bp($basis, max(0, min(10000, $commissionBp)));

        return [$p, max(0, $basis - $p)];
    }

    /** 预估分销佣金（展示 / 对账上界用） */
    public static function estimate(int $basis, int $commissionBp, int $rateBp): int
    {
        return CommissionService::bp(self::sellerNet($basis, $commissionBp)[1], $rateBp);
    }

    private static function columnsReady(): bool
    {
        return self::$hasColumns ??= Schema::hasColumn('market_order_lines', 'distributor_partner_id') && Schema::hasColumn('commission_sources', 'subject_id');
    }

    /**
     * MarketOrderService::normalizeLines 挂点：校验并取出 market 建单体里的分销字段（只在有值时带）。
     * 只有伙伴行能带分销人；分销人 ≠ 卖家；比例 0–上限 的整百数（J6：整数百分比）。不合格 422 INVALID_LINES。
     *
     * @param  array<string, mixed>  $l
     * @return array<string, mixed>
     */
    public static function lineFields(array $l, string $ownerType, ?int $owner, int $lineNo): array
    {
        if (! self::columnsReady()) {
            return [];
        }
        $kind = isset($l['product_kind']) && trim((string) $l['product_kind']) !== '' ? mb_substr(strtoupper(trim((string) $l['product_kind'])), 0, 40) : null;
        $out = ['product_kind' => $kind, 'distributor_partner_id' => null, 'distributor_company_id' => null, 'dist_rate_bp' => null];
        $dist = (int) ($l['distributor_partner_id'] ?? 0);
        if ($dist <= 0) {
            return $out;
        }
        if ($ownerType !== 'PARTNER') {
            throw BillingException::invalid('INVALID_LINES', '平台官方商品不开商品分销', ['line_no' => $lineNo]);
        }
        if ($owner !== null && $dist === $owner) {
            throw BillingException::invalid('INVALID_LINES', '卖家不能分销自己的商品', ['line_no' => $lineNo]);
        }
        $bp = $l['dist_rate_bp'] ?? null;
        if (! is_numeric($bp) || (int) $bp != $bp || (int) $bp < 0 || (int) $bp > self::maxRateBp() || (int) $bp % 100 !== 0) {
            throw BillingException::invalid('INVALID_LINES', '分销比例要是 0–'.intdiv(self::maxRateBp(), 100).'% 的整数百分比（dist_rate_bp 整百）', ['line_no' => $lineNo]);
        }
        $out['distributor_partner_id'] = $dist;
        $out['distributor_company_id'] = (int) ($l['distributor_company_id'] ?? 0) > 0 ? (int) $l['distributor_company_id'] : null;
        $out['dist_rate_bp'] = (int) $bp;

        return $out;
    }

    /** 平台自营行的推荐分佣类型：官方主题 / 区块 → OFFICIAL_SITE_THEME，其他 → OFFICIAL_APP（原行为） */
    public static function officialType(object $line): string
    {
        $kind = strtoupper((string) ($line->product_kind ?? ''));

        return in_array($kind, self::SITE_KINDS, true) ? 'OFFICIAL_SITE_THEME' : 'OFFICIAL_APP';
    }

    // ---------------- 1. 付款事务内记来源 ----------------

    public function capture(string $orderNo): int
    {
        if (! self::enabled() || ! self::columnsReady()) {
            return 0;
        }
        $o = DB::table('orders')->where('order_no', $orderNo)->first();
        if ($o === null || $o->status !== 'PAID' || ! in_array($o->type, CommissionService::MARKET_TYPES, true)) {
            return 0;
        }
        $paidAt = $o->paid_at ? Carbon::parse($o->paid_at) : now();
        $n = 0;
        foreach (DB::table('market_order_lines')->where('order_no', $o->order_no)->where('distributor_partner_id', '>', 0)->orderBy('line_no')->get() as $l) {
            $dist = (int) $l->distributor_partner_id;
            $rate = min(self::maxRateBp(), (int) $l->dist_rate_bp);
            if ($l->owner_type !== 'PARTNER' || $dist === (int) $l->owner_partner_id || $rate <= 0) {
                continue;
            }
            $paid = (int) $l->paid_cash_cents + (int) $l->paid_gift_cents + (int) $l->paid_typed_cents;
            [, $net] = self::sellerNet((int) $l->settle_basis_cents, (int) ($l->commission_bp ?? 0));
            if ($net <= 0 || $paid <= 0) {
                continue;
            }
            $n += DB::table('commission_sources')->insertOrIgnore([
                'source_key' => self::key($o->order_no, (int) $l->line_no), 'order_no' => $o->order_no, 'line_no' => (int) $l->line_no,
                'order_type' => $o->type, 'company_id' => (int) $o->company_id, 'revenue_type' => self::TYPE,
                'paid_cash_cents' => $paid, 'base_ratio_bp' => 10000, 'base_cents' => $net, 'paid_at' => $paidAt,
                'subject_id' => $dist, 'partner_company_id' => $l->distributor_company_id !== null ? (int) $l->distributor_company_id : null, 'rate_bp' => $rate,
                'status' => 'PENDING', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $n;
    }

    // ---------------- 2. 计提 ----------------

    /**
     * 计提前检查（事务外，可能调 partner）。
     *
     * @return array{retry?:string, skip?:string, company?:?int}
     */
    public function check(object $src): array
    {
        $line = DB::table('market_order_lines')->where('order_no', $src->order_no)->where('line_no', (int) $src->line_no)->first();
        if ($line === null) {
            return ['skip' => 'line_missing'];
        }
        $sid = (int) $src->subject_id;
        if ($sid <= 0) {
            return ['skip' => 'no_subject'];
        }
        if ($line->owner_type !== 'PARTNER' || $sid === (int) $line->owner_partner_id) {
            return ['skip' => 'self_distribution'];
        }
        $sub = $this->client->subject($sid);
        if ($sub === null) {
            return ['retry' => 'partner-service 不可用（分销人状态）'];
        }
        if (empty($sub['active'])) {
            return ['skip' => mb_substr('subject_inactive'.(! empty($sub['reason']) ? ':'.$sub['reason'] : ''), 0, 48)];
        }
        $company = (int) ($sub['partner_company_id'] ?? 0) > 0 ? (int) $sub['partner_company_id'] : ($src->partner_company_id !== null ? (int) $src->partner_company_id : null);
        if ($company !== null && $company === (int) $src->company_id) {
            return ['skip' => 'self_purchase'];
        }

        return ['company' => $company];
    }

    /** 写分销人明细 + 卖家代扣行（同一事务；幂等：来源只从 PENDING 走一次，明细 / 代扣行幂等键唯一） */
    public function accrue(int $id, ?int $company): string
    {
        return DB::transaction(function () use ($id, $company) {
            $src = DB::table('commission_sources')->where('id', $id)->lockForUpdate()->first();
            if ($src === null || $src->status !== 'PENDING') {
                return 'noop';
            }
            $line = DB::table('market_order_lines')->where('order_no', $src->order_no)->where('line_no', (int) $src->line_no)->lockForUpdate()->first();
            $base = (int) $src->base_cents;
            $paid = (int) $src->paid_cash_cents;
            $refunded = (int) $src->refunded_cash_cents;
            if ($refunded > 0) {
                $base = $refunded >= $paid ? 0 : $base - self::mulDiv($base, $refunded, $paid);
            }
            $rate = (int) $src->rate_bp;
            $amount = CommissionService::bp($base, $rate);
            if ($line === null || $amount <= 0) {
                DB::table('commission_sources')->where('id', $id)->update(['status' => 'SKIPPED', 'skip_reason' => $base <= 0 ? 'refunded' : 'zero_amount', 'updated_at' => now()]);

                return 'skipped';
            }
            $paidAt = Carbon::parse($src->paid_at);
            $coolingEnds = $paidAt->copy()->addDays((int) config('billing.commission.cooling_days', 15));
            $itemNo = Ids::make('CM');
            DB::table('commission_items')->insert([
                'item_no' => $itemNo, 'idempotency_key' => $src->source_key, 'item_type' => 'ACCRUAL', 'source_key' => $src->source_key,
                'subject_id' => (int) $src->subject_id, 'partner_company_id' => $company, 'binding_id' => null,
                'company_id' => (int) $src->company_id, 'order_no' => $src->order_no, 'line_no' => (int) $src->line_no,
                'revenue_type' => self::TYPE, 'tier_code' => 'DIST', 'tier_source' => 'seller', 'rule_version' => 0,
                'rate_bp' => $rate, 'base_cents' => $base, 'amount_cents' => $amount, 'original_cents' => $amount, 'reversed_cents' => 0,
                'status' => $coolingEnds->lte(now()) ? 'DUE' : 'PENDING', 'paid_at' => $paidAt, 'cooling_ends_at' => $coolingEnds,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $itemId = (int) DB::table('commission_items')->where('item_no', $itemNo)->value('id');
            $sellerCompany = $line->partner_company_id ?? DB::table('settlement_partners')->where('partner_subject_id', (int) $line->owner_partner_id)->value('partner_company_id');
            $market = DB::table('orders')->where('order_no', $src->order_no)->value('ref_id');
            DB::table('partner_settlement_items')->insert([
                'item_no' => Ids::make('SI'), 'idempotency_key' => $src->source_key, 'partner_subject_id' => (int) $line->owner_partner_id,
                'partner_company_id' => $sellerCompany !== null ? (int) $sellerCompany : null,
                'order_no' => $src->order_no, 'market_order_no' => $market, 'line_no' => (int) $src->line_no, 'product_id' => $line->product_id,
                'item_type' => self::DEDUCT, 'basis_cents' => 0, 'commission_bp' => $rate, 'commission_cents' => $amount, 'amount_cents' => -$amount,
                'status' => 'WAITING', 'settle_due_at' => $coolingEnds, 'settle_mode' => $line->settle_mode ?: 'RESALE',
                'note' => mb_substr('分销佣金代扣：分销人 #'.(int) $src->subject_id.'，比例 '.($rate / 100).'%，佣金明细 '.$itemNo, 0, 255),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('commission_sources')->where('id', $id)->update(['status' => 'ACCRUED', 'item_id' => $itemId, 'partner_company_id' => $company, 'last_error' => null, 'updated_at' => now()]);

            return 'accrued';
        });
    }

    /**
     * 卖家代扣行 WAITING → DUE：冷静期满（settle_due_at 到）且该行卖家的销售明细已到期 / 已出单 / 已结（先收后扣）。
     * billing:commission run（processPending）每次顺带跑。
     */
    public function sweep(int $limit = 500): int
    {
        $n = 0;
        $rows = DB::table('partner_settlement_items')->where('item_type', self::DEDUCT)->where('status', 'WAITING')
            ->where('settle_due_at', '<=', now())->orderBy('id')->limit($limit)->get();
        foreach ($rows as $d) {
            $ready = DB::table('partner_settlement_items')->where('order_no', $d->order_no)->where('line_no', $d->line_no)
                ->where('partner_subject_id', $d->partner_subject_id)->whereIn('item_type', ['SALE', 'RETENTION'])
                ->whereIn('status', ['DUE', 'IN_STATEMENT', 'SETTLED'])->exists();
            if ($ready) {
                $n += DB::table('partner_settlement_items')->where('id', $d->id)->where('status', 'WAITING')->update(['status' => 'DUE', 'updated_at' => now()]);
            }
        }

        return $n;
    }

    // ---------------- 3. 退款 ----------------

    /**
     * 市场退款审批通过（MarketRefundService::review 事务内，行上 refunded_* 已加好）→ 按累计退款比例冲分销佣金，卖家代扣同步。
     * 幂等：(source_key, refund_ref) 只处理一次。
     */
    public function onLineRefund(string $orderNo, int $lineNo, string $refundRef): void
    {
        $key = self::key($orderNo, $lineNo);
        $src = DB::table('commission_sources')->where('source_key', $key)->lockForUpdate()->first();
        if ($src === null || DB::table('commission_refunds')->where('source_key', $key)->where('refund_ref', $refundRef)->exists()) {
            return;
        }
        $line = DB::table('market_order_lines')->where('order_no', $orderNo)->where('line_no', $lineNo)->first();
        if ($line === null) {
            return;
        }
        $paid = (int) $src->paid_cash_cents;
        $refunded = (int) $line->refunded_cash_cents + (int) $line->refunded_gift_cents + (int) $line->refunded_typed_cents;
        $delta = max(0, $refunded - (int) $src->refunded_cash_cents);
        DB::table('commission_sources')->where('id', $src->id)->update(['refunded_cash_cents' => $refunded, 'updated_at' => now()]);
        $rec = ['source_key' => $key, 'refund_ref' => mb_substr($refundRef, 0, 64), 'refund_cash_cents' => $delta, 'created_at' => now()];
        $item = $src->status === 'ACCRUED' && $src->item_id ? DB::table('commission_items')->where('id', $src->item_id)->lockForUpdate()->first() : null;
        if ($item === null) {
            DB::table('commission_refunds')->insert($rec + ['mode' => in_array($src->status, ['PENDING', 'ERROR'], true) ? 'BEFORE_ACCRUAL' : 'NONE']);

            return;
        }
        $original = (int) $item->original_cents;
        // 计提前已退的部分（BEFORE_ACCRUAL）已经从基数里扣过：只按计提之后的退款、相对计提时剩余的实付算比例
        $r0 = (int) DB::table('commission_refunds')->where('source_key', $key)->where('mode', 'BEFORE_ACCRUAL')->sum('refund_cash_cents');
        $target = ($paid - $r0 <= 0 || $refunded >= $paid) ? $original : self::mulDiv($original, max(0, $refunded - $r0), $paid - $r0);
        $cut = min($target, $original) - (int) $item->reversed_cents;
        if ($cut <= 0) {
            DB::table('commission_refunds')->insert($rec + ['mode' => 'NONE', 'item_id' => $item->id]);

            return;
        }
        if (in_array($item->status, ['PENDING', 'DUE'], true)) {
            $amount = (int) $item->amount_cents - $cut;
            DB::table('commission_items')->where('id', $item->id)->update([
                'amount_cents' => $amount, 'reversed_cents' => (int) $item->reversed_cents + $cut,
                'status' => $amount <= 0 ? 'VOID' : $item->status, 'updated_at' => now(),
            ]);
            DB::table('commission_refunds')->insert($rec + ['mode' => 'IN_PLACE', 'commission_cents' => $cut, 'item_id' => $item->id]);
        } else {
            $no = Ids::make('CM');
            DB::table('commission_items')->insert([
                'item_no' => $no, 'idempotency_key' => mb_substr('cb:'.$key.':'.$refundRef, 0, 160), 'item_type' => 'CLAWBACK', 'source_key' => $key,
                'parent_item_id' => $item->id, 'subject_id' => $item->subject_id, 'partner_company_id' => $item->partner_company_id, 'binding_id' => null,
                'company_id' => $item->company_id, 'order_no' => $item->order_no, 'line_no' => $item->line_no, 'revenue_type' => self::TYPE,
                'tier_code' => $item->tier_code, 'tier_source' => $item->tier_source, 'rule_version' => 0, 'rate_bp' => $item->rate_bp,
                'base_cents' => 0, 'amount_cents' => -$cut, 'original_cents' => -$cut, 'reversed_cents' => 0, 'status' => 'DUE',
                'paid_at' => now(), 'cooling_ends_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('commission_items')->where('id', $item->id)->update(['reversed_cents' => (int) $item->reversed_cents + $cut, 'updated_at' => now()]);
            DB::table('commission_refunds')->insert($rec + ['mode' => 'CLAWBACK', 'commission_cents' => $cut, 'item_id' => $item->id,
                'clawback_item_id' => DB::table('commission_items')->where('item_no', $no)->value('id')]);
        }
        $this->mirrorSeller($key, $cut, $refundRef);
    }

    /** 卖家代扣同步冲回：未出单原地调减（到 0 作废），已出单 / 已结补一条正数冲回行进下一期；被异议裁定作废的代扣（平台已承担）不再退给卖家 */
    private function mirrorSeller(string $key, int $cut, string $refundRef): void
    {
        $d = DB::table('partner_settlement_items')->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($d === null) {
            return;
        }
        if ($d->statement_id === null && in_array($d->status, ['WAITING', 'PENDING', 'DUE', 'ON_HOLD'], true)) {
            $commission = (int) $d->commission_cents - $cut;
            $void = $commission <= 0;
            DB::table('partner_settlement_items')->where('id', $d->id)->update([
                'commission_cents' => $void ? 0 : $commission, 'amount_cents' => $void ? 0 : -$commission,
                'status' => $void ? 'VOID' : $d->status, 'updated_at' => now(),
            ]);

            return;
        }
        if ($d->status === 'VOID') {
            return;
        }
        DB::table('partner_settlement_items')->insert([
            'item_no' => Ids::make('SI'), 'idempotency_key' => mb_substr('dist-rev:'.$key.':'.$refundRef, 0, 191), 'partner_subject_id' => $d->partner_subject_id,
            'partner_company_id' => $d->partner_company_id, 'order_no' => $d->order_no, 'market_order_no' => $d->market_order_no, 'line_no' => $d->line_no,
            'product_id' => $d->product_id, 'item_type' => self::DEDUCT, 'basis_cents' => 0, 'commission_bp' => $d->commission_bp,
            'commission_cents' => -$cut, 'amount_cents' => $cut, 'status' => 'DUE', 'settle_due_at' => now(), 'parent_item_id' => $d->id,
            'settle_mode' => $d->settle_mode, 'note' => mb_substr('分销佣金代扣冲回（'.$refundRef.'）', 0, 255), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ---------------- 4. 对账 / 汇总 ----------------

    /**
     * 分销恒等式（Reconciler::checkSettlement 合并；平台级，只告警）。
     *
     * @return list<array<string, mixed>>
     */
    public function identityIssues(int $max = 20): array
    {
        if (! self::columnsReady()) {
            return [];
        }
        $dist = DB::table('commission_items')->where('revenue_type', self::TYPE)->groupBy('source_key')
            ->select('source_key', DB::raw('SUM(amount_cents) as s'))->pluck('s', 'source_key');
        $ded = DB::table('partner_settlement_items')->where('item_type', self::DEDUCT)->groupBy('order_no', 'line_no')
            ->select('order_no', 'line_no', DB::raw('SUM(amount_cents) as s'))->get()->keyBy(fn ($r) => self::key((string) $r->order_no, (int) $r->line_no));
        $bad = [];
        $seen = [];
        foreach (DB::table('commission_sources')->where('revenue_type', self::TYPE)->where('status', 'ACCRUED')->orderBy('id')->cursor() as $s) {
            $seen[$s->source_key] = true;
            $net = (int) ($dist[$s->source_key] ?? 0);
            $seller = (int) ($ded[$s->source_key]->s ?? 0);
            $cap = CommissionService::bp((int) $s->base_cents, (int) $s->rate_bp);
            $line = DB::table('market_order_lines')->where('order_no', $s->order_no)->where('line_no', (int) $s->line_no)->first();
            $selfOrPlatform = $line === null || $line->owner_type !== 'PARTNER' || (int) $line->owner_partner_id === (int) $s->subject_id;
            if ($net + $seller !== 0 || $net < 0 || $net > $cap || $selfOrPlatform) {
                $bad[] = ['source_key' => $s->source_key, 'distributor_cents' => $net, 'seller_deduct_cents' => $seller, 'cap_cents' => $cap, 'line_ok' => ! $selfOrPlatform];
                if (count($bad) >= $max) {
                    break;
                }
            }
        }
        // 有代扣却没有已计提来源（不该出现）
        foreach ($ded as $k => $r) {
            if (! isset($seen[$k]) && (int) $r->s !== 0 && count($bad) < $max) {
                $bad[] = ['source_key' => $k, 'distributor_cents' => (int) ($dist[$k] ?? 0), 'seller_deduct_cents' => (int) $r->s, 'orphan_deduct' => true];
            }
        }

        return $bad === [] ? [] : [['check' => 'distribution_identity', 'items' => $bad]];
    }

    /** @return array<string, mixed> 分销人的分销佣金汇总（伙伴端分销中心） */
    public function subjectSummary(int $subject): array
    {
        $q = fn () => DB::table('commission_items')->where('subject_id', $subject)->where('revenue_type', self::TYPE);
        $by = $q()->groupBy('status')->select('status', DB::raw('SUM(amount_cents) as s'), DB::raw('COUNT(*) as c'))->get()->keyBy('status');
        $sum = fn (string $st) => (int) ($by[$st]->s ?? 0);

        return [
            'subject_id' => $subject,
            'cooling_cents' => $sum('PENDING'), 'due_cents' => $sum('DUE'), 'in_statement_cents' => $sum('IN_STATEMENT'), 'settled_cents' => $sum('SETTLED'),
            'clawback_cents' => -(int) $q()->where('item_type', 'CLAWBACK')->sum('amount_cents'),
            'reversed_cents' => (int) $q()->where('item_type', 'ACCRUAL')->sum('reversed_cents'),
            'accrued_cents' => (int) $q()->where('item_type', 'ACCRUAL')->sum('original_cents'),
            'items' => (int) $q()->where('item_type', 'ACCRUAL')->count(),
            'cooling_days' => (int) config('billing.commission.cooling_days', 15),
            'enabled' => self::enabled(),
        ];
    }

    /** @return array<string, mixed> 平台「分销」报表的资金部分 */
    public function report(?string $from = null, ?string $to = null): array
    {
        $items = fn () => DB::table('commission_items')->where('revenue_type', self::TYPE)
            ->when($from, fn ($q) => $q->where('paid_at', '>=', Carbon::parse($from)))
            ->when($to, fn ($q) => $q->where('paid_at', '<', Carbon::parse($to)->addDay()));
        $byDistributor = $items()->groupBy('subject_id')->select('subject_id',
            DB::raw("SUM(CASE WHEN item_type = 'ACCRUAL' THEN original_cents ELSE 0 END) as accrued"),
            DB::raw("SUM(CASE WHEN item_type = 'ACCRUAL' THEN reversed_cents ELSE 0 END) as reversed"),
            DB::raw('SUM(amount_cents) as net'),
            DB::raw("SUM(CASE WHEN status = 'SETTLED' THEN amount_cents ELSE 0 END) as settled"))
            ->orderByDesc('accrued')->limit(200)->get()
            ->map(fn ($r) => ['subject_id' => (int) $r->subject_id, 'accrued_cents' => (int) $r->accrued, 'reversed_cents' => (int) $r->reversed,
                'net_cents' => (int) $r->net, 'settled_cents' => (int) $r->settled])->all();
        $bySeller = DB::table('partner_settlement_items')->where('item_type', self::DEDUCT)
            ->when($from, fn ($q) => $q->where('created_at', '>=', Carbon::parse($from)))
            ->when($to, fn ($q) => $q->where('created_at', '<', Carbon::parse($to)->addDay()))
            ->groupBy('partner_subject_id')->select('partner_subject_id', DB::raw('SUM(amount_cents) as s'),
                DB::raw("SUM(CASE WHEN status = 'VOID' THEN amount_cents ELSE 0 END) as absorbed"))
            ->limit(200)->get()
            ->map(fn ($r) => ['seller_subject_id' => (int) $r->partner_subject_id, 'deducted_cents' => -(int) $r->s, 'platform_absorbed_cents' => -(int) $r->absorbed])->all();
        $issues = $this->identityIssues();

        return [
            'totals' => [
                'accrued_cents' => (int) $items()->where('item_type', 'ACCRUAL')->sum('original_cents'),
                'net_cents' => (int) $items()->sum('amount_cents'),
                'settled_cents' => (int) $items()->where('status', 'SETTLED')->sum('amount_cents'),
                'sources_pending' => (int) DB::table('commission_sources')->where('revenue_type', self::TYPE)->whereIn('status', ['PENDING', 'ERROR'])->count(),
            ],
            'by_distributor' => $byDistributor,
            'by_seller' => $bySeller,
            'identity_ok' => $issues === [],
            'identity_issues' => $issues === [] ? [] : $issues[0]['items'],
        ];
    }
}
