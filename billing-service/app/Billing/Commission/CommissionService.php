<?php

namespace App\Billing\Commission;

use App\Billing\AlertService;
use App\Billing\Catalog;
use App\Billing\Support\Ids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 推广佣金计提（契约 product/20 V1、V3；§1 第 3、4 条）。
 *
 * 1. capture（付款事务内，只写库不调外部）：企业付款成功 → 按订单 / 市场订单行记「计提来源」commission_sources（PENDING），
 *    source_key 唯一 → 同一付款只记一次（重复回调、重复支付请求都幂等）。金额只取实付现金：赠送金、套餐券、钱包赠送部分都不进基数（V3）。
 *      订阅 NEW（首次）→ FIRST_PURCHASE；NEW（以前付过）/ RENEW / 付费降级 → RENEWAL；UPGRADE → UPGRADE（订单应付本来就只是差价）；
 *      资源包：算力点包 → AI_POINTS，其他 → RESOURCE_PACK；
 *      市场订单（MARKET / MARKET_RENEW / MARKET_ADDON）逐行：自营行 → OFFICIAL_APP（基数 = 行实付现金）；
 *      伙伴行 → THIRD_PARTY_APP（基数 = 行实付现金 × 平台佣金比例 commission_bp，即平台实际取得的佣金）；
 *      服务类行（fulfill_type = SERVICE）、推广位（MARKET_PROMO）、伙伴年费 / 钱包充值 / 违约金、委托与服务单一律不进。
 * 2. process（事务外，付款后立即跑一次 + billing:commission run 每 5 分钟兜底）：调 partner 查付款时刻的有效推荐归属 + 等级
 *    （tierAt(付款时刻)）→ 取当时生效的规则版本 → 快照等级、比例、版本 → 写佣金明细（PENDING，冷静期 cooling_days 天）。
 *    无归属 / 孤儿 / 解绑 / 付款后才绑定 → SKIPPED（不计提，原因留档）。partner 不通 → 退避重试，超过 retry_hours 标 ERROR。
 * 3. onRefund（退款审批通过的事务内）：冷静期内未出账的明细直接调减（减到 0 = VOID）；已进账单 / 已结算的生成负数追偿明细
 *    CLAWBACK（DUE，下期账单抵扣，不够抵记欠款）。还没计提的来源记下已退现金，计提时扣掉。
 */
class CommissionService
{
    public const EDITION_TYPES = ['NEW', 'RENEW', 'UPGRADE', 'DOWNGRADE', 'PACK'];

    public const MARKET_TYPES = ['MARKET', 'MARKET_RENEW', 'MARKET_ADDON'];

    public function __construct(
        private readonly AttributionClient $attribution,
        private readonly CommissionRules $rules,
        private readonly Catalog $catalog,
        private readonly AlertService $alerts,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('billing.commission.enabled', true);
    }

    /** 四舍五入到分：$cents × $bp / 10000 */
    public static function bp(int $cents, int $bp): int
    {
        if ($cents <= 0 || $bp <= 0) {
            return 0;
        }

        return intdiv($cents * $bp * 2 + 10000, 20000);
    }

    // ---------------- 1. 付款事务内记来源 ----------------

    /** 付款成功后调（调用方的事务里，订单已是 PAID）。不抛异常：佣金出问题不能影响付款。 */
    public function capture(string $orderNo): int
    {
        $n = 0;
        // 官网 Q4：商品分销佣金有自己的开关（BILLING_DISTRIBUTION_COMMISSION_ENABLED），不跟推荐分佣开关走
        if (DistributionService::enabled()) {
            try {
                $n += app(DistributionService::class)->capture($orderNo);
            } catch (Throwable $e) {
                Log::error('billing.distribution.capture_failed', ['order_no' => $orderNo, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        if (! self::enabled()) {
            return $n;
        }
        try {
            return $n + $this->captureOrder($orderNo);
        } catch (Throwable $e) {
            Log::error('billing.commission.capture_failed', ['order_no' => $orderNo, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return $n;
        }
    }

    private function captureOrder(string $orderNo): int
    {
        $o = DB::table('orders')->where('order_no', $orderNo)->first();
        if ($o === null || $o->status !== 'PAID') {
            return 0;
        }
        $paidAt = $o->paid_at ? Carbon::parse($o->paid_at) : now();
        $n = 0;
        if (in_array($o->type, self::EDITION_TYPES, true)) {
            $cash = (int) $o->paid_cash_cents;
            $type = $this->editionRevenueType($o);
            if ($cash > 0 && $type !== null) {
                $n += $this->insertSource('order:'.$o->order_no, $o, null, $type, $cash, 10000, $paidAt);
            }

            return $n;
        }
        if (in_array($o->type, self::MARKET_TYPES, true)) {
            foreach (DB::table('market_order_lines')->where('order_no', $o->order_no)->orderBy('line_no')->get() as $l) {
                $cash = (int) $l->paid_cash_cents;
                if ($cash <= 0 || strtoupper((string) $l->fulfill_type) === 'SERVICE' || $l->settle_mode !== 'RESALE') {
                    continue;
                }
                if ($l->owner_type === 'PARTNER') {
                    $ratio = (int) ($l->commission_bp ?? 0);
                    $type = 'THIRD_PARTY_APP';
                } else {
                    $ratio = 10000;
                    $type = DistributionService::officialType($l); // 官网 Q4：官方收费主题 / 区块记 OFFICIAL_SITE_THEME，其他仍是 OFFICIAL_APP
                }
                if ($ratio <= 0) {
                    continue;
                }
                $n += $this->insertSource('market:'.$o->order_no.':'.$l->line_no, $o, (int) $l->line_no, $type, $cash, $ratio, $paidAt);
            }
        }

        return $n;
    }

    private function insertSource(string $key, object $o, ?int $lineNo, string $type, int $cash, int $ratio, Carbon $paidAt): int
    {
        $base = $ratio >= 10000 ? $cash : self::bp($cash, $ratio);
        if ($base <= 0) {
            return 0;
        }

        return DB::table('commission_sources')->insertOrIgnore([
            'source_key' => $key, 'order_no' => $o->order_no, 'line_no' => $lineNo, 'order_type' => $o->type, 'company_id' => (int) $o->company_id,
            'revenue_type' => $type, 'paid_cash_cents' => $cash, 'base_ratio_bp' => min(10000, $ratio), 'base_cents' => $base,
            'paid_at' => $paidAt, 'status' => 'PENDING', 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 订阅 / 资源包订单 → 收入类型；不分佣的返回 null */
    public function editionRevenueType(object $o): ?string
    {
        switch ($o->type) {
            case 'PACK':
                $pack = $this->catalog->pack((string) $o->pack_code);

                return ($pack->meter_key ?? null) === 'ai_points' ? 'AI_POINTS' : 'RESOURCE_PACK';
            case 'UPGRADE':
                return 'UPGRADE';
            case 'RENEW':
            case 'DOWNGRADE':
                return 'RENEWAL';
            case 'NEW':
                // 以前付过钱的订阅单（宽限 / 到期后重新买）算续费，否则是首购
                $before = DB::table('orders')->where('company_id', $o->company_id)->where('id', '<>', $o->id)
                    ->whereIn('type', ['NEW', 'RENEW', 'UPGRADE', 'DOWNGRADE'])->whereIn('status', ['PAID', 'REFUNDED'])
                    ->where(fn ($q) => $q->where('paid_at', '<', $o->paid_at)->orWhere(fn ($q2) => $q2->where('paid_at', $o->paid_at)->where('id', '<', $o->id)))
                    ->exists();

                return $before ? 'RENEWAL' : 'FIRST_PURCHASE';
        }

        return null;
    }

    // ---------------- 2. 查归属、计提 ----------------

    /** @return array{accrued:int, skipped:int, retry:int, error:int} */
    public function processPending(int $limit = 200): array
    {
        $out = ['accrued' => 0, 'skipped' => 0, 'retry' => 0, 'error' => 0];
        try {
            app(DistributionService::class)->sweep(); // 官网 Q4：卖家分销代扣行到期转 DUE
        } catch (Throwable $e) {
            Log::warning('billing.distribution.sweep_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
        $ids = DB::table('commission_sources')->where('status', 'PENDING')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $r = $this->processOne((int) $id);
            $out[$r] = ($out[$r] ?? 0) + 1;
        }

        return $out;
    }

    /** 付款后立即跑这一单的来源（失败不抛，cron 兜底） */
    public function processOrder(string $orderNo): void
    {
        if (! self::enabled() && ! DistributionService::enabled()) {
            return;
        }
        try {
            foreach (DB::table('commission_sources')->where('order_no', $orderNo)->where('status', 'PENDING')->pluck('id') as $id) {
                $this->processOne((int) $id);
            }
        } catch (Throwable $e) {
            Log::warning('billing.commission.process_failed', ['order_no' => $orderNo, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** @return string accrued / skipped / retry / error / noop */
    public function processOne(int $id): string
    {
        $src = DB::table('commission_sources')->where('id', $id)->first();
        if ($src === null || $src->status !== 'PENDING') {
            return 'noop';
        }
        if ($src->revenue_type === DistributionService::TYPE) {
            // 官网 Q4 商品分销：分销人 / 比例来自订单行快照，不查推荐归属、不看等级
            $chk = app(DistributionService::class)->check($src);
            if (isset($chk['retry'])) {
                return $this->retryLater($src, $chk['retry']);
            }
            if (isset($chk['skip'])) {
                return $this->skip($src, $chk['skip']);
            }

            return app(DistributionService::class)->accrue($id, $chk['company'] ?? null);
        }
        $paidAt = Carbon::parse($src->paid_at);
        $attr = $this->attribution->lookup((int) $src->company_id, $paidAt);
        if ($attr === null) {
            return $this->retryLater($src, 'partner-service 不可用');
        }
        if (empty($attr['attributed'])) {
            return $this->skip($src, (string) ($attr['reason'] ?? 'no_binding'));
        }
        $subject = (int) ($attr['subject_id'] ?? 0);
        $partnerCompany = isset($attr['partner_company_id']) && (int) $attr['partner_company_id'] > 0 ? (int) $attr['partner_company_id'] : null;
        if ($subject <= 0) {
            return $this->skip($src, 'no_subject');
        }
        if ($partnerCompany !== null && $partnerCompany === (int) $src->company_id) {
            return $this->skip($src, 'self_referral');
        }
        $tier = is_array($attr['tier'] ?? null) ? $attr['tier'] : [];
        $tierCode = strtoupper(trim((string) ($tier['code'] ?? '')));
        if (str_starts_with($tierCode, 'PT_')) { // N1 套餐代码写法 PT_GROWTH → 规则表等级 GROWTH
            $tierCode = substr($tierCode, 3);
        }
        if ($tierCode === '') {
            return $this->skip($src, 'no_tier');
        }
        $rate = $this->rules->rate((string) $src->revenue_type, ['code' => $tierCode] + $tier, $paidAt);
        if ($rate === null || $rate['rate_bp'] <= 0) {
            return $this->skip($src, 'no_rule');
        }

        return DB::transaction(function () use ($id, $subject, $partnerCompany, $attr, $tier, $tierCode, $rate, $paidAt) {
            $src = DB::table('commission_sources')->where('id', $id)->lockForUpdate()->first();
            if ($src === null || $src->status !== 'PENDING') {
                return 'noop';
            }
            // 计提前就退了的现金：从基数里扣掉（退完了就不计提）
            $base = (int) $src->base_cents;
            if ((int) $src->refunded_cash_cents > 0) {
                $base = (int) $src->refunded_cash_cents >= (int) $src->paid_cash_cents ? 0
                    : max(0, $base - ((int) $src->base_ratio_bp >= 10000 ? (int) $src->refunded_cash_cents : self::bp((int) $src->refunded_cash_cents, (int) $src->base_ratio_bp)));
            }
            $amount = self::bp($base, $rate['rate_bp']);
            if ($amount <= 0) {
                DB::table('commission_sources')->where('id', $id)->update(['status' => 'SKIPPED', 'skip_reason' => $base <= 0 ? 'refunded' : 'zero_amount', 'updated_at' => now()]);

                return 'skipped';
            }
            $cooling = (int) config('billing.commission.cooling_days', 15);
            $coolingEnds = $paidAt->copy()->addDays($cooling);
            $itemNo = Ids::make('CM');
            DB::table('commission_items')->insert([
                'item_no' => $itemNo, 'idempotency_key' => $src->source_key, 'item_type' => 'ACCRUAL', 'source_key' => $src->source_key,
                'subject_id' => $subject, 'partner_company_id' => $partnerCompany,
                'binding_id' => isset($attr['binding_id']) ? (int) $attr['binding_id'] : null,
                'company_id' => (int) $src->company_id, 'order_no' => $src->order_no, 'line_no' => $src->line_no,
                'revenue_type' => $src->revenue_type, 'tier_code' => mb_substr($tierCode, 0, 24),
                'tier_source' => mb_substr((string) ($tier['source'] ?? 'n1'), 0, 16),
                'rule_version' => $rate['version'], 'rate_bp' => $rate['rate_bp'], 'base_cents' => $base,
                'amount_cents' => $amount, 'original_cents' => $amount, 'reversed_cents' => 0,
                'status' => $coolingEnds->lte(now()) ? 'DUE' : 'PENDING', 'paid_at' => $paidAt, 'cooling_ends_at' => $coolingEnds,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $itemId = (int) DB::table('commission_items')->where('item_no', $itemNo)->value('id');
            DB::table('commission_sources')->where('id', $id)->update(['status' => 'ACCRUED', 'item_id' => $itemId, 'last_error' => null, 'updated_at' => now()]);

            return 'accrued';
        });
    }

    private function skip(object $src, string $reason): string
    {
        DB::table('commission_sources')->where('id', $src->id)->where('status', 'PENDING')
            ->update(['status' => 'SKIPPED', 'skip_reason' => mb_substr($reason, 0, 48), 'updated_at' => now()]);

        return 'skipped';
    }

    private function retryLater(object $src, string $error): string
    {
        $attempts = (int) $src->attempts + 1;
        $deadline = Carbon::parse($src->created_at ?? $src->paid_at)->addHours((int) config('billing.commission.retry_hours', 72));
        if (now()->gte($deadline)) {
            DB::table('commission_sources')->where('id', $src->id)->where('status', 'PENDING')
                ->update(['status' => 'ERROR', 'attempts' => $attempts, 'last_error' => $error, 'updated_at' => now()]);
            $this->alerts->raise(null, 'WARN', 'COMMISSION_ATTRIBUTION_FAILED', '推广佣金：查推荐归属一直失败',
                '付款 '.$src->order_no.' 的佣金没能计提，请检查 partner-service 后在「佣金明细」里重试。', ['source_key' => $src->source_key], 'commission-error:'.$src->source_key);

            return 'error';
        }
        DB::table('commission_sources')->where('id', $src->id)->where('status', 'PENDING')->update([
            'attempts' => $attempts, 'last_error' => $error,
            'next_attempt_at' => now()->addMinutes(min(60, 2 ** min(6, $attempts))), 'updated_at' => now(),
        ]);

        return 'retry';
    }

    /** 平台手工重试 ERROR / SKIPPED(查不到归属) 的来源 */
    public function retry(int $id): bool
    {
        return DB::table('commission_sources')->where('id', $id)->whereIn('status', ['ERROR', 'PENDING'])
            ->update(['status' => 'PENDING', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]) > 0;
    }

    // ---------------- 3. 退款 ----------------

    /**
     * 退款审批通过（调用方事务里）：$refundCash = 这次退给企业的现金。幂等：(source_key, refund_ref) 只处理一次。
     */
    public function onRefund(string $sourceKey, int $refundCash, string $refundRef): void
    {
        if (str_starts_with($sourceKey, 'market:') && ($p = strrpos($sourceKey, ':')) > 7) {
            // 官网 Q4：同一行的商品分销佣金按累计退款比例冲（含赠送金 / 钱包退回部分），卖家代扣同步
            app(DistributionService::class)->onLineRefund(substr($sourceKey, 7, $p - 7), (int) substr($sourceKey, $p + 1), $refundRef);
        }
        if ($refundCash <= 0) {
            return;
        }
        $src = DB::table('commission_sources')->where('source_key', $sourceKey)->lockForUpdate()->first();
        if ($src === null || DB::table('commission_refunds')->where('source_key', $sourceKey)->where('refund_ref', $refundRef)->exists()) {
            return;
        }
        $totalRefunded = (int) $src->refunded_cash_cents + $refundCash;
        DB::table('commission_sources')->where('id', $src->id)->update(['refunded_cash_cents' => $totalRefunded, 'updated_at' => now()]);
        $rec = ['source_key' => $sourceKey, 'refund_ref' => mb_substr($refundRef, 0, 64), 'refund_cash_cents' => $refundCash, 'created_at' => now()];
        $item = $src->status === 'ACCRUED' && $src->item_id ? DB::table('commission_items')->where('id', $src->item_id)->lockForUpdate()->first() : null;
        if ($item === null) {
            // 还没计提（PENDING / ERROR）：计提时扣；已跳过的不用管
            DB::table('commission_refunds')->insert($rec + ['mode' => in_array($src->status, ['PENDING', 'ERROR'], true) ? 'BEFORE_ACCRUAL' : 'NONE']);

            return;
        }
        $left = (int) $item->original_cents - (int) $item->reversed_cents;
        if ($totalRefunded >= (int) $src->paid_cash_cents) {
            $cut = $left; // 全退：剩下的佣金全部冲掉（不留四舍五入的尾差）
        } else {
            $baseCut = (int) $src->base_ratio_bp >= 10000 ? $refundCash : self::bp($refundCash, (int) $src->base_ratio_bp);
            $cut = min($left, self::bp($baseCut, (int) $item->rate_bp));
        }
        if ($cut <= 0) {
            DB::table('commission_refunds')->insert($rec + ['mode' => 'NONE', 'item_id' => $item->id]);

            return;
        }
        if (in_array($item->status, ['PENDING', 'DUE'], true)) {
            // 冷静期内 / 还没出账：直接冲销
            $amount = (int) $item->amount_cents - $cut;
            DB::table('commission_items')->where('id', $item->id)->update([
                'amount_cents' => $amount, 'reversed_cents' => (int) $item->reversed_cents + $cut,
                'status' => $amount <= 0 ? 'VOID' : $item->status, 'updated_at' => now(),
            ]);
            DB::table('commission_refunds')->insert($rec + ['mode' => 'IN_PLACE', 'commission_cents' => $cut, 'item_id' => $item->id]);

            return;
        }
        // 已进账单 / 已结算：追偿（负数明细，下期账单抵扣，不够记欠款）
        $no = Ids::make('CM');
        DB::table('commission_items')->insert([
            'item_no' => $no, 'idempotency_key' => mb_substr('cb:'.$sourceKey.':'.$refundRef, 0, 160), 'item_type' => 'CLAWBACK', 'source_key' => $sourceKey,
            'parent_item_id' => $item->id, 'subject_id' => $item->subject_id, 'partner_company_id' => $item->partner_company_id, 'binding_id' => $item->binding_id,
            'company_id' => $item->company_id, 'order_no' => $item->order_no, 'line_no' => $item->line_no, 'revenue_type' => $item->revenue_type,
            'tier_code' => $item->tier_code, 'tier_source' => $item->tier_source, 'rule_version' => $item->rule_version, 'rate_bp' => $item->rate_bp,
            'base_cents' => 0, 'amount_cents' => -$cut, 'original_cents' => -$cut, 'reversed_cents' => 0, 'status' => 'DUE',
            'paid_at' => now(), 'cooling_ends_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commission_items')->where('id', $item->id)->update(['reversed_cents' => (int) $item->reversed_cents + $cut, 'updated_at' => now()]);
        DB::table('commission_refunds')->insert($rec + ['mode' => 'CLAWBACK', 'commission_cents' => $cut, 'item_id' => $item->id,
            'clawback_item_id' => DB::table('commission_items')->where('item_no', $no)->value('id')]);
    }

    /** 冷静期满：PENDING → DUE（只是展示用的状态，出账按 cooling_ends_at 判） */
    public function sweepDue(): int
    {
        return DB::table('commission_items')->where('status', 'PENDING')->where('cooling_ends_at', '<=', now())->update(['status' => 'DUE', 'updated_at' => now()]);
    }

    // ---------------- 展示 ----------------

    /** @return array<string, mixed> */
    public static function presentItem(object $i): array
    {
        return [
            'id' => (int) $i->id, 'item_no' => $i->item_no, 'item_type' => $i->item_type, 'subject_id' => (int) $i->subject_id,
            'partner_company_id' => $i->partner_company_id !== null ? (int) $i->partner_company_id : null,
            'company_id' => (int) $i->company_id, 'order_no' => $i->order_no, 'line_no' => $i->line_no !== null ? (int) $i->line_no : null,
            'revenue_type' => $i->revenue_type, 'revenue_type_name' => CommissionRules::label((string) $i->revenue_type),
            'tier_code' => $i->tier_code, 'tier_name' => CommissionRules::TIERS[$i->tier_code] ?? $i->tier_code, 'tier_source' => $i->tier_source,
            'rule_version' => (int) $i->rule_version, 'rate_bp' => (int) $i->rate_bp, 'base_cents' => (int) $i->base_cents,
            'amount_cents' => (int) $i->amount_cents, 'original_cents' => (int) $i->original_cents, 'reversed_cents' => (int) $i->reversed_cents,
            'status' => $i->status, 'statement_id' => $i->statement_id !== null ? (int) $i->statement_id : null,
            'paid_at' => Carbon::parse($i->paid_at)->toIso8601String(), 'cooling_ends_at' => Carbon::parse($i->cooling_ends_at)->toIso8601String(),
            'created_at' => $i->created_at ? Carbon::parse($i->created_at)->toIso8601String() : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function presentSource(object $s): array
    {
        return [
            'id' => (int) $s->id, 'source_key' => $s->source_key, 'order_no' => $s->order_no, 'line_no' => $s->line_no !== null ? (int) $s->line_no : null,
            'order_type' => $s->order_type, 'company_id' => (int) $s->company_id, 'revenue_type' => $s->revenue_type,
            'paid_cash_cents' => (int) $s->paid_cash_cents, 'base_cents' => (int) $s->base_cents, 'refunded_cash_cents' => (int) $s->refunded_cash_cents,
            'status' => $s->status, 'skip_reason' => $s->skip_reason, 'attempts' => (int) $s->attempts, 'last_error' => $s->last_error,
            'paid_at' => Carbon::parse($s->paid_at)->toIso8601String(),
        ];
    }

    /**
     * 伙伴概览（N1 概览页、推广收益页用）：本月预估 / 待结算 / 已结算 / 欠款。
     *
     * @return array<string, mixed>
     */
    public function overview(int $subject, ?int $partnerCompanyId = null): array
    {
        $tz = (string) config('billing.commission.timezone', 'Asia/Shanghai');
        $monthStart = now()->setTimezone($tz)->startOfMonth()->setTimezone(config('app.timezone'));
        $q = fn () => DB::table('commission_items')->where('subject_id', $subject);
        $estimate = (int) $q()->where('item_type', 'ACCRUAL')->where('paid_at', '>=', $monthStart)->where('status', '<>', 'VOID')->sum('amount_cents');
        $pending = (int) $q()->whereIn('status', ['PENDING', 'DUE', 'IN_STATEMENT'])->sum('amount_cents');
        $cooling = (int) $q()->where('status', 'PENDING')->sum('amount_cents');
        $settled = (int) DB::table('commission_statements')->where('subject_id', $subject)->where('status', 'CREDITED')->sum('payable_cents');
        $debt = (int) DB::table('commission_debts')->where('subject_id', $subject)->where('status', 'OPEN')->sum('remaining_cents');
        $wallet = null;
        if ($partnerCompanyId !== null && $partnerCompanyId > 0) {
            $w = DB::table('typed_wallets')->where('company_id', $partnerCompanyId)->where('wallet_code', CommissionWallet::code())->first();
            $wallet = ['wallet_code' => CommissionWallet::code(), 'available_cents' => (int) ($w->available_cents ?? 0), 'frozen_cents' => (int) ($w->frozen_cents ?? 0)];
        }

        return [
            'subject_id' => $subject,
            'month' => now()->setTimezone($tz)->format('Y-m'),
            'month_estimate_cents' => $estimate,       // 本月付款计提的佣金（扣掉已冲销）
            'pending_settlement_cents' => $pending,    // 待结算：冷静期中 + 待出账 + 账单审核中（含追偿负数）
            'cooling_cents' => $cooling,               // 其中还在冷静期的
            'settled_cents' => $settled,               // 已结算：已入推广收益钱包的累计
            'debt_cents' => $debt,                     // 追偿欠款（下期先抵）
            'wallet' => $wallet,
            'cooling_days' => (int) config('billing.commission.cooling_days', 15),
            'enabled' => self::enabled(),
        ];
    }
}
