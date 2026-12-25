<?php

namespace App\Modules\Refund\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\Sequence;
use App\Modules\Govern\Services\Actions;
use App\Modules\Govern\Services\GovernNotifier;
use App\Modules\Trade\Services\Orders;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台特批退款（契约 69 §5）：一个人发起，另一个人批准（DualReview REFUND_SPECIAL，按员工判断是不是同一个人）。
 *   PENDING_REVIEW → PAYING（卸载、退钱）→ DONE / FAILED；驳回、过期、撤回 → REJECTED；批准以后、钱还没送去退之前撤销 → WITHDRAWN
 *   REVOKE 收回授权（先卸载干净再退）；MONEY_ONLY 只退钱（多扣、重复扣），授权保留。
 */
final class SpecialRefunds
{
    private const PAGE = '/platform-manage/market-trade?tab=after-sales&sub=special';

    public const MODES = ['REVOKE', 'MONEY_ONLY'];

    /** 原因码 => [名称, 要附的证据] */
    public const REASONS = [
        'DUPLICATE_CHARGE' => ['重复扣款、多扣', '两笔付款记录'], 'NOT_DELIVERED' => ['没交付、没安装', '系统记录'], 'MALWARE' => ['恶意代码', '检测记录'],
        'UNFIXABLE' => ['修不好', '报修记录'], 'FORCED_OFFLINE' => ['平台下架后不能用', '下架记录'], 'RENEWAL_NO_NOTICE' => ['没提醒就续费', '通知记录'],
        'LEGAL' => ['法院、监管要求', '文书编号'], 'CHARGEBACK' => ['支付渠道拒付', '渠道通知'], 'OTHER' => ['其他', '说明'],
    ];

    public function __construct(private readonly DualReview $dual, private readonly Sequence $seq, private readonly Orders $orders, private readonly AuditLogger $audit, private readonly GovernNotifier $notify) {}

    /** @param array{order_no: string, lines: array, mode: string, reason_code: string, reason: string, internal_note?: ?string, evidence_note?: ?string, evidence?: array, responsible: string} $in */
    public function request(Request $r, array $in, int $operatorId): array
    {
        $order = DB::table('mkt_orders')->where('order_no', (string) $in['order_no'])->first() ?? throw MarketException::orderNotFound();
        if ($in['reason_code'] === 'OTHER' && mb_strlen(trim((string) $in['reason'])) < 20) {
            throw MarketException::validation(['reason' => ['选「其他」时，说明不能少于 20 个字']]);
        }
        $files = Actions::evidence($in['evidence'] ?? null) ?? []; // 文件要是平台自己的地址，和商品处理同一套检查
        $proof = trim((string) ($in['evidence_note'] ?? ''));
        if ($in['reason_code'] !== 'OTHER' && $files === [] && $proof === '') {
            throw MarketException::validation(['evidence' => ['要附上证据：'.self::REASONS[$in['reason_code']][1]]]);
        }
        $lines = $this->lines($order, $in);
        $amount = array_sum(array_column($lines, 'amount_cents'));
        $id = (int) DB::table('mka_special_refunds')->insertGetId([
            'special_no' => $this->seq->next('SR'), 'order_no' => $order->order_no, 'company_id' => (int) $order->company_id, 'lines' => json_encode($lines), 'amount_cents' => $amount,
            'mode' => $in['mode'], 'reason_code' => $in['reason_code'], 'reason' => mb_substr((string) $in['reason'], 0, 500), 'internal_note' => $in['internal_note'] ?? null,
            'evidence' => Clock::json(['note' => $proof, 'files' => $files]), 'responsible' => $in['responsible'], 'status' => 'PENDING_REVIEW', 'requested_by' => $operatorId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            // 目标用订单号：一张订单同时只能有一张待批的特批单
            $rid = $this->dual->request($r, 'REFUND_SPECIAL', 'order', (string) $order->order_no, ['special_id' => $id, 'order_no' => $order->order_no, 'amount_cents' => $amount, 'mode' => $in['mode'], 'lines' => $lines],
                (string) $in['reason'], array_filter(['reason_code' => $in['reason_code'], 'internal_note' => $in['internal_note'] ?? null, 'evidence' => $files]));
        } catch (\Throwable $e) {
            DB::table('mka_special_refunds')->where('id', $id)->delete();
            throw $e;
        }
        DB::table('mka_special_refunds')->where('id', $id)->update(['review_id' => $rid]);

        return self::shape($this->get($id));
    }

    /** @return list<array{line_no: int, amount_cents: int}> */
    private function lines(object $order, array $in): array
    {
        if (! $order->billing_order_no || $order->paid_at === null) {
            throw MarketException::stateConflict((string) $order->status, [], '这张订单没有付过款，没有钱可退');
        }
        $out = [];
        foreach ((array) $in['lines'] as $x) {
            $no = (int) $x['line_no'];
            $l = DB::table('mkt_order_lines')->where('order_id', $order->id)->where('line_no', $no)->first();
            if ($l === null || isset($out[$no])) {
                throw MarketException::validation(['lines' => ['第 '.$no.' 项不存在或重复']]);
            }
            $left = (int) $l->pay_cents - (int) $l->refunded_cents - self::pending((string) $order->order_no, $no);
            $amt = (int) $x['amount_cents'];
            if ($amt <= 0 || $amt > $left) {
                throw MarketException::validation(['lines' => ['第 '.$no.' 项最多还能退 '.number_format(max(0, $left) / 100, 2).' 元']]);
            }
            $out[$no] = ['line_no' => $no, 'amount_cents' => $amt];
        }

        return array_values($out);
    }

    /** 已经提交、还没结束的退款占住的金额 */
    private static function pending(string $orderNo, int $lineNo): int
    {
        $n = 0;
        foreach (DB::table('mkt_refunds')->where('order_no', $orderNo)->whereIn('status', ['PENDING', 'SUBMITTED', 'PROCESSING'])->pluck('lines') as $j) {
            foreach (Clock::decode($j) as $p) {
                $n += (int) $p['line_no'] === $lineNo ? (int) $p['amount_cents'] : 0;
            }
        }

        return $n;
    }

    /** 第二个人批准后执行。金额重新核一次；可以重复调，退款编号固定 */
    public function execute(int $id, int $reviewerId): array
    {
        $s = $this->get($id);
        if ($s->status === 'PENDING_REVIEW') {
            $order = DB::table('mkt_orders')->where('order_no', $s->order_no)->first() ?? throw MarketException::orderNotFound();
            $this->lines($order, ['lines' => Clock::decode($s->lines)]);
            DB::table('mka_special_refunds')->where('id', $id)->where('status', 'PENDING_REVIEW')->update(['status' => 'PAYING', 'approved_by' => $reviewerId, 'refund_key' => 'sr:'.$s->special_no, 'updated_at' => now()]);
            $s = $this->get($id);
        }
        if ($s->status !== 'PAYING' || (int) $s->approved_by !== $reviewerId) {
            throw MarketException::stateConflict((string) $s->status, ['PENDING_REVIEW'], '这张特批单已经处理过了');
        }
        $order = DB::table('mkt_orders')->where('order_no', $s->order_no)->first();
        $revoke = $s->mode === 'REVOKE';
        // returned：收回授权的，哪怕只退一部分钱，也按整行退货处理
        $plan = array_map(static fn ($x) => $x + ['revoke' => $revoke, 'uninstall' => $revoke] + ($revoke ? ['returned' => true] : []), Clock::decode($s->lines));
        try {
            $res = $this->orders->refund($order, $plan, '平台特批 '.$s->special_no.'：'.self::REASONS[$s->reason_code][0], (string) $s->refund_key, 'SPECIAL', $id, (int) $s->requested_by, (string) $s->responsible, $reviewerId, 'special');
        } catch (MarketException $e) {
            if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                return ['special_no' => $s->special_no, 'refund' => ['status' => 'PENDING']]; // 退款单已经记下，定时任务接着送
            }
            $this->finish($id, 'FAILED');
            throw new \RuntimeException('退款没有提交成功：'.$e->getMessage(), 0, $e); // 审批单记成失败，要退就重新发起
        }

        return ['special_no' => $s->special_no, 'refund' => $res];
    }

    /** 撤销已经批准的特批：不花钱，一个人就行。钱送去退以后不能撤；卸掉过东西的不能撤。撤完授权恢复、额度放回，可以重新发起 */
    public function withdraw(Request $r, int $id, string $reason): array
    {
        if ($r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $by = MarketContext::userId($r);
        $s = $this->get($id);
        if ($s->status !== 'PAYING') {
            throw MarketException::stateConflict((string) $s->status, ['PAYING'], $s->status === 'PENDING_REVIEW' ? '这张特批还没有批准，在「待我处理」里点「驳回」就行' : '这张特批已经结束，不用撤销');
        }
        $f = DB::table('mkt_refunds')->where('refund_key', (string) $s->refund_key)->first() ?? throw MarketException::duplicate('刚刚批准，还在准备，没有撤销。请过一分钟再试');
        $usable = app(RefundPrep::class)->withdraw((int) $f->id, function () use ($r, $s, $id, $by, $reason) {
            $n = DB::table('mka_special_refunds')->where('id', $id)->where('status', 'PAYING')->update(['status' => 'WITHDRAWN', 'withdrawn_by' => $by, 'withdraw_reason' => mb_substr($reason, 0, 500), 'finished_at' => now(), 'updated_at' => now()]);
            if ($n !== 1) {
                throw MarketException::stateConflict('CHANGED', ['PAYING'], '这张特批刚刚被别人处理了，没有撤销');
            }
            $this->audit->log($r, 'special_refund.withdraw', 'special_refund', $id, ['status' => 'PAYING'], ['status' => 'WITHDRAWN', 'order_no' => $s->order_no, 'amount_cents' => (int) $s->amount_cents], reason: $reason);
            foreach (array_unique([(int) $s->requested_by, (int) $s->approved_by]) as $uid) {
                $uid !== $by && $this->notify->user('market.special_refund.withdrawn', $uid, '特批退款 '.$s->special_no.' 已撤销', '订单 '.$s->order_no.'，'.number_format((int) $s->amount_cents / 100, 2).' 元。钱没有退。撤销原因：'.$reason, 'srw:'.$id, self::PAGE);
            }
        });
        $uid = (int) DB::table('mkt_orders')->where('order_no', $s->order_no)->value('user_id');
        $this->notify->buyer('market.refund.withdrawn', (int) $s->company_id, $uid, '这笔退款不办了，钱没有退', '订单 '.$s->order_no.'：平台撤销了这笔退款，钱没有退。'
            .($usable === null ? '应用和里面的数据都没有动。' : ($usable ? '应用已经恢复，可以照常用，里面的数据没有动。' : '里面的数据没有动。应用现在能不能用，请看「我的应用」。')).'有疑问请联系平台客服。', 'srw:'.$id, '/app-market/orders?no='.$s->order_no);

        return self::shape($this->get($id)) + ['app_usable' => $usable];
    }

    /** 驳回 / 过期 / 撤回 */
    public function onReviewClosed(string $type, array $p): void
    {
        $sid = (int) ($p['payload']['special_id'] ?? 0);
        if (($p['action'] ?? '') === 'REFUND_SPECIAL' && $sid > 0 && ($type === 'core.dual_review.rejected' || in_array($p['status'] ?? '', ['REJECTED', 'WITHDRAWN', 'EXPIRED', 'STALE', 'FAILED'], true))) {
            DB::table('mka_special_refunds')->where('id', $sid)->where('status', 'PENDING_REVIEW')->update(['status' => 'REJECTED', 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    public function onRefundResult(string $type, array $p): void
    {
        if (($p['source'] ?? '') === 'SPECIAL' && ! empty($p['source_id'])) {
            $p['status'] === 'SUCCESS' ? $this->finish((int) $p['source_id'], 'DONE') : (in_array($p['status'], ['FAILED', 'REJECTED'], true) && $this->finish((int) $p['source_id'], 'FAILED'));
        }
    }

    private function finish(int $id, string $to): bool
    {
        return DB::table('mka_special_refunds')->where('id', $id)->where('status', 'PAYING')->update(['status' => $to, 'finished_at' => now(), 'updated_at' => now()]) === 1;
    }

    /** 月度汇总（按完成时间） */
    public function summary(string $month): array
    {
        $from = Clock::parse($month.'-01 00:00:00') ?? throw MarketException::validation(['month' => ['月份写成 2026-12 这样']]);
        $rows = DB::table('mka_special_refunds')->where('status', 'DONE')->where('finished_at', '>=', $from->format('Y-m-d H:i:s'))->where('finished_at', '<', $from->addMonth()->format('Y-m-d H:i:s'))
            ->groupBy('reason_code')->get(['reason_code', DB::raw('count(*) as n'), DB::raw('sum(amount_cents) as c')]);

        return ['month' => $month, 'count' => (int) $rows->sum('n'), 'amount_cents' => (int) $rows->sum('c'),
            'by_reason' => $rows->map(static fn ($x) => ['reason_code' => $x->reason_code, 'name' => self::REASONS[$x->reason_code][0] ?? $x->reason_code, 'count' => (int) $x->n, 'amount_cents' => (int) $x->c])->values()->all()];
    }

    public function get(int $id): object
    {
        return DB::table('mka_special_refunds')->where('id', $id)->first() ?? throw MarketException::notFound('特批单不存在');
    }

    public static function shape(object $s): array
    {
        return ['id' => (int) $s->id, 'special_no' => $s->special_no, 'order_no' => $s->order_no, 'company_id' => (int) $s->company_id, 'lines' => Clock::decode($s->lines), 'amount_cents' => (int) $s->amount_cents,
            'mode' => $s->mode, 'reason_code' => $s->reason_code, 'reason_name' => self::REASONS[$s->reason_code][0] ?? $s->reason_code, 'reason' => $s->reason, 'internal_note' => $s->internal_note,
            'evidence' => Clock::decode($s->evidence), 'responsible' => $s->responsible, 'status' => $s->status, 'review_id' => $s->review_id ? (int) $s->review_id : null,
            'requested_by' => (int) $s->requested_by, 'approved_by' => $s->approved_by ? (int) $s->approved_by : null, 'created_at' => $s->created_at, 'finished_at' => $s->finished_at,
            'withdrawn_by' => $s->withdrawn_by ? (int) $s->withdrawn_by : null, 'withdraw_reason' => $s->withdraw_reason];
    }
}
