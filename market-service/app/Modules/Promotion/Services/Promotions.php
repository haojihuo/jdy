<?php

namespace App\Modules\Promotion\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Modules\Refund\Services\RefundSwitches;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 付费推广位（C11，契约 §0.2 加权 ≤ 15%、每页 ≤ 3、标「推广」）。
 *   伙伴为自己在售的商品买某个位置若干天（≤ 30 天，从明天起排；同位置同一天最多 capacity 个）→ 金额服务端按「日价 × 天数」算
 *   → billing 建 MARKET_PROMO 单（伙伴企业付，market_order_no = 活动号 MP…）→ 回调 / 兜底查单确认已付 → IN_REVIEW
 *   → 平台审核通过 APPROVED（到开始日 RUNNING，过结束日 ENDED）；驳回 = 全额退款，走双人审核（MS2_PROMO_REJECT，复核人即 billing 退款审批人）。
 *   未付超时 / 伙伴取消：关 billing 单，CANCELLED。
 *   建支付单报错：只查不建。查到就接着付；billing 明确没有才取消、释放推广位；问不清楚先留着 PENDING_PAY，由 sweep 核对。
 *   取消以后才收到款：档期还空着 → IN_REVIEW；不行 → 留在 CANCELLED（paid_at 有值）并退款，退款提交成功才记 refund_cents。
 */
final class Promotions
{
    public const LIVE = ['PENDING_PAY', 'IN_REVIEW', 'APPROVED', 'RUNNING'];

    /** 没有单号的活动，建单后多少小时内继续反查（建单请求可能迟到） */
    public const LATE_BILL_HOURS = 24;

    private const BILL_PAID = ['PAID', 'COMPLETED', 'SUCCESS'];

    private const BILL_CLOSED = ['CLOSED', 'CANCELLED', 'EXPIRED'];

    public function __construct(private readonly Catalog $catalog, private readonly BillingClient $billing, private readonly Sequence $seq, private readonly Notifier $notifier) {}

    public function slots(): array
    {
        return DB::table('mkm_slots')->where('status', 'ACTIVE')->orderBy('id')->get()->all();
    }

    /** 某位置未来每天还剩几个空位（伙伴选日期用） */
    public function availability(int $slotId, int $days = 30): array
    {
        $slot = DB::table('mkm_slots')->where('id', $slotId)->first() ?? throw MarketException::notFound('推广位不存在');
        $out = [];
        $d = Clock::now()->addDay()->startOfDay();
        for ($i = 0; $i < $days; $i++, $d = $d->addDay()) {
            $date = $d->format('Y-m-d');
            $used = DB::table('mkm_campaigns')->where('slot_id', $slotId)->whereIn('status', self::LIVE)->where('start_date', '<=', $date)->where('end_date', '>=', $date)->count();
            $out[] = ['date' => $date, 'left' => max(0, (int) $slot->capacity - $used)];
        }

        return $out;
    }

    public function create(array $seller, int $companyId, int $userId, array $in): array
    {
        $p = $this->catalog->product((int) $in['product_id']) ?? throw MarketException::productNotFound();
        if ((int) $p['owner_partner_id'] !== (int) $seller['subject_id']) {
            throw MarketException::productNotFound();
        }
        if ($p['status'] !== 'ON_SALE') {
            throw MarketException::stateConflict((string) $p['status'], ['ON_SALE'], '只有在售商品能买推广');
        }
        $slot = DB::table('mkm_slots')->where('id', (int) $in['slot_id'])->where('status', 'ACTIVE')->first() ?? throw MarketException::notFound('推广位不存在');
        $start = Clock::parse((string) $in['start_date'])?->startOfDay() ?? throw MarketException::validation(['start_date' => ['日期格式不对']]);
        $days = (int) $in['days'];
        if ($start->lessThan(Clock::now()->addDay()->startOfDay())) {
            throw MarketException::validation(['start_date' => ['最早从明天开始']]);
        }
        if ($days < 1 || $days > (int) config('market_ms2.promotion.max_days', 30)) {
            throw MarketException::validation(['days' => ['一次 1～'.config('market_ms2.promotion.max_days', 30).' 天']]);
        }
        $end = $start->addDays($days - 1);
        $amount = (int) $slot->price_per_day_cents * $days;
        $boost = min((int) $slot->boost_bp, (int) config('market_ms2.promotion.max_boost_bp', 1500));
        $no = $this->seq->next('MP');
        DB::transaction(function () use ($slot, $start, $end, $days, $p, $seller, $companyId, $userId, $amount, $boost, $no) {
            DB::table('mkm_slots')->where('id', $slot->id)->lockForUpdate()->first();
            if (($bad = $this->slotConflict($slot, (int) $p['id'], $start, $end)) !== null) {
                throw $bad;
            }
            DB::table('mkm_campaigns')->insert(['campaign_no' => $no, 'partner_subject_id' => (int) $seller['subject_id'], 'company_id' => $companyId, 'user_id' => $userId,
                'product_id' => (int) $p['id'], 'slot_id' => (int) $slot->id, 'placement' => (string) $slot->placement, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
                'days' => $days, 'boost_bp' => $boost, 'amount_cents' => $amount, 'status' => 'PENDING_PAY',
                'pay_expires_at' => Clock::now()->addMinutes((int) config('market_ms2.promotion.pay_timeout_minutes', 30))->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
        });
        $c = $this->byNo($no);
        $title = mb_substr('推广：'.$p['title'].'（'.$slot->name.' '.$days.' 天）', 0, 128);
        try {
            $b = $this->billing->createOrder($companyId, $userId, ['company_id' => $companyId, 'type' => 'MARKET_PROMO', 'market_order_no' => $no, 'idempotency_key' => $no, 'ref_type' => 'MARKET_PROMO', 'ref_id' => $no,
                'amount_cents' => $amount, 'title' => $title, 'user_id' => $userId, 'expires_in_minutes' => max(5, (int) config('market_ms2.promotion.pay_timeout_minutes', 30)),
                'lines' => [['line_no' => 1, 'title' => $title, 'qty' => 1, 'alloc_cents' => $amount, 'pay_cents' => $amount, 'owner_type' => 'PLATFORM', 'settle_mode' => 'RESALE']]]);
        } catch (MarketException $e) {
            $b = $this->createFailed($c, $e);
        }
        if (! $this->keepBillingNo($c, $b, 'PENDING_PAY') && ($now = $this->byNo($no))->status === 'CANCELLED') {
            // 建单期间活动被取消了：billing 那张单不能留着让伙伴付。这里没办成的，由 sweep 接着做
            try {
                $this->settleLate($now, $b);
            } catch (Throwable $e) {
                report($e);
            }
            throw MarketException::stateConflict('CANCELLED', ['PENDING_PAY'], '推广已经取消，请重新申请');
        }

        return ['campaign' => $this->shape($this->byNo($no)), 'pay_path' => $b['pay_path'] ?? null, 'billing_order_no' => $b['order_no'] ?? null];
    }

    /** billing 回调（MA InternalController 按 MP 前缀转来）：以反查结果为准 */
    public function onBillingCallback(array $d): array
    {
        $c = DB::table('mkm_campaigns')->where('campaign_no', (string) ($d['market_order_no'] ?? ''))->first() ?? throw MarketException::orderNotFound();
        if (empty($d['refund_no']) && empty($d['refund_key'])) {
            $this->sync($c); // 退款回调只确认收到：驳回时已按双人审核记好退款
        }

        return ['order_no' => $c->campaign_no, 'status' => DB::table('mkm_campaigns')->where('id', $c->id)->value('status')];
    }

    /** 这段日期能不能排：同商品同位置不能重叠、每天不超过 capacity。调用方要先锁住推广位那一行 */
    private function slotConflict(object $slot, int $productId, \DateTimeInterface $start, \DateTimeInterface $end): ?MarketException
    {
        $live = fn (string $from, string $to) => DB::table('mkm_campaigns')->where('slot_id', $slot->id)->whereIn('status', self::LIVE)->where('start_date', '<=', $to)->where('end_date', '>=', $from);
        if ($live($start->format('Y-m-d'), $end->format('Y-m-d'))->where('product_id', $productId)->exists()) {
            return MarketException::duplicate('这个商品在该位置的这段日期已有推广');
        }
        for ($d = Clock::parse($start->format('Y-m-d')); $d->format('Y-m-d') <= $end->format('Y-m-d'); $d = $d->addDay()) {
            if ($live($d->format('Y-m-d'), $d->format('Y-m-d'))->count() >= (int) $slot->capacity) {
                return MarketException::stateConflict('SLOT_FULL', [], $d->format('Y-m-d').' 这个位置已满');
            }
        }

        return null;
    }

    /** 建支付单报错（可能只是应答丢了）：返回查到的单；billing 明确没有 → 取消、释放推广位并抛原错误；问不清楚 → 保留待付款并告诉伙伴 */
    private function createFailed(object $c, MarketException $e): array
    {
        try {
            $v = $this->bill($c);
        } catch (MarketException $x) {
            Log::warning('market.promo_bill_unclear', ['campaign_no' => $c->campaign_no, 'error' => $x->getMessage()]);
            throw new MarketException($e->errorCode, '支付单还在确认，推广位先为您保留。请过几分钟在「我的推广」里查看并付款，不用重新申请', $e->status, ['campaign_no' => $c->campaign_no] + ($e->data ?? []));
        }
        if ($v !== null) {
            return $v;
        }
        $this->cancelLocal($c, '支付单创建失败');
        throw $e;
    }

    /** billing 上的支付单（核对过活动号、企业、金额）。null = 明确没有；问不清楚抛错 */
    private function bill(object $c): ?array
    {
        $v = $c->billing_order_no ? $this->billing->getOrder((int) $c->company_id, (string) $c->billing_order_no) : $this->billing->findByMarketNo((int) $c->company_id, (string) $c->campaign_no);
        if ($v !== null && ((string) ($v['ref_id'] ?? $c->campaign_no) !== $c->campaign_no || (int) ($v['amount_cents'] ?? $c->amount_cents) !== (int) $c->amount_cents
            || (int) ($v['company_id'] ?? $c->company_id) !== (int) $c->company_id)) {
            throw new MarketException('BILLING_MISMATCH', 'billing 订单与推广活动不一致，已拦截', 409);
        }

        return $v;
    }

    /** 活动仍是 $status 且还没有单号时补存单号；返回 false = 没存进去（状态变了或已经有单号） */
    private function keepBillingNo(object $c, array $v, string $status): bool
    {
        $no = (string) ($v['order_no'] ?? '');

        return $no !== '' && $this->noNumber(DB::table('mkm_campaigns')->where('id', $c->id)->where('status', $status))->update(['billing_order_no' => $no, 'updated_at' => now()]) === 1;
    }

    private function noNumber(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('billing_order_no')->orWhere('billing_order_no', '')); // 旧数据可能存了空串
    }

    /** 只取消本地、释放推广位。$c 上没有单号的，落库时必须仍然没有；返回 false = 状态或单号已经变了 */
    private function cancelLocal(object $c, string $note): bool
    {
        $q = DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'PENDING_PAY');

        return ($c->billing_order_no ? $q : $this->noNumber($q))->update(['status' => 'CANCELLED', 'review_note' => $note, 'updated_at' => now()]) === 1;
    }

    /** 反查 billing：已付 → IN_REVIEW；已关 → CANCELLED；没有单号的先补上。已取消的活动：付了就恢复或退款，没付就把 billing 那张单关掉 */
    public function sync(object $c): void
    {
        if ($c->status === 'CANCELLED' && $c->paid_at !== null) {
            (int) $c->refund_cents === 0 && $this->refundLate($c);

            return;
        }
        if (! in_array($c->status, ['PENDING_PAY', 'CANCELLED'], true) || ($v = $this->bill($c)) === null) {
            return;
        }
        if ($c->status === 'CANCELLED') {
            $this->settleLate($c, $v);

            return;
        }
        $this->keepBillingNo($c, $v, 'PENDING_PAY');
        $bs = strtoupper((string) ($v['status'] ?? ''));
        if (in_array($bs, self::BILL_PAID, true)) {
            if (DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'PENDING_PAY')->update(['status' => 'IN_REVIEW', 'paid_at' => Clock::ts(), 'updated_at' => now()]) === 1) {
                $this->notifyReview($c);
            } elseif (($now = $this->byNo($c->campaign_no))->status === 'CANCELLED') {
                $this->settleLate($now, $v); // 查的时候刚好被取消
            }
        } elseif (in_array($bs, self::BILL_CLOSED, true)) {
            DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'PENDING_PAY')->update(['status' => 'CANCELLED', 'review_note' => '支付单已关闭', 'updated_at' => now()]);
        } elseif (($until = Clock::toDb($v['expires_at'] ?? null)) !== null && $until !== (string) $c->pay_expires_at) {
            // 选了对公转账：付款期限跟着 billing 延长，推广位一起保留
            DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'PENDING_PAY')->update(['pay_expires_at' => $until, 'updated_at' => now()]);
        }
    }

    /** 活动已取消、billing 却有这张单。返回 false = 还没有结果。单号最后才存：中途出错的仍然没有单号，sweep 下一轮再处理 */
    private function settleLate(object $c, array $v): bool
    {
        $bs = strtoupper((string) ($v['status'] ?? ''));
        if (in_array($bs, self::BILL_PAID, true)) {
            $this->paidLate($c, $v);

            return true;
        }
        if (! in_array($bs, self::BILL_CLOSED, true)) {
            if ($bs !== 'PENDING' || ! empty($v['transfer_reviewing'])) {
                return false; // 回单在审：等审核结果
            }
            $this->billing->closeOrder((int) $c->company_id, (string) $v['order_no'], '推广已取消');
        }
        $this->keepBillingNo($c, $v, 'CANCELLED');

        return true;
    }

    /** 取消以后才收到款：锁住推广位重新排一次，档期还在就恢复待审核，否则退款。只处理一次（paid_at 为空才进） */
    private function paidLate(object $c, array $v): void
    {
        $ok = DB::transaction(function () use ($c, $v): ?bool {
            $slot = DB::table('mkm_slots')->where('id', $c->slot_id)->lockForUpdate()->first();
            $now = DB::table('mkm_campaigns')->where('id', $c->id)->lockForUpdate()->first();
            if ($now->status !== 'CANCELLED' || $now->paid_at !== null) {
                return null; // 别的进程处理过了
            }
            $start = Clock::parse((string) $now->start_date);
            $free = $slot !== null && $slot->status === 'ACTIVE' && $start->format('Y-m-d') > Clock::now()->format('Y-m-d')
                && $this->slotConflict($slot, (int) $now->product_id, $start, Clock::parse((string) $now->end_date)) === null;
            DB::table('mkm_campaigns')->where('id', $c->id)->update(['status' => $free ? 'IN_REVIEW' : 'CANCELLED', 'paid_at' => Clock::ts(), 'billing_order_no' => $now->billing_order_no ?: (string) $v['order_no'],
                'review_note' => $free ? null : '付款时档期已经不能用，费用退回企业余额', 'updated_at' => now()]);

            return $free;
        });
        Log::warning('market.promo_paid_after_cancel', ['campaign_no' => $c->campaign_no, 'restored' => $ok]);
        if ($ok === true) {
            $this->notifyReview($c);
            $this->notifyPartner($c, '已收到推广付款', '推广 '.$c->campaign_no.' 已恢复，等平台审核');
        } elseif ($ok === false) {
            $this->refundLate($this->byNo($c->campaign_no));
        }
    }

    /** 全额退回企业余额。幂等键固定，重复提交 billing 只退一次；没提交成功的 refund_cents 仍是 0，由 sweep 重试。和订单自动退款一样，billing 那边由平台审批 */
    private function refundLate(object $c): void
    {
        if (! RefundSwitches::allowed('promo_late', $c->paid_at)) { // 开关关着：钱先留着，告诉平台人工处理
            Cache::add('mkt:promo-late:'.$c->id, 1, 86400) && $this->notifier->notify('market.promotion.late', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '推广取消后才付款，自动退款已关闭，请人工处理',
                'content' => $c->campaign_no, 'link' => '/platform-manage/market-promotions?no='.$c->campaign_no, 'ref' => 'pml:'.$c->campaign_no]);

            return;
        }
        $this->billing->refund((int) $c->company_id, (string) $c->billing_order_no, ['idempotency_key' => 'promo:'.$c->campaign_no.':late', 'lines' => [['line_no' => 1, 'amount_cents' => (int) $c->amount_cents]],
            'reason' => '推广取消后才付款，档期已经不能用', 'reason_kind' => 'PLATFORM', 'operator_id' => 0]);
        if (DB::table('mkm_campaigns')->where('id', $c->id)->where('refund_cents', 0)->update(['refund_cents' => (int) $c->amount_cents, 'updated_at' => now()]) === 1) {
            $this->notifyPartner($c, '推广付款将退回', '推广 '.$c->campaign_no.' 付款时档期已经不能用，已提交全额退款，钱退回企业余额');
        }
    }

    private function notifyReview(object $c): void
    {
        $this->notifier->notify('market.promotion.review', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '推广活动待审核', 'content' => $c->campaign_no,
            'link' => '/platform-manage/market-slots?no='.$c->campaign_no, 'ref' => 'pmr:'.$c->campaign_no]);
    }

    /** 没有单号的先反查，问不清楚会抛错、不取消。$onlyExpired：定时任务的超时取消，billing 说没到期 / 回单在审就不取消 */
    public function cancel(object $c, bool $onlyExpired = false, ?string $note = null): object
    {
        if ($c->status !== 'PENDING_PAY') {
            throw MarketException::stateConflict((string) $c->status, ['PENDING_PAY'], '已支付的推广不能自行取消，请联系平台');
        }
        $this->sync($c);
        $c = $this->byNo($c->campaign_no);
        if ($c->status === 'PENDING_PAY') {
            if ($c->billing_order_no) {
                $this->billing->closeOrder((int) $c->company_id, (string) $c->billing_order_no, $onlyExpired ? '推广超时未付款' : '伙伴取消推广', $onlyExpired);
            }
            if (! $this->cancelLocal($c, $note ?? ($onlyExpired ? '超时未付款' : '伙伴取消')) && ($now = $this->byNo($c->campaign_no))->status === 'PENDING_PAY') {
                return $this->cancel($now, $onlyExpired, $note); // 刚查完「没有」，单号就存进来了：带着单号重来
            }
        }

        return $this->byNo($c->campaign_no);
    }

    public function approve(object $c, int $adminId, ?string $note): object
    {
        if (DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'IN_REVIEW')->update(['status' => 'APPROVED', 'reviewed_by' => $adminId,
            'review_note' => $note ? mb_substr($note, 0, 500) : null, 'updated_at' => now()]) !== 1) {
            throw MarketException::stateConflict((string) $c->status, ['IN_REVIEW'], '只有待审核的推广能通过');
        }
        $this->notifyPartner($c, '推广已通过审核', '推广 '.$c->campaign_no.' 将于 '.$c->start_date.' 开始');
        $this->tick();

        return $this->byNo($c->campaign_no);
    }

    /** 双人审核执行器：驳回 + 全额退款（复核人作 billing 退款审批人） */
    public function rejectAndRefund(object $c, int $requesterId, int $approverId, string $reason): array
    {
        if (! in_array($c->status, ['IN_REVIEW', 'APPROVED'], true)) {
            throw MarketException::stateConflict((string) $c->status, ['IN_REVIEW', 'APPROVED'], '只有待审核或未开始的推广能驳回退款');
        }
        $r = $this->billing->refund((int) $c->company_id, (string) $c->billing_order_no, ['idempotency_key' => 'promo:'.$c->campaign_no.':reject', 'lines' => [['line_no' => 1, 'amount_cents' => (int) $c->amount_cents]],
            'reason' => mb_substr('推广驳回：'.$reason, 0, 255), 'reason_kind' => 'PLATFORM', 'operator_id' => $requesterId, 'approver_id' => $approverId]);
        DB::table('mkm_campaigns')->where('id', $c->id)->update(['status' => 'REJECTED', 'reviewed_by' => $approverId, 'review_note' => mb_substr($reason, 0, 500),
            'refund_cents' => (int) $c->amount_cents, 'updated_at' => now()]);
        $this->notifyPartner($c, '推广未通过审核', '推广 '.$c->campaign_no.'：'.$reason.'；费用将全额退回');

        return ['campaign_no' => $c->campaign_no, 'refund_no' => $r['refund_no'] ?? null];
    }

    /** 每分钟：未付超时关单、补查已付、到期开始 / 结束 */
    public function sweep(): array
    {
        $out = ['synced' => 0, 'expired' => 0, 'late' => 0];
        foreach (DB::table('mkm_campaigns')->where('status', 'PENDING_PAY')->limit(100)->get() as $c) {
            try {
                $this->sync($c);
                $out['synced']++;
                $c = $this->byNo($c->campaign_no);
                if ($c->status === 'PENDING_PAY' && ! $c->billing_order_no && $c->created_at <= Clock::now()->subMinutes(2)->format('Y-m-d H:i:s')) {
                    $this->cancel($c, true, '支付单没有建成'); // 等 2 分钟：避开正在建单的
                    $out['expired']++;
                } elseif ($c->status === 'PENDING_PAY' && $c->pay_expires_at !== null && $c->pay_expires_at <= Clock::now()->subMinutes(5)->format('Y-m-d H:i:s')) {
                    $this->cancel($c, true);
                    $out['expired']++;
                }
            } catch (MarketException $e) {
                if ($e->errorCode !== 'ORDER_NOT_EXPIRED') {
                    report($e);
                }
            }
        }

        $out['late'] = $this->sweepCancelled();

        return $out + $this->tick();
    }

    /** 已取消的：① 没有单号的继续反查迟到的支付单（第 1 小时每轮，之后每 30 分钟）；② 收了款但退款没提交成功的，每 5 分钟重试 */
    private function sweepCancelled(): int
    {
        $n = 0;
        $at = fn (int $minutes) => Clock::now()->subMinutes($minutes)->format('Y-m-d H:i:s');
        $late = $this->noNumber(DB::table('mkm_campaigns')->where('status', 'CANCELLED')->whereNull('paid_at')->where('amount_cents', '>', 0))->where('created_at', '>=', $at(self::LATE_BILL_HOURS * 60))
            ->where(fn ($q) => $q->where('created_at', '>=', $at(60))->orWhere('updated_at', '<=', $at(30)))->orderBy('updated_at')->orderBy('id')->limit(50)->get();
        $refund = DB::table('mkm_campaigns')->where('status', 'CANCELLED')->whereNotNull('paid_at')->where('refund_cents', 0)->where('amount_cents', '>', 0)->where('updated_at', '<=', $at(5))->orderBy('updated_at')->limit(50)->get();
        foreach ($refund->concat($late) as $c) {
            try {
                $this->sync($c);
                $now = $this->byNo($c->campaign_no);
                if ($now->billing_order_no && ($now->paid_at === null || $now->status !== 'CANCELLED' || (int) $now->refund_cents > 0)) {
                    $n++;

                    continue;
                }
            } catch (Throwable $e) {
                report($e);
                if ($e instanceof MarketException && $e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    break; // billing 连不上，这一轮不用再问了
                }
            }
            DB::table('mkm_campaigns')->where('id', $c->id)->where('status', 'CANCELLED')->update(['updated_at' => now()]); // 排到队尾
        }

        return $n;
    }

    public function tick(): array
    {
        $today = Clock::now()->format('Y-m-d');
        $started = DB::table('mkm_campaigns')->where('status', 'APPROVED')->where('start_date', '<=', $today)->where('end_date', '>=', $today)->update(['status' => 'RUNNING', 'updated_at' => now()]);
        $ended = DB::table('mkm_campaigns')->whereIn('status', ['APPROVED', 'RUNNING'])->where('end_date', '<', $today)->update(['status' => 'ENDED', 'updated_at' => now()]);

        return ['started' => $started, 'ended' => $ended];
    }

    /**
     * PromotedListings：给 MB 排序用。只算今天在跑（RUNNING）、商品仍在售的活动；每个商品取最大加权，封顶 15%；
     * 一次调用（= 一页）最多 3 个商品带加权，按加权高、付款早优先。
     */
    public function boosts(array $productIds, string $placement): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }
        $today = Clock::now()->format('Y-m-d');
        $cap = min(1500, (int) config('market_ms2.promotion.max_boost_bp', 1500));
        $rows = DB::table('mkm_campaigns as c')->join('mkt_products as p', 'p.id', '=', 'c.product_id')->whereIn('c.product_id', $ids)->where('c.placement', $placement)
            ->where('c.status', 'RUNNING')->where('c.start_date', '<=', $today)->where('c.end_date', '>=', $today)->where('p.status', 'ON_SALE')
            ->orderByDesc('c.boost_bp')->orderBy('c.paid_at')->get(['c.product_id', 'c.boost_bp']);
        $out = [];
        foreach ($rows as $r) {
            if (isset($out[(int) $r->product_id])) {
                continue;
            }
            if (count($out) >= (int) config('market_ms2.promotion.max_per_page', 3)) {
                break;
            }
            $out[(int) $r->product_id] = min($cap, (int) $r->boost_bp) / 10000;
        }

        return $out;
    }

    public function byNo(string $no): object
    {
        return DB::table('mkm_campaigns')->where('campaign_no', $no)->first() ?? throw MarketException::notFound('推广活动不存在');
    }

    public function shape(object $c): array
    {
        $a = (array) $c;
        $a['product_title'] = DB::table('mkt_products')->where('id', $c->product_id)->value('title');
        $a['slot_name'] = DB::table('mkm_slots')->where('id', $c->slot_id)->value('name');
        $a['label'] = '推广';

        return $a;
    }

    private function notifyPartner(object $c, string $title, string $content): void
    {
        $this->notifier->notify('market.promotion.update', [['company_id' => (int) $c->company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content,
            'link' => '/partner-center/market-promotions?no='.$c->campaign_no, 'ref' => 'pmu:'.$c->campaign_no.':'.md5($title)]);
    }
}
