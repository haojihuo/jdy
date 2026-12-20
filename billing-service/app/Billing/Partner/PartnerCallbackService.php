<?php

namespace App\Billing\Partner;

use App\Billing\AlertService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 支付结果回调 partner-service（product/13 H2）。
 *
 * 外发箱：订单状态一变（付款成功、关闭、取消；违约账单冻结 / 执行 / 缴清 / 撤销）就在同一个事务里写一行 partner_callbacks
 * （event_key = 订单号:状态，唯一，同一件事只排一次）。事务提交后由调用方顺手发一次；没发成的由 billing:partner-callbacks
 * （每分钟；billing:settle 里也会顺带跑一轮）按退避重试，用完次数标 DEAD 并记平台告警。partner-service 另外每 5 分钟兜底查单。
 *
 * POST BILLING_PARTNER_CALLBACK_URL，头 X-Partner-Internal-Token（回调专用口令 BILLING_PARTNER_CALLBACK_TOKEN，X1）+ X-Service-Name: billing-service，
 * 体 {event_key, order_no, type, sub_type, status, company_id, ref_type, ref_id, amount_cents, paid_cents, paid_at, lines, penalty?}。
 * 对方回 2xx 即算送达（partner-service 按 event_key / order_no 幂等）。
 */
class PartnerCallbackService
{
    public function __construct(private readonly AlertService $alerts) {}

    /** 写外发箱（调用方在事务里）。只有内部建的单（伙伴年费、违约账单、钱包充值）才回调。 */
    public function enqueue(object $order, string $status, array $extra = []): void
    {
        if (! in_array($order->type, PartnerOrderService::TYPES, true)) {
            return;
        }
        $lines = json_decode((string) ($order->order_lines ?? ''), true) ?: [];
        $payload = [
            'event_key' => $order->order_no.':'.$status,
            'order_no' => $order->order_no,
            'type' => $order->type,
            'sub_type' => $order->sub_type ?? null,
            'status' => $status,
            'company_id' => (int) $order->company_id,
            'ref_type' => $order->ref_type ?? null,
            'ref_id' => $order->ref_id ?? null,
            'idempotency_key' => $order->ext_idem_key ?? null,
            'amount_cents' => (int) $order->payable_cents,
            'paid_cents' => (int) $order->paid_gift_cents + (int) $order->paid_cash_cents + (int) ($order->paid_typed_cents ?? 0),
            'paid_wallet_code' => $order->paid_wallet_code ?? null,
            'paid_at' => $order->paid_at ? Carbon::parse($order->paid_at)->toIso8601String() : null,
            'lines' => array_map(static fn ($l) => [
                'item' => $l['item'] ?? null, 'label' => $l['label'] ?? null, 'amount_cents' => (int) ($l['amount_cents'] ?? 0), 'credit_to' => $l['credit_to'] ?? 'REVENUE',
            ], $lines),
            'occurred_at' => now()->toIso8601String(),
        ];
        // extra 可以覆盖默认字段（退款用 event_key = 单号:REFUNDED:退款单号，一张单可以多次部分退）
        $payload = array_merge($payload, $extra);
        DB::table('partner_callbacks')->insertOrIgnore([
            'event_key' => mb_substr($payload['event_key'], 0, 80),
            'order_no' => $order->order_no,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'PENDING',
            'attempts' => 0,
            'next_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** 事务提交后顺手发这一张单的（失败不抛，留给重试） */
    public function flushOrder(string $orderNo): void
    {
        // 在外层事务里被调用（如结算「转违约账单」审批时建违约账单）：等事务提交后再发，免得 partner 反查不到未提交的单
        DB::afterCommit(fn () => $this->flushNow($orderNo));
    }

    private function flushNow(string $orderNo): void
    {
        try {
            $this->dispatch(20, $orderNo);
        } catch (Throwable $e) {
            Log::warning('billing.partner_callback.flush_failed', ['order_no' => $orderNo, 'error' => $e->getMessage()]);
        }
    }

    /** 发一批到期的回调。返回 [sent, failed, dead]。 */
    public function dispatch(int $limit = 50, ?string $orderNo = null): array
    {
        $url = (string) config('billing.partner.callback_url');
        // X1（R1 P1-5）：回调用专用口令（partner-service 的 billing-callback 只认它，不认公共的 partner 内部口令）
        $token = (string) config('billing.partner.callback_token');
        $stats = ['sent' => 0, 'failed' => 0, 'dead' => 0];
        if ($url === '' || $token === '') {
            // 没配回调地址 / 回调口令：只排队，不计重试次数（部署配好后自动补发）
            return $stats;
        }
        $q = DB::table('partner_callbacks')->where('status', 'PENDING')
            ->where(fn ($w) => $w->whereNull('next_at')->orWhere('next_at', '<=', now()));
        if ($orderNo !== null) {
            $q->where('order_no', $orderNo);
        }
        $rows = $q->orderBy('id')->limit($limit)->get();
        $backoff = (array) config('billing.partner.callback_backoff_minutes', [1, 5, 30]);
        foreach ($rows as $row) {
            // 抢占：先把 next_at 往后推，别的进程同时跑也不会重复发同一条
            $claimed = DB::table('partner_callbacks')->where('id', $row->id)->where('status', 'PENDING')->where('attempts', $row->attempts)
                ->update(['next_at' => now()->addMinutes(5), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }
            $error = null;
            try {
                $resp = Http::timeout((int) config('billing.partner.timeout', 5))
                    ->withHeaders([
                        'X-Partner-Internal-Token' => $token,
                        'X-Service-Name' => 'billing-service',
                    ])
                    ->acceptJson()
                    ->post($url, json_decode((string) $row->payload, true));
                if ($resp->successful()) {
                    DB::table('partner_callbacks')->where('id', $row->id)->update([
                        'status' => 'DONE', 'attempts' => (int) $row->attempts + 1, 'done_at' => now(), 'last_error' => null, 'updated_at' => now(),
                    ]);
                    $stats['sent']++;

                    continue;
                }
                $error = 'HTTP '.$resp->status().' '.mb_substr((string) $resp->body(), 0, 300);
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 400);
            }
            $attempts = (int) $row->attempts + 1;
            if ($attempts >= count($backoff)) {
                DB::table('partner_callbacks')->where('id', $row->id)->update([
                    'status' => 'DEAD', 'attempts' => $attempts, 'last_error' => $error, 'updated_at' => now(),
                ]);
                $this->alerts->raise(null, 'CRITICAL', 'PARTNER_CALLBACK_DEAD', '回调 partner-service 多次失败：'.$row->order_no,
                    $error, ['order_no' => $row->order_no, 'event_key' => $row->event_key], 'partner-callback-dead:'.$row->event_key);
                $stats['dead']++;
            } else {
                DB::table('partner_callbacks')->where('id', $row->id)->update([
                    'attempts' => $attempts, 'next_at' => now()->addMinutes((int) $backoff[$attempts - 1]), 'last_error' => $error, 'updated_at' => now(),
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /** 命令入口：带进程锁，免得 billing:settle 和 billing:partner-callbacks 叠着跑 */
    public function dispatchLocked(int $limit = 100): ?array
    {
        $lock = Cache::lock('billing:partner-callbacks', 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $this->dispatch($limit);
        } finally {
            $lock->release();
        }
    }
}
