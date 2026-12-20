<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 我方向 billing 建的订单（契约 H1）及支付回调（H2）。
 *
 * 建单：request_no = 我方单号 = billing 幂等键，同一业务（同一身份同一到期日的续费等）重复调用拿到同一张单。
 * 回调（POST /internal/partner/billing-callback）：
 *   - 一律转成事件 billing.order_paid / billing.order_closed / billing.order_refunded（event_uid = 事件名:订单号，重复忽略），
 *     B（缴费节点）、E（PENALTY）等订阅；
 *   - ref_type 是我方的（PT_MEMBERSHIP / PT_PLAN_CHANGE / PT_WALLET_TOPUP）时，Core 自己履约（记缴费、续期、升级生效、复查保证金）。
 * 兜底：partner:orders-poll 每 5 分钟查一次还没结果的单。
 * 建单应答丢了（order_no 为空）：按 request_no 向 billing 反查，只查不建；回调也能按 request_no 对上。核对企业、金额、类型一致才存单号；
 * 问不清楚的不关、稍后再查；对不上或已付款却开通不了的，给平台建待办（PARTNER_ORDER_CHECK）转人工。
 */
class PartnerOrders
{
    public const REF_MEMBERSHIP = 'PT_MEMBERSHIP';

    public const REF_PLAN_CHANGE = 'PT_PLAN_CHANGE';

    public const REF_TOPUP = 'PT_WALLET_TOPUP';

    /** 没给名字的订单行：按类别说中文，不把内部代码当名字 */
    private const LINE_NAMES = ['PARTNER_FEE' => '伙伴年费', 'DEPOSIT' => '保证金', 'PREPAID' => '预存款'];

    /** @var array<string, callable(object $order, array $callback): void> ref_type → 履约处理器（PartnerLifecycle 注册） */
    private static array $fulfillers = [];

    public function __construct(private readonly BillingClient $billing) {}

    public static function fulfiller(string $refType, callable $fn): void
    {
        self::$fulfillers[$refType] = $fn;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array{request_no:string, order_no:?string, amount_cents:int, status:string}
     */
    public function create(string $requestNo, int $companyId, string $type, ?string $subType, string $refType, string $refId, int $amountCents, array $lines, string $title, int $userId = 0, ?string $targetWallet = null): array
    {
        $row = DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();
        if ($row !== null && $row->order_no !== null && $row->status === 'PENDING') {
            return ['request_no' => $requestNo, 'order_no' => (string) $row->order_no, 'amount_cents' => (int) $row->amount_cents, 'status' => (string) $row->status];
        }
        if ($row !== null && in_array($row->status, ['PAID'], true)) {
            return ['request_no' => $requestNo, 'order_no' => (string) $row->order_no, 'amount_cents' => (int) $row->amount_cents, 'status' => 'PAID'];
        }
        if ($row !== null && $row->status === 'CLOSED') {
            // 关掉的单不能复用（billing 的幂等键也用过了），换一个后缀重建；已经重建过、还有效的继续用那张，不再多建
            $live = DB::table('pt_billing_orders')->where('request_no', 'like', $requestNo.'-R%')->whereIn('status', ['PENDING', 'PAID'])->orderByDesc('id')->value('request_no');
            if ($live !== null) {
                return $this->create((string) $live, $companyId, $type, $subType, $refType, $refId, $amountCents, $lines, $title, $userId, $targetWallet);
            }
            $requestNo = $requestNo.'-R'.(DB::table('pt_billing_orders')->where('request_no', 'like', $requestNo.'%')->count());
            $row = null;
        }
        if ($row !== null && ((int) $row->amount_cents !== $amountCents || Clock::decode($row->lines) != $lines)) {
            // 上次建单没拿到单号、这次金额又变了：先查清上次那张建成没有。建成了就继续用它，确实没有才按新金额建
            // （否则本地还是旧金额，付款后核对不上，钱收了却开通不了）
            $data = $this->recover($row);
            if ($data !== null) {
                $this->applyRemote(DB::table('pt_billing_orders')->where('id', $row->id)->first(), $data);
                $row = DB::table('pt_billing_orders')->where('id', $row->id)->first();
                if ($row->status === 'CLOSED') {
                    return $this->create($requestNo, $companyId, $type, $subType, $refType, $refId, $amountCents, $lines, $title, $userId, $targetWallet);
                }

                return ['request_no' => $requestNo, 'order_no' => (string) $row->order_no, 'amount_cents' => (int) $row->amount_cents, 'status' => (string) $row->status];
            }
            DB::table('pt_billing_orders')->where('id', $row->id)->whereNull('order_no')
                ->update(['amount_cents' => $amountCents, 'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }
        if ($row === null) {
            DB::table('pt_billing_orders')->insertOrIgnore([
                'request_no' => $requestNo, 'company_id' => $companyId, 'type' => $type, 'sub_type' => $subType,
                'ref_type' => $refType, 'ref_id' => $refId, 'amount_cents' => $amountCents,
                'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE), 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // H.md：每行 {item, label, amount_cents, credit_to}，credit_to = REVENUE 或钱包编码（保证金 / 预存款行入账到对应钱包）
        $billingLines = array_map(static fn (array $l) => [
            'item' => mb_substr((string) ($l['item'] ?? $l['kind'] ?? 'FEE'), 0, 32),
            'label' => mb_substr((string) ($l['label'] ?? self::LINE_NAMES[$l['kind'] ?? ''] ?? $title), 0, 64),
            'amount_cents' => (int) $l['amount_cents'],
            'credit_to' => strtoupper((string) ($l['credit_to'] ?? $l['target_wallet_type'] ?? 'REVENUE')),
        ], $lines);
        $body = array_filter([
            'type' => $type,
            'sub_type' => $subType,
            'amount_cents' => $amountCents,
            'title' => $title,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'target_wallet_type' => $targetWallet,
            'lines' => $billingLines,
            'idempotency_key' => $requestNo,
            'operator_id' => $userId > 0 ? $userId : null,
        ], static fn ($v) => $v !== null);
        try {
            $data = $this->billing->createOrder($companyId, $body, $userId);
            $orderNo = (string) ($data['order_no'] ?? $data['no'] ?? '');
            if ($orderNo === '') {
                throw PartnerException::upstream('billing', 'billing 建单没有返回订单号');
            }
            DB::table('pt_billing_orders')->where('request_no', $requestNo)->whereNull('order_no')->update(['order_no' => $orderNo, 'updated_at' => now()]);
        } catch (PartnerException $e) {
            if ($e->errorCode !== 'UPSTREAM_UNAVAILABLE') {
                throw $e;
            }
            // 没拿到应答，单可能已经建好：马上反查一次，查到就当建成；查不到 / 问不清照旧报错，之后由 poll 接着查
            $data = $this->recoverQuietly($requestNo) ?? throw $e;
            $orderNo = (string) $data['order_no'];
        }
        $status = strtoupper((string) ($data['status'] ?? 'PENDING'));
        $row = DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();
        if ($row !== null && $row->status === 'CLOSED' && $status !== 'PAID') {
            // 等应答期间业务已撤销、本地已关单：刚建好的这张也关掉，不留一张能付的单
            $this->applyRemote($row, $data);

            throw PartnerException::stateConflict('CLOSED', ['PENDING'], '订单已关闭，请刷新后重试');
        }
        if ($row !== null && $row->status === 'PENDING' && in_array($status, ['CLOSED', 'CANCELLED', 'EXPIRED'], true)) {
            // 补回来的是一张早已过期 / 关闭的单，不能再付：记下关闭，换新单号重建
            $this->applyRemote($row, $data);

            return $this->create($requestNo, $companyId, $type, $subType, $refType, $refId, $amountCents, $lines, $title, $userId, $targetWallet);
        }
        if ($status === 'PAID') {
            $this->handleCallback(['order_no' => $orderNo, 'status' => 'PAID', 'type' => $type, 'ref_type' => $refType, 'ref_id' => $refId, 'paid_at' => $data['paid_at'] ?? null, 'lines' => $lines]);
        }

        return ['request_no' => $requestNo, 'order_no' => $orderNo, 'amount_cents' => $amountCents, 'status' => $status === 'PAID' ? 'PAID' : 'PENDING'];
    }

    /**
     * X1（R1 P1-5）：billing 回调入口（POST /internal/partner/billing-callback）。回调体只当「通知」：
     * 先 GET billing 订单，按 billing 的真实状态核对（PAID 要 billing 也是 PAID；关单要 billing 已关；退款要 billing 的已退额覆盖；
     * 违约单状态要对得上），我方有记录的单还要金额、类型、企业一致；核对不过 → 409（billing 会重试，真回调重试时自然一致），
     * billing 查不到 / 不可用 → 抛错（503，billing 会重试）。核对通过后用 billing 的数据（企业、金额、付款时间）覆盖回调体再履约。
     * 建单即付、兜底查单、自动扣款这几条路径的数据本来就来自 billing 的应答，仍直接走 handleCallback。
     *
     * @return array{handled:bool, ours:bool}
     */
    public function handleBillingCallback(array $cb): array
    {
        $orderNo = (string) ($cb['order_no'] ?? '');
        if ($orderNo === '') {
            throw PartnerException::validation(['order_no' => ['缺少订单号']]);
        }
        $status = strtoupper((string) ($cb['status'] ?? ''));
        $local = DB::table('pt_billing_orders')->where('order_no', $orderNo)->first();
        $known = ['PAID', 'SUCCESS', 'CLOSED', 'CANCELLED', 'CANCELED', 'EXPIRED', 'REFUNDED', 'FROZEN', 'EXECUTED', 'REVERSED'];
        if (! in_array($status, $known, true)) {
            // 不认识的状态：不履约、不发事件（handleCallback 对未知状态本来就什么都不做）
            return ['handled' => false, 'ours' => $local !== null];
        }
        if ($local === null && is_string($cb['idempotency_key'] ?? null) && $cb['idempotency_key'] !== '') {
            // 建单应答丢了、本地没存单号：先按我方单号认，下面再用 billing 的数据核对
            $local = DB::table('pt_billing_orders')->where('request_no', $cb['idempotency_key'])->first();
        }
        $companyId = $local !== null ? (int) $local->company_id : (int) ($cb['company_id'] ?? 0);
        try {
            $o = $this->billing->getOrder($companyId, $orderNo);
        } catch (PartnerException $e) {
            if ($e->errorCode === 'UPSTREAM_NOT_SUPPORTED') {
                throw new PartnerException('CALLBACK_MISMATCH', 'billing 查不到这张单，回调不予处理', 409, ['order_no' => $orderNo]);
            }
            throw $e;
        }
        // 我方单号以 billing 订单上记的为准，不信回调体
        $key = (string) ($o['idempotency_key'] ?? '');
        if ($local === null || $local->order_no === null) {
            $local = $key !== '' ? DB::table('pt_billing_orders')->where('request_no', $key)->first() : null;
        }
        $real = strtoupper((string) ($o['status'] ?? ''));
        $penalty = is_array($o['penalty'] ?? null) ? $o['penalty'] : null;
        $ok = match ($status) {
            'PAID', 'SUCCESS' => $real === 'PAID',
            'CLOSED', 'CANCELLED', 'CANCELED', 'EXPIRED' => in_array($real, ['CLOSED', 'CANCELLED', 'EXPIRED'], true),
            'REFUNDED' => $real === 'PAID' && (int) ($o['refunded_cents'] ?? 0) >= (int) ($cb['refunded_cents'] ?? $cb['refund_cents'] ?? 1),
            'FROZEN' => ($o['type'] ?? null) === 'PENALTY' && $penalty !== null,
            'EXECUTED' => ($o['type'] ?? null) === 'PENALTY' && in_array((string) ($penalty['status'] ?? ''), ['EXECUTED', 'SETTLED'], true),
            // 违约账单执行后退回（billing reverse，X1 R2 P2-9）
            'REVERSED' => ($o['type'] ?? null) === 'PENALTY' && (string) ($penalty['status'] ?? '') === 'REVERSED',
        };
        $mismatch = [];
        if (! $ok) {
            $mismatch['status'] = $real;
        }
        if ($local !== null) {
            $mismatch += $this->mismatch($local, $o, $orderNo);
        }
        if ($mismatch !== []) {
            if ($ok && $real === 'PAID' && $local !== null) {
                $this->manual('order-check:'.$local->request_no, '伙伴订单已付款但和本地记录对不上，请人工核对：'.$orderNo);
            }
            Log::warning('partner.billing_callback_mismatch', ['order_no' => $orderNo, 'claimed' => $status, 'billing' => $mismatch]);

            throw new PartnerException('CALLBACK_MISMATCH', '回调内容和 billing 订单对不上，不予处理', 409, ['order_no' => $orderNo] + $mismatch);
        }
        if ($local !== null && $local->order_no === null) {
            $this->adopt($local, ['order_no' => $orderNo] + $o);
        }
        $refType = (string) ($o['ref_type'] ?? $cb['ref_type'] ?? '');
        if ($local === null && $real === 'PAID' && in_array($status, ['PAID', 'SUCCESS'], true) && isset(self::$fulfillers[$refType])) {
            // 我方类型的单，本地却没有记录（建单时外层事务回滚了）：开通不了，不能只记个事件就算完
            $this->manual('order-check:'.($key !== '' ? $key : $orderNo), '企业已付款，但本地没有这张伙伴订单，请人工开通或退款：'.$orderNo);
        }
        // 以 billing 为准覆盖关键字段（E 等订阅方拿到的是真实企业 / 金额）
        $cb['company_id'] = (int) ($o['company_id'] ?? $companyId);
        $cb['amount_cents'] = (int) ($o['amount_cents'] ?? 0);
        $cb['type'] = $o['type'] ?? ($cb['type'] ?? null);
        if (in_array($status, ['PAID', 'SUCCESS'], true)) {
            $cb['paid_at'] = $o['paid_at'] ?? ($cb['paid_at'] ?? null);
            $cb['paid_cents'] = isset($o['paid_cents']) ? (int) $o['paid_cents'] : ($cb['paid_cents'] ?? null);
        }
        if ($penalty !== null) {
            $cb['penalty'] = $penalty;
        }

        return $this->handleCallback($cb);
    }

    /** H2 回调（也用于兜底查单、自动扣款结果）。幂等 @return array{handled:bool, ours:bool} */
    public function handleCallback(array $cb): array
    {
        $orderNo = (string) ($cb['order_no'] ?? '');
        if ($orderNo === '') {
            throw PartnerException::validation(['order_no' => ['缺少订单号']]);
        }
        $status = strtoupper((string) ($cb['status'] ?? ''));
        // H.md：status = PAID / CLOSED / CANCELLED / FROZEN / EXECUTED（后两个是违约单）/ REFUNDED（event_key = 单号:REFUNDED:退款单号）
        $event = match ($status) {
            'PAID', 'SUCCESS' => 'billing.order_paid',
            'CLOSED', 'CANCELLED', 'CANCELED', 'EXPIRED' => 'billing.order_closed',
            'REFUNDED' => 'billing.order_refunded',
            'FROZEN' => 'billing.penalty_frozen',
            'EXECUTED' => 'billing.penalty_executed',
            // X1（R2 P2-9）：执行后原路退回；E 侧（Score）订阅它摘 ARREARS 标记、结掉人工待办
            'REVERSED' => 'billing.penalty_reversed',
            default => null,
        };
        // 幂等键：billing 的 event_key（单号:状态[:退款单号]）；兜底查单 / 自动扣款结果没有 event_key 时用 单号:状态
        $eventKey = (string) ($cb['event_key'] ?? ($orderNo.':'.($status === 'SUCCESS' ? 'PAID' : $status)));
        $order = DB::table('pt_billing_orders')->where('order_no', $orderNo)->first();
        $handled = false;
        if ($order !== null && $event === 'billing.order_paid' && $order->handled_at === null) {
            // 锁订单行串行化（回调重试、兜底查单、自动扣款结果可能同时到）；履约失败整体回滚，回调返回 5xx，billing 会重试
            try {
                $handled = $this->fulfil($order, $cb);
            } catch (Throwable $e) {
                // 钱已收、开通失败：回调和 poll 会接着重试，同时让平台看得到；后来开通成功会自动销掉
                Log::error('partner.order_fulfil_failed', ['order_no' => $orderNo, 'error' => $e->getMessage()]);
                $this->manual('order-fulfil:'.$orderNo, '企业已付款但开通失败，系统会继续重试，长时间未恢复请人工处理：'.$orderNo);

                throw $e;
            }
            foreach (['order-fulfil:'.$orderNo, 'order-check:'.$order->request_no] as $k) {
                app(Notifier::class)->resolveTodo($k);
            }
        } elseif ($order !== null && $event === 'billing.order_closed' && $order->status === 'PENDING') {
            DB::table('pt_billing_orders')->where('id', $order->id)->where('status', 'PENDING')->update(['status' => 'CLOSED', 'updated_at' => now()]);
        }
        // REFUNDED：H 侧订单状态仍是 PAID（可多次部分退），这里也不改状态，只把退款信息带进事件
        if ($event !== null) {
            PartnerEvents::emit($event, [
                'order_no' => $orderNo,
                'type' => $cb['type'] ?? ($order->type ?? null),
                'sub_type' => $cb['sub_type'] ?? ($order->sub_type ?? null),
                'status' => $status,
                'ref_type' => $cb['ref_type'] ?? ($order->ref_type ?? null),
                'ref_id' => isset($cb['ref_id']) ? (string) $cb['ref_id'] : ($order->ref_id ?? null),
                'company_id' => isset($cb['company_id']) ? (int) $cb['company_id'] : ($order !== null ? (int) $order->company_id : null),
                'amount_cents' => isset($cb['amount_cents']) ? (int) $cb['amount_cents'] : ($order !== null ? (int) $order->amount_cents : null),
                'paid_cents' => isset($cb['paid_cents']) ? (int) $cb['paid_cents'] : null,
                'paid_wallet_code' => $cb['paid_wallet_code'] ?? null,
                'paid_at' => $cb['paid_at'] ?? null,
                'lines' => $cb['lines'] ?? null,
                'penalty' => $cb['penalty'] ?? null,
                'refund_no' => $cb['refund_no'] ?? null,
                'refund_cents' => isset($cb['refund_cents']) ? (int) $cb['refund_cents'] : null,
                'refunded_cents' => isset($cb['refunded_cents']) ? (int) $cb['refunded_cents'] : null,
                'refund_to' => $cb['refund_to'] ?? null,
                'event_key' => $eventKey,
            ], 'billing:'.$eventKey, 'billing-service');
        }

        return ['handled' => $handled, 'ours' => $order !== null];
    }

    /** 兜底：查还没结果的单（每 5 分钟） @return int 处理数 */
    public function poll(int $limit = 100): int
    {
        $n = 0;
        $rows = DB::table('pt_billing_orders')->where('status', 'PENDING')->whereNotNull('order_no')
            ->where('created_at', '<=', now()->subMinutes(2))->orderBy('id')->limit($limit)->get();
        // X1（R2 P1-11）：本地已标 CLOSED、但 billing 可能已付的单（关单与付款并发、回调最终 DEAD）——近 30 天的每 6 小时核对一次
        $closed = DB::table('pt_billing_orders')->where('status', 'CLOSED')->whereNotNull('order_no')->whereNull('handled_at')
            ->where('created_at', '>=', now()->subDays(30))->where('updated_at', '<=', now()->subHours(6))->orderBy('updated_at')->limit(50)->get();
        foreach ($closed as $row) {
            DB::table('pt_billing_orders')->where('id', $row->id)->update(['updated_at' => now()]);
        }
        foreach ($rows->concat($closed) as $row) {
            try {
                $data = $this->billing->getOrder((int) $row->company_id, (string) $row->order_no);
            } catch (Throwable $e) {
                Log::info('partner.order_poll_failed', ['order_no' => $row->order_no, 'error' => $e->getMessage()]);

                continue;
            }
            $n += $this->applyRemote($row, $data);
        }
        // 没有单号的：按我方单号反查。本地已关的也查，防止迟到的建单请求后来在 billing 建成、企业还能付
        $lost = DB::table('pt_billing_orders')->whereNull('order_no')->whereNull('handled_at')
            ->where(fn ($q) => $q->where(fn ($p) => $p->where('status', 'PENDING')->where('created_at', '<=', now()->subMinutes(2)))
                ->orWhere(fn ($c) => $c->where('status', 'CLOSED')->where('created_at', '>=', now()->subDays(30))->where('updated_at', '<=', now()->subMinutes(30))))
            ->orderBy('updated_at')->orderBy('id')->limit($limit)->get();
        foreach ($lost as $row) {
            DB::table('pt_billing_orders')->where('id', $row->id)->update(['updated_at' => now()]);
            try {
                $data = $this->recover($row);
            } catch (Throwable $e) {
                Log::info('partner.order_recover_failed', ['request_no' => $row->request_no, 'error' => $e->getMessage()]);

                continue;
            }
            if ($data !== null) {
                $n += $this->applyRemote(DB::table('pt_billing_orders')->where('id', $row->id)->first(), $data);
            } elseif ($row->status === 'PENDING' && strtotime((string) $row->created_at) < now()->subDay()->getTimestamp()) {
                // 一天了 billing 仍明确没有：当时没建成，收掉；之后再缴费会换新单号重建
                DB::table('pt_billing_orders')->where('id', $row->id)->whereNull('order_no')->where('status', 'PENDING')->update(['status' => 'CLOSED', 'updated_at' => now()]);
            }
        }

        return $n;
    }

    /**
     * 关单。X1（R2 P1-8）：billing 关单失败时先查单——billing 已付（企业刚付、回调还没到）就不标 CLOSED，
     * 直接按已付履约（各履约器见到业务已撤销会全额退款）；查不到 / 不可用时才本地标 CLOSED，由 poll 每 6 小时再核对（P1-11）。
     *
     * @return string 本地最终状态（CLOSED / PAID / 原状态）
     */
    public function close(string $orderNo, string $reason): string
    {
        $row = DB::table('pt_billing_orders')->where('order_no', $orderNo)->first();
        if ($row === null || $row->status !== 'PENDING') {
            return (string) ($row->status ?? 'NONE');
        }
        try {
            $this->billing->closeOrder((int) $row->company_id, $orderNo, $reason);
        } catch (Throwable $e) {
            Log::warning('partner.order_close_failed', ['order_no' => $orderNo, 'error' => $e->getMessage()]);
            try {
                $data = $this->billing->getOrder((int) $row->company_id, $orderNo);
                if (strtoupper((string) ($data['status'] ?? '')) === 'PAID') {
                    $this->handleCallback(['order_no' => $orderNo, 'status' => 'PAID', 'paid_at' => $data['paid_at'] ?? null, 'type' => $row->type, 'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id]);

                    return 'PAID';
                }
            } catch (Throwable) {
                // 查不到：先按关闭处理，poll 兜底
            }
        }
        DB::table('pt_billing_orders')->where('id', $row->id)->where('status', 'PENDING')->update(['status' => 'CLOSED', 'updated_at' => now()]);

        return 'CLOSED';
    }

    /**
     * 按我方单号关单（可能还没有 billing 单号）：先查清再关，问不清楚就抛错，不动本地。
     *
     * @return string 本地最终状态（CLOSED / PAID / NONE）
     */
    public function closeRequest(string $requestNo, string $reason): string
    {
        $row = DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();
        if ($row === null || $row->status !== 'PENDING') {
            return (string) ($row->status ?? 'NONE');
        }
        if ($row->order_no === null && $this->recover($row) === null) {
            $closed = DB::table('pt_billing_orders')->where('id', $row->id)->whereNull('order_no')->where('status', 'PENDING')->update(['status' => 'CLOSED', 'updated_at' => now()]);
            if ($closed === 1) {
                return 'CLOSED';
            }
            // 刚查完「没有」，单号就存进来了：下面带着单号关
        }
        $row = DB::table('pt_billing_orders')->where('id', $row->id)->lockForUpdate()->first();

        return $row->order_no !== null ? $this->close((string) $row->order_no, $reason) : (string) $row->status;
    }

    /** 业务已撤销、但这会儿问不清的关单：进补偿队列，查清了再关。@return string 同 closeRequest，或 UNKNOWN */
    public function closeOrRetry(string $requestNo, string $reason): string
    {
        try {
            return $this->closeRequest($requestNo, $reason);
        } catch (Throwable $e) {
            Log::warning('partner.order_close_unclear', ['request_no' => $requestNo, 'error' => $e->getMessage()]);
            app(Outbox::class)->enqueue('ORDER_CLOSE', 'ptclose:'.$requestNo, ['request_no' => $requestNo, 'reason' => $reason]);

            return 'UNKNOWN';
        }
    }

    /** 转人工：给平台建待办（同一张单只建一次） */
    public function manual(string $refKey, string $title): void
    {
        app(Notifier::class)->todo('PARTNER_ORDER_CHECK', 0, null, $title, 'platform-manage_partner-list', null, $refKey);
    }

    // ---------------------------------------------------------------- 内部

    /** 履约一次：锁订单行串行化（回调重试、兜底查单、自动扣款结果可能同时到）；失败整体回滚，回调返回 5xx，billing 会重试 */
    private function fulfil(object $order, array $cb): bool
    {
        return DB::transaction(function () use ($order, $cb) {
            $locked = DB::table('pt_billing_orders')->where('id', $order->id)->lockForUpdate()->first();
            if ($locked->handled_at !== null) {
                return false;
            }
            $cb['paid_at'] = Clock::db($cb['paid_at'] ?? null);
            DB::table('pt_billing_orders')->where('id', $order->id)->update(['status' => 'PAID', 'paid_at' => $cb['paid_at'], 'updated_at' => now()]);
            $fn = self::$fulfillers[$order->ref_type] ?? null;
            if ($fn !== null) {
                $fn(DB::table('pt_billing_orders')->where('id', $order->id)->first(), $cb);
            }
            DB::table('pt_billing_orders')->where('id', $order->id)->update(['handled_at' => now(), 'updated_at' => now()]);

            return true;
        });
    }

    /**
     * 没有单号的本地单：向 billing 反查，只查不建。查到且企业、金额、类型都对 → 存回单号，返回 billing 订单；
     * null = billing 明确没有；问不清、对不上都抛错。
     *
     * @return array<string, mixed>|null
     */
    private function recover(object $row): ?array
    {
        $o = $this->billing->findByRequestNo((int) $row->company_id, (string) $row->request_no);
        if ($o !== null) {
            $this->adopt($row, $o);
        }

        return $o;
    }

    /** @return array<string, mixed>|null */
    private function recoverQuietly(string $requestNo): ?array
    {
        try {
            $row = DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();

            return $row === null ? null : $this->recover($row);
        } catch (Throwable $e) {
            Log::info('partner.order_recover_failed', ['request_no' => $requestNo, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** 核对后把 billing 单号存回本地（只在还没有单号时写，重复执行结果一样） */
    private function adopt(object $row, array $o): void
    {
        $orderNo = (string) $o['order_no'];
        $bad = $this->mismatch($row, $o, $orderNo);
        if ($bad === []) {
            DB::table('pt_billing_orders')->where('id', $row->id)->whereNull('order_no')->update(['order_no' => $orderNo, 'updated_at' => now()]);
            $saved = (string) DB::table('pt_billing_orders')->where('id', $row->id)->lockForUpdate()->value('order_no');
            $bad = $saved === $orderNo ? [] : ['order_no' => $saved];
        }
        if ($bad !== []) {
            Log::error('partner.order_recover_mismatch', ['request_no' => $row->request_no, 'order_no' => $orderNo, 'billing' => $bad]);
            $this->manual('order-check:'.$row->request_no, '伙伴订单和 billing 对不上，请人工核对：'.$orderNo);

            throw new PartnerException('ORDER_MISMATCH', '订单和 billing 记录对不上，已转平台核对', 409, ['order_no' => $orderNo] + $bad);
        }
        if ($row->ref_type === self::REF_PLAN_CHANGE) {
            DB::table('pt_plan_changes')->where('id', (int) $row->ref_id)->whereNull('order_no')->update(['order_no' => $orderNo, 'updated_at' => now()]);
        }
        Log::info('partner.order_no_recovered', ['request_no' => $row->request_no, 'order_no' => $orderNo]);
    }

    /** 本地单和 billing 订单的差异（空 = 一致） @return array<string, mixed> */
    private function mismatch(object $row, array $o, string $orderNo): array
    {
        $bad = [];
        if ($row->order_no !== null && (string) $row->order_no !== $orderNo) {
            $bad['order_no'] = $row->order_no;
        }
        if ((int) ($o['company_id'] ?? 0) !== (int) $row->company_id) {
            $bad['company_id'] = $o['company_id'] ?? null;
        }
        if ((int) ($o['amount_cents'] ?? $o['payable_cents'] ?? -1) !== (int) $row->amount_cents) {
            $bad['amount_cents'] = $o['amount_cents'] ?? null;
        }
        if ((string) ($o['type'] ?? '') !== (string) $row->type) {
            $bad['type'] = $o['type'] ?? null;
        }

        return $bad;
    }

    /** 按 billing 的状态处理一张已有单号的本地单。单张失败只记录，不影响同批其他单 @return int 1 = 有结果 */
    private function applyRemote(object $row, array $data): int
    {
        $status = strtoupper((string) ($data['status'] ?? ''));
        try {
            if ($row->status === 'CLOSED' && $status === 'PENDING') {
                // 本地已关、billing 还能付：补关
                $this->billing->closeOrder((int) $row->company_id, (string) $row->order_no, '伙伴侧已关单');

                return 0;
            }
            if (($row->status === 'CLOSED' && $status !== 'PAID') || ! in_array($status, ['PAID', 'CLOSED', 'CANCELLED', 'EXPIRED', 'REFUNDED'], true)) {
                return 0;
            }
            // 应答里带了的企业 / 金额 / 类型必须一致
            if ($status === 'PAID' && ($bad = array_intersect_key($this->mismatch($row, $data, (string) $row->order_no), $data)) !== []) {
                Log::error('partner.order_amount_mismatch', ['order_no' => $row->order_no, 'billing' => $bad]);
                $this->manual('order-check:'.$row->request_no, '伙伴订单已付款但和本地记录对不上，请人工核对：'.$row->order_no);

                return 0;
            }
            $this->handleCallback(['order_no' => $row->order_no, 'status' => $status, 'paid_at' => $data['paid_at'] ?? null, 'type' => $row->type, 'ref_type' => $row->ref_type, 'ref_id' => $row->ref_id]);

            return 1;
        } catch (Throwable $e) {
            Log::warning('partner.order_apply_failed', ['order_no' => $row->order_no, 'status' => $status, 'error' => $e->getMessage()]);

            return 0;
        }
    }
}
